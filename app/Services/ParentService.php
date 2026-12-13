<?php

namespace App\Services;

use App\Models\User;
use App\Models\Otp;
use App\Models\Notification;
use App\View\Composers\SidebarComposer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use DomainException;
use Exception;

class ParentService
{
    /**
     * Start the linking process by finding the student and sending an OTP to them.
     * Avoids revealing whether arbitrary student IDs exist or are inactive.
     */
    public function initiateLink(User $parent, string $studentNumber): void
    {
        if (!$parent->isParent()) {
            throw new DomainException('Only parent accounts can link to students.');
        }

        // Apply per-parent-per-identifier cooldown BEFORE disclosing whether the student exists
        $cooldownScope = 'parent:' . $parent->id . ':' . strtolower(trim($studentNumber));
        $cooldown = Otp::getCooldownRemaining($cooldownScope, 'parent_link');
        if ($cooldown > 0) {
            throw new DomainException("Please wait {$cooldown} seconds before requesting another linking code.");
        }
        Otp::setCooldown($cooldownScope, 'parent_link');

        try {
            $student = $this->findStudent($studentNumber);
        } catch (Exception) {
            // Do not disclose whether a student ID belongs to an active account.
            return;
        }

        // Only reveal already-linked state for a student already attached to this parent
        if ($parent->children()->where('student_id', $student->id)->exists()) {
            throw new DomainException("This student ({$student->name}) is already linked to your account.");
        }

        // Generate OTP for the student (silent no-op if student lacks an email or is on cooldown so another parent cannot enumerate)
        if (empty($student->email) || Otp::getCooldownRemaining($student->id, 'parent_link') > 0) {
            return;
        }
        $otp = Otp::generate($student->id, 'parent_link');
        // Bind this OTP to the requesting parent so other parent accounts cannot hijack or brute-force it
        \Illuminate\Support\Facades\Cache::put("parent_link_otp_owner:{$student->id}:{$otp->id}", (int) $parent->id, now()->addMinutes(12));
        Otp::clearFailedVerify('parent:' . $parent->id . ':' . $student->id, 'parent_link');
        Otp::clearFailedVerify('student:' . $student->id, 'parent_link');
        Otp::setCooldown($student->id, 'parent_link');

        // Send OTP to student email; invalidate if delivery fails so undelivered codes cannot linger
        $delivery = app(\App\Services\Email\EmailDeliveryService::class)->sendOtp($student->email, $otp->code, 'parent_link', $student->name);
        if (!$delivery->success) {
            $otp->forceFill(['used' => true])->save();
            Log::warning('Parent linking OTP email delivery failed', [
                'parent_id' => $parent->id,
                'student_id' => $student->id,
                'provider' => $delivery->provider,
            ]);
        }
    }

    /**
     * Verify the OTP and link the parent to the student.
     */
    public function verifyAndLink(User $parent, string $studentNumber, string $otpCode): User
    {
        if (!$parent->isParent()) {
            throw new DomainException('Only parent accounts can link to students.');
        }

        $cleanOtp = trim($otpCode);
        if (strlen($cleanOtp) !== 6 || !ctype_digit($cleanOtp)) {
            throw new DomainException('Please enter a valid 6-digit confirmation code.');
        }

        try {
            $student = $this->findStudent($studentNumber);
        } catch (Exception) {
            // Do not reveal whether a student ID belongs to an active account.
            throw new DomainException('Invalid student ID or expired confirmation code.');
        }

        if ($parent->children()->where('student_id', $student->id)->exists()) {
            throw new DomainException("This student ({$student->name}) is already linked to your account.");
        }

        $attemptScope = 'parent:' . $parent->id . ':' . $student->id;
        $studentAttemptScope = 'student:' . $student->id;
        if (Otp::hasExceededVerifyAttempts($attemptScope, 'parent_link')
            || Otp::hasExceededVerifyAttempts($studentAttemptScope, 'parent_link')) {
            throw new DomainException('Too many failed attempts. Please request a new linking code.');
        }

        $outcome = DB::transaction(function () use ($parent, $student, $cleanOtp, $attemptScope, $studentAttemptScope) {
            $otpRecord = Otp::where('user_id', $student->id)
                ->whereCode($cleanOtp, 'parent_link', $student->id, $student->email)
                ->where('purpose', 'parent_link')
                ->where('used', false)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (!$otpRecord) {
                return ['status' => 'invalid_code'];
            }

            $ownerParentId = \Illuminate\Support\Facades\Cache::get("parent_link_otp_owner:{$student->id}:{$otpRecord->id}");
            if ($ownerParentId !== null && (int) $ownerParentId !== (int) $parent->id) {
                return ['status' => 'invalid_code'];
            }

            if (DB::table('parent_student')
                ->where('parent_id', $parent->id)
                ->where('student_id', $student->id)
                ->exists()) {
                return ['status' => 'already_linked'];
            }

            $otpRecord->forceFill(['used' => true])->save();
            \Illuminate\Support\Facades\Cache::forget("parent_link_otp_owner:{$student->id}:{$otpRecord->id}");
            Otp::clearFailedVerify($attemptScope, 'parent_link');
            Otp::clearFailedVerify($studentAttemptScope, 'parent_link');

            DB::table('parent_student')->insertOrIgnore([
                'parent_id' => $parent->id,
                'student_id' => $student->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (empty($student->guardian_email) && !empty($parent->email)) {
                $student->update(['guardian_email' => $parent->email]);
            }

            return ['status' => 'ok', 'student' => $student->fresh()];
        });

        if ($outcome['status'] === 'already_linked') {
            throw new DomainException("This student ({$student->name}) is already linked to your account.");
        }

        if ($outcome['status'] === 'invalid_code') {
            $fails = Otp::recordFailedVerify($attemptScope, 'parent_link');
            $studentFails = Otp::recordFailedVerify($studentAttemptScope, 'parent_link');
            if ($studentFails >= Otp::MAX_VERIFY_ATTEMPTS) {
                Otp::invalidatePrevious((int) $student->id, 'parent_link');
            }
            if ($fails >= Otp::MAX_VERIFY_ATTEMPTS || $studentFails >= Otp::MAX_VERIFY_ATTEMPTS) {
                throw new DomainException('Too many failed attempts. Please request a new linking code.');
            }
            throw new DomainException('Invalid student ID or expired confirmation code.');
        }

        /** @var User $student */
        $student = $outcome['student'];

        // Notify both parties and invalidate sidebar caches
        $this->notifyPair(
            $parent,
            $student,
            "You have successfully linked your account to student {$student->name} ({$student->student_number}).",
            "Your parent/guardian {$parent->name} ({$parent->email}) has linked to your student profile."
        );
        SidebarComposer::forgetParentCache((int) $parent->id);
        SidebarComposer::forgetStudentCache((int) $student->id);

        return $student;
    }

    /**
     * Generate an instant 6-digit Link Code for a logged-in student.
     * Valid for 15 minutes. Bypasses email delays entirely.
     */
    public function generateStudentLinkCode(User $student): array
    {
        if (!$student->isStudent()) {
            throw new Exception("Only student accounts can generate parent link codes.");
        }

        // Invalidate previous link codes for this student and reset attempt counter
        Otp::invalidatePrevious($student->id, 'student_parent_invite');
        Otp::clearFailedVerify($student->id, 'student_parent_invite');

        // Generate fresh 6-digit code with 15-minute expiration
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = Carbon::now()->addMinutes(15);

        $otp = Otp::create([
            'user_id'    => $student->id,
            'email'      => $student->email,
            'code'       => $code,
            'purpose'    => 'student_parent_invite',
            'used'       => false,
            'expires_at' => $expiresAt,
        ]);

        return [
            'code'               => $code,
            'expires_at'         => $expiresAt->toIso8601String(),
            'expires_in_seconds' => max(0, Carbon::now()->diffInSeconds($expiresAt, false)),
            'student_name'       => $student->name,
            'student_number'     => $student->student_number,
        ];
    }

    /**
     * Verify a 6-digit student link code and connect parent to the student.
     */
    public function verifyAndLinkWithStudentCode(User $parent, string $studentNumber, string $code): User
    {
        if (!$parent->isParent()) {
            throw new DomainException("Only parent accounts can link to students using this code.");
        }

        $cleanCode = trim($code);
        if (strlen($cleanCode) !== 6 || !ctype_digit($cleanCode)) {
            throw new DomainException("Please enter a valid 6-digit linking code.");
        }

        try {
            $student = $this->findStudent($studentNumber);
        } catch (Exception) {
            // Do not reveal whether a student ID belongs to an active account.
            throw new DomainException('Invalid student ID or expired Link Code.');
        }

        if ($parent->children()->where('student_id', $student->id)->exists()) {
            throw new DomainException("This student ({$student->name}) is already linked to your account.");
        }

        if (Otp::hasExceededVerifyAttempts($student->id, 'student_parent_invite')) {
            Otp::invalidatePrevious($student->id, 'student_parent_invite');
            throw new DomainException('Too many failed attempts. Ask the student to generate a new Link Code.');
        }

        $outcome = DB::transaction(function () use ($parent, $student, $cleanCode) {
            // Bind the bearer code to the student ID supplied by the parent;
            // codes are no longer resolved globally, so equal numeric codes
            // for different students cannot link the wrong child.
            $otpRecord = Otp::where('user_id', $student->id)
                ->whereCode($cleanCode, 'student_parent_invite', $student->id, $student->email)
                ->where('purpose', 'student_parent_invite')
                ->where('used', false)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (!$otpRecord) {
                return ['status' => 'invalid_code'];
            }

            if (DB::table('parent_student')
                ->where('parent_id', $parent->id)
                ->where('student_id', $student->id)
                ->exists()) {
                return ['status' => 'already_linked'];
            }

            $otpRecord->forceFill(['used' => true])->save();
            Otp::clearFailedVerify($student->id, 'student_parent_invite');
            DB::table('parent_student')->insertOrIgnore([
                'parent_id'  => $parent->id,
                'student_id' => $student->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (empty($student->guardian_email) && !empty($parent->email)) {
                $student->update(['guardian_email' => $parent->email]);
            }

            return ['status' => 'ok', 'student' => $student->fresh()];
        });

        if ($outcome['status'] === 'already_linked') {
            throw new DomainException("This student ({$student->name}) is already linked to your account.");
        }

        if ($outcome['status'] === 'invalid_code') {
            $fails = Otp::recordFailedVerify($student->id, 'student_parent_invite');
            if ($fails >= Otp::MAX_VERIFY_ATTEMPTS) {
                Otp::invalidatePrevious($student->id, 'student_parent_invite');
                throw new DomainException('Too many failed attempts. Ask the student to generate a new Link Code.');
            }
            throw new DomainException('Invalid student ID or expired Link Code.');
        }

        $student = $outcome['student'];

        // Send notifications and invalidate sidebar caches
        $this->notifyPair(
            $parent,
            $student,
            "Successfully linked to student {$student->name} ({$student->student_number}) via instant link code.",
            "Your parent/guardian {$parent->name} ({$parent->email}) has connected to your account using your Link Code."
        );
        SidebarComposer::forgetParentCache((int) $parent->id);
        SidebarComposer::forgetStudentCache((int) $student->id);

        return $student;
    }

    /**
     * Unlink a parent and a student. Can be invoked by parent or admin.
     * Students are not permitted to revoke their guardians.
     */
    public function unlink(User $actor, User $parent, User $student): void
    {
        // Authorization check: Actor must be the parent or a mutating admin (students cannot revoke guardian links)
        if ((int) $actor->id === (int) $student->id && !$actor->canMutateAsAdmin()) {
            throw new DomainException("Students are not authorized to revoke guardian connections.");
        }

        $isParentSelf = (int) $actor->id === (int) $parent->id && $parent->isParent();
        if (!$isParentSelf && !$actor->canMutateAsAdmin()) {
            throw new DomainException("You are not authorized to unlink this connection.");
        }

        DB::transaction(function () use ($actor, $parent, $student, $isParentSelf) {
            $lockedStudent = User::whereKey($student->id)->lockForUpdate()->firstOrFail();

            $deleted = DB::table('parent_student')
                ->where('parent_id', $parent->id)
                ->where('student_id', $lockedStudent->id)
                ->delete();

            if (!$deleted) {
                throw new DomainException("No active connection found between this parent and student.");
            }

            // Manage guardian_email fallback
            if ($lockedStudent->guardian_email === $parent->email) {
                $remainingParent = $lockedStudent->parents()
                    ->where('users.is_active', true)
                    ->first();
                $lockedStudent->update([
                    'guardian_email' => $remainingParent ? $remainingParent->email : null,
                ]);
            }

            // Notify active, opted-in parties about the unlink event
            if ($isParentSelf) {
                $this->notifyIfEligible($lockedStudent, [
                    'related_user_id' => $lockedStudent->id,
                    'sent_by' => $parent->id,
                    'type' => 'parent_unlinked',
                    'message' => "Your parent/guardian {$parent->name} has disconnected from your profile.",
                ]);
                $this->notifyIfEligible($parent, [
                    'related_user_id' => $lockedStudent->id,
                    'sent_by' => null,
                    'type' => 'student_unlinked',
                    'message' => "You have unlinked student {$lockedStudent->name} from your account.",
                ]);
            } else {
                $this->notifyIfEligible($lockedStudent, [
                    'related_user_id' => $lockedStudent->id,
                    'sent_by' => $actor->id,
                    'type' => 'parent_unlinked',
                    'message' => "An administrator has removed {$parent->name} from your linked guardians.",
                ]);
                $this->notifyIfEligible($parent, [
                    'related_user_id' => $lockedStudent->id,
                    'sent_by' => $actor->id,
                    'type' => 'student_unlinked',
                    'message' => "An administrator has unlinked student {$lockedStudent->name} from your account.",
                ]);

                activity('parents')
                    ->causedBy($actor)
                    ->performedOn($parent)
                    ->withProperties(['student_id' => $lockedStudent->id])
                    ->log("Unlinked student '{$lockedStudent->name}' from parent '{$parent->name}'");
            }
        });

        SidebarComposer::forgetParentCache((int) $parent->id);
        SidebarComposer::forgetStudentCache((int) $student->id);
    }

    /**
     * Direct linking performed by an Administrator.
     */
    public function linkDirectlyByAdmin(User $admin, User $parent, User $student): void
    {
        if (!$admin->canMutateAsAdmin()) {
            throw new DomainException("Only authorized administrators can perform administrative parent linking.");
        }
        if (!$parent->isParent() || !$parent->isActive()) {
            throw new DomainException("The selected parent account must be an active parent account.");
        }
        if (!$student->isStudent() || !$student->isActive() || $student->student_registration_pending) {
            throw new DomainException("The selected student account must be active and approved.");
        }

        DB::transaction(function () use ($admin, $parent, $student) {
            $lockedStudent = User::whereKey($student->id)->lockForUpdate()->firstOrFail();

            if (DB::table('parent_student')
                ->where('parent_id', $parent->id)
                ->where('student_id', $lockedStudent->id)
                ->exists()) {
                throw new DomainException("Parent {$parent->name} is already linked to {$lockedStudent->name}.");
            }

            DB::table('parent_student')->insertOrIgnore([
                'parent_id' => $parent->id,
                'student_id' => $lockedStudent->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (empty($lockedStudent->guardian_email) && !empty($parent->email)) {
                $lockedStudent->update(['guardian_email' => $parent->email]);
            }

            activity('parents')
                ->causedBy($admin)
                ->performedOn($parent)
                ->withProperties(['student_id' => $lockedStudent->id])
                ->log("Linked student '{$lockedStudent->name}' to parent '{$parent->name}'");
        });

        $this->notifyPair(
            $parent,
            $student,
            "An administrator linked your account to student {$student->name} ({$student->student_number}).",
            "An administrator linked parent/guardian {$parent->name} ({$parent->email}) to your profile.",
            (int) $admin->id
        );
        SidebarComposer::forgetParentCache((int) $parent->id);
        SidebarComposer::forgetStudentCache((int) $student->id);
    }

    /**
     * Resolve a student account strictly by student number (never by sequential primary key, email, or phone).
     */
    public function findStudent(string $studentNumber): User
    {
        $clean = trim($studentNumber);
        $stripped = trim((string) preg_replace('/^(?:student[\s_-]*(?:id|number|no|#)?|sn[\s:#_-]*|lrn[\s:#_-]*)\s*/i', '', $clean));
        $candidates = array_values(array_unique(array_filter([$clean, strtoupper($clean), $stripped, strtoupper($stripped)])));

        $student = $candidates !== []
            ? User::whereIn('student_number', $candidates)
                ->where('role', 'student')
                ->first()
            : null;

        if (!$student) {
            throw new Exception("Student not found with that Student ID.");
        }

        if (!$student->isActive() || $student->student_registration_pending) {
            throw new Exception('Student account could not be verified for linking.');
        }

        return $student;
    }

    /**
     * Helper to send notifications to both parent and student.
     */
    protected function notifyPair(User $parent, User $student, string $parentMsg, string $studentMsg, ?int $actorId = null): void
    {
        try {
            $this->notifyIfEligible($parent, [
                'related_user_id' => $student->id,
                'sent_by' => $actorId ?? $student->id,
                'type' => 'student_linked',
                'message' => $parentMsg,
            ]);

            $this->notifyIfEligible($student, [
                'related_user_id' => $student->id,
                'sent_by' => $actorId ?? $parent->id,
                'type' => 'parent_linked',
                'message' => $studentMsg,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Failed to dispatch link notification: " . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function notifyIfEligible(User $recipient, array $attributes): void
    {
        if (!$recipient->isActive()) {
            return;
        }
        $prefs = is_array($recipient->notification_preferences) ? $recipient->notification_preferences : [];
        if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) === false) {
            return;
        }

        Notification::create(array_merge([
            'user_id' => $recipient->id,
            'is_read' => false,
        ], $attributes));
    }
}

