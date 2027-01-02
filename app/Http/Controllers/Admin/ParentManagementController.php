<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\OtpService;
use App\Services\ParentService;
use App\View\Composers\SidebarComposer;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ParentManagementController extends Controller
{
    /**
     * Display a listing of parent/guardian accounts.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,inactive,linked,unlinked',
        ]);

        $query = User::where('role', 'parent')->with('children');

        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->whereLike('name', "%{$escaped}%", caseSensitive: false)
                    ->orWhereLike('email', "%{$escaped}%", caseSensitive: false)
                    ->orWhereLike('phone', "%{$escaped}%", caseSensitive: false)
                    ->orWhereHas('children', function ($cq) use ($escaped) {
                        $cq->whereLike('name', "%{$escaped}%", caseSensitive: false)
                            ->orWhereLike('student_number', "%{$escaped}%", caseSensitive: false);
                    });
            });
        }

        if (!empty($filters['status'])) {
            if ($filters['status'] === 'active') {
                $query->where('is_active', true);
            } elseif ($filters['status'] === 'inactive') {
                $query->where('is_active', false);
            } elseif ($filters['status'] === 'linked') {
                $query->has('children');
            } elseif ($filters['status'] === 'unlinked') {
                $query->doesntHave('children');
            }
        }

        $parents = $query->latest()->paginate(15)->withQueryString();

        $statsRow = User::query()
            ->where('role', 'parent')
            ->toBase()
            ->selectRaw(
                "COUNT(*) as total,
                SUM(CASE WHEN is_active = TRUE THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN is_active = FALSE THEN 1 ELSE 0 END) as inactive,
                SUM(CASE WHEN EXISTS (
                    SELECT 1 FROM parent_student
                    INNER JOIN users s ON s.id = parent_student.student_id
                    WHERE parent_student.parent_id = users.id
                      AND s.role = 'student'
                      AND s.deleted_at IS NULL
                ) THEN 1 ELSE 0 END) as linked"
            )
            ->first();

        $totalParents = (int) ($statsRow->total ?? 0);
        $linkedParents = (int) ($statsRow->linked ?? 0);
        $stats = [
            'total' => $totalParents,
            'active' => (int) ($statsRow->active ?? 0),
            'linked' => $linkedParents,
            'unlinked' => max(0, $totalParents - $linkedParents),
            'inactive' => (int) ($statsRow->inactive ?? 0),
        ];

        // All active, approved students for linking modal
        $students = User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->orderBy('name')
            ->get(['id', 'name', 'student_number', 'course', 'year_level', 'section']);

        return view('admin.parents.index', compact('parents', 'stats', 'students'));
    }

    /**
     * Store a newly created parent account.
     */
    public function store(Request $request)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : $request->input('email'),
        ]);

        $activeStudentRule = Rule::exists('users', 'id')->where(fn ($query) => $query
            ->where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->whereNull('deleted_at'));

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
                function ($attribute, $value, $fail) {
                    if (!OtpService::isValidGmailFormat(is_string($value) ? $value : '')) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'phone' => 'nullable|string|max:20',
            'student_id' => ['nullable', 'integer', $activeStudentRule],
            'student_ids' => 'nullable|array|max:20',
            'student_ids.*' => ['nullable', 'integer', $activeStudentRule],
            'student_number' => 'nullable|string|max:255',
        ]);

        [$parent, $linkedStudentNames, $linkedStudentIds] = DB::transaction(function () use ($request, $validated) {
            // Only the email owner can set the initial password through OTP recovery.
            $password = Str::random(48);

            $parent = User::forceCreate([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => isset($validated['phone']) && trim($validated['phone']) !== '' ? trim($validated['phone']) : null,
                'password' => Hash::make($password),
                'role' => 'parent',
                'is_active' => true,
                'email_verified_at' => null,
                'must_change_password' => true,
            ]);

            $studentIdsToLink = [];

            if (!empty($validated['student_ids']) && is_array($validated['student_ids'])) {
                foreach ($validated['student_ids'] as $sid) {
                    if ($sid) {
                        $studentIdsToLink[] = (int) $sid;
                    }
                }
            }

            if (!empty($validated['student_id'])) {
                $studentIdsToLink[] = (int) $validated['student_id'];
            }

            if ($request->filled('student_number')) {
                $rawNumbers = preg_split('/[,\s]+/', trim((string) $request->student_number), -1, PREG_SPLIT_NO_EMPTY);
                foreach (array_slice($rawNumbers ?: [], 0, 20) as $num) {
                    $st = $this->findActiveStudentByIdentifier($num);
                    if ($st) {
                        $studentIdsToLink[] = (int) $st->id;
                    }
                }
            }

            $studentIdsToLink = array_values(array_unique(array_filter($studentIdsToLink)));
            $linkedStudentNames = [];
            $linkedStudentIds = [];

            foreach ($studentIdsToLink as $sid) {
                $student = User::where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->lockForUpdate()
                    ->find($sid);

                if (!$student) {
                    continue;
                }

                DB::table('parent_student')->insertOrIgnore([
                    'parent_id' => $parent->id,
                    'student_id' => $student->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (empty($student->guardian_email)) {
                    $student->update(['guardian_email' => $parent->email]);
                }

                $linkedStudentNames[] = $student->name;
                $linkedStudentIds[] = (int) $student->id;

                $prefs = is_array($student->notification_preferences) ? $student->notification_preferences : [];
                if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) !== false) {
                    Notification::create([
                        'user_id' => $student->id,
                        'related_user_id' => $student->id,
                        'sent_by' => Auth::id() ?? $parent->id,
                        'type' => 'parent_linked',
                        'message' => "An administrator connected parent/guardian {$parent->name} ({$parent->email}) to your profile.",
                        'is_read' => false,
                    ]);
                }
            }

            activity('parents')
                ->causedBy(Auth::user())
                ->performedOn($parent)
                ->withProperties(['linked_student_ids' => $linkedStudentIds])
                ->log("Created parent account '{$parent->name}'");

            return [$parent, $linkedStudentNames, $linkedStudentIds];
        });

        SidebarComposer::forgetParentCache((int) $parent->id);
        foreach ($linkedStudentIds as $sid) {
            SidebarComposer::forgetStudentCache($sid);
        }
        AnalyticsService::forgetAdminDashboardCache();

        $linkNotice = !empty($linkedStudentNames)
            ? ' and connected to ' . implode(', ', $linkedStudentNames)
            : '';

        return redirect()->route('admin.parents.index')->with('success', "Parent account '{$parent->name}' registered successfully{$linkNotice}. Ask the parent to use Forgot Password with their registered email to set a password.");
    }

    /**
     * Update an existing parent account.
     */
    public function update(Request $request, User $parent)
    {
        abort_unless($parent->role === 'parent', 404);

        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : $request->input('email'),
        ]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($parent->id),
                function ($attribute, $value, $fail) {
                    if (!OtpService::isValidGmailFormat(is_string($value) ? $value : '')) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'phone' => 'nullable|string|max:20',
            'password' => ['nullable', strong_password_rule()],
            'student_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->whereNull('deleted_at')),
            ],
            'student_number' => 'nullable|string|max:255',
        ]);

        [$updatedParent, $linkedStudent] = DB::transaction(function () use ($request, $parent, $validated) {
            $locked = User::whereKey($parent->id)->where('role', 'parent')->lockForUpdate()->firstOrFail();
            $oldEmail = $locked->email;
            $newEmail = $validated['email'];

            $data = [
                'name' => $validated['name'],
                'email' => $newEmail,
                'phone' => isset($validated['phone']) && trim($validated['phone']) !== '' ? trim($validated['phone']) : null,
            ];

            $passwordChanged = $request->filled('password');
            $emailChanged = strcasecmp((string) $oldEmail, (string) $newEmail) !== 0;
            if ($passwordChanged) {
                $data['password'] = Hash::make($validated['password']);
                $data['must_change_password'] = true;
            }
            if ($passwordChanged || $emailChanged) {
                $data['remember_token'] = Str::random(60);
            }

            $locked->forceFill($data)->save();

            if ($passwordChanged || $emailChanged) {
                $this->revokeUserSessionsAndTokens($locked);
            }

            if ($oldEmail && $newEmail && strcasecmp($oldEmail, $newEmail) !== 0) {
                $childIds = DB::table('parent_student')
                    ->where('parent_id', $locked->id)
                    ->pluck('student_id')
                    ->all();
                if ($childIds !== []) {
                    User::whereIn('id', $childIds)
                        ->where('guardian_email', $oldEmail)
                        ->update(['guardian_email' => $newEmail]);
                }
            }

            // Connect additional student if provided
            $studentToLink = null;
            if (!empty($validated['student_id'])) {
                $studentToLink = User::where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->lockForUpdate()
                    ->find((int) $validated['student_id']);
            } elseif ($request->filled('student_number')) {
                $studentToLink = $this->findActiveStudentByIdentifier(trim((string) $request->student_number));
            }

            if ($studentToLink) {
                $inserted = DB::table('parent_student')->insertOrIgnore([
                    'parent_id' => $locked->id,
                    'student_id' => $studentToLink->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (empty($studentToLink->guardian_email)) {
                    $studentToLink->update(['guardian_email' => $locked->email]);
                }

                if ($inserted > 0) {
                    $studentPrefs = is_array($studentToLink->notification_preferences) ? $studentToLink->notification_preferences : [];
                    if (($studentPrefs['push_notifications'] ?? $studentPrefs['in_app'] ?? true) !== false) {
                        Notification::create([
                            'user_id' => $studentToLink->id,
                            'related_user_id' => $studentToLink->id,
                            'sent_by' => Auth::id(),
                            'type' => 'parent_linked',
                            'message' => "An administrator connected parent/guardian {$locked->name} ({$locked->email}) to your profile.",
                            'is_read' => false,
                        ]);
                    }
                }
            }

            activity('parents')
                ->causedBy(Auth::user())
                ->performedOn($locked)
                ->withProperties([
                    'password_reset' => $passwordChanged,
                    'linked_student_id' => $studentToLink?->id,
                ])
                ->log("Updated parent account '{$locked->name}'");

            return [$locked, $studentToLink];
        });

        if ($linkedStudent) {
            SidebarComposer::forgetStudentCache((int) $linkedStudent->id);
        }
        SidebarComposer::forgetParentCache((int) $updatedParent->id);
        AnalyticsService::forgetAdminDashboardCache();

        $linkNotice = $linkedStudent ? " and connected to student {$linkedStudent->name}" : '';

        return redirect()->route('admin.parents.index')->with('success', "Parent account '{$updatedParent->name}' updated successfully{$linkNotice}.");
    }

    /**
     * Deactivate a parent account.
     */
    public function deactivate(User $parent)
    {
        abort_unless($parent->role === 'parent', 404);

        DB::transaction(function () use ($parent) {
            $locked = User::whereKey($parent->id)->where('role', 'parent')->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'is_active' => false,
                'remember_token' => Str::random(60),
            ])->save();
            $this->revokeUserSessionsAndTokens($locked);

            activity('parents')
                ->causedBy(Auth::user())
                ->performedOn($locked)
                ->log("Deactivated parent account '{$locked->name}'");
        });

        SidebarComposer::forgetParentCache((int) $parent->id);
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.parents.index')->with('success', "Parent account '{$parent->name}' has been deactivated.");
    }

    /**
     * Reactivate a parent account (including restoring soft-deleted accounts).
     */
    public function reactivate($id)
    {
        if (!ctype_digit((string) $id) || (int) $id <= 0) {
            abort(404);
        }

        $parent = DB::transaction(function () use ($id) {
            $locked = User::withTrashed()
                ->where('role', 'parent')
                ->whereKey((int) $id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->trashed()) {
                $locked->restore();
            }
            $locked->forceFill(['is_active' => true])->save();

            activity('parents')
                ->causedBy(Auth::user())
                ->performedOn($locked)
                ->log("Reactivated parent account '{$locked->name}'");

            return $locked;
        });

        SidebarComposer::forgetParentCache((int) $parent->id);
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.parents.index')->with('success', "Parent account '{$parent->name}' has been reactivated.");
    }

    /**
     * Delete a parent account.
     */
    public function destroy(User $parent)
    {
        abort_unless($parent->role === 'parent', 404);

        [$name, $affectedStudentIds] = DB::transaction(function () use ($parent) {
            $locked = User::whereKey($parent->id)->where('role', 'parent')->lockForUpdate()->firstOrFail();
            $name = $locked->name;
            $parentEmail = $locked->email;

            $childIds = DB::table('parent_student')
                ->where('parent_id', $locked->id)
                ->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            DB::table('parent_student')->where('parent_id', $locked->id)->delete();

            if ($childIds !== [] && !empty($parentEmail)) {
                $children = User::whereIn('id', $childIds)
                    ->where('guardian_email', $parentEmail)
                    ->lockForUpdate()
                    ->get();

                foreach ($children as $child) {
                    $fallbackParent = $child->parents()
                        ->where('users.is_active', true)
                        ->first();
                    $child->update([
                        'guardian_email' => $fallbackParent?->email,
                    ]);
                }
            }

            $locked->forceFill([
                'is_active' => false,
                'remember_token' => Str::random(60),
            ])->save();
            $this->revokeUserSessionsAndTokens($locked);
            $locked->delete();

            activity('parents')
                ->causedBy(Auth::user())
                ->withProperties(['parent_id' => $parent->id, 'unlinked_student_ids' => $childIds])
                ->log("Deleted parent account '{$name}'");

            return [$name, $childIds];
        });

        SidebarComposer::forgetParentCache((int) $parent->id);
        foreach ($affectedStudentIds as $sid) {
            SidebarComposer::forgetStudentCache($sid);
        }
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.parents.index')->with('success', "Parent account '{$name}' deleted successfully.");
    }

    /**
     * Link a student to a parent.
     */
    public function linkStudent(Request $request, User $parent, ParentService $parentService)
    {
        abort_unless($parent->role === 'parent', 404);

        $validated = $request->validate([
            'student_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->whereNull('deleted_at')),
            ],
        ]);

        $student = User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->findOrFail((int) $validated['student_id']);

        try {
            $parentService->linkDirectlyByAdmin(auth()->user(), $parent, $student);
            AnalyticsService::forgetAdminDashboardCache();
            return redirect()->route('admin.parents.index')->with('success', "Student '{$student->name}' linked to parent '{$parent->name}' successfully.");
        } catch (DomainException $e) {
            return redirect()->route('admin.parents.index')->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            return redirect()->route('admin.parents.index')->with('error', 'Unable to link student to parent right now. Please try again.');
        }
    }

    /**
     * Unlink a student from a parent.
     */
    public function unlinkStudent(User $parent, User $student, ParentService $parentService)
    {
        abort_unless($parent->role === 'parent', 404);
        abort_unless($student->role === 'student', 404);

        try {
            $parentService->unlink(auth()->user(), $parent, $student);
            AnalyticsService::forgetAdminDashboardCache();
            return redirect()->route('admin.parents.index')->with('success', "Student '{$student->name}' unlinked from parent '{$parent->name}' successfully.");
        } catch (DomainException $e) {
            return redirect()->route('admin.parents.index')->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            return redirect()->route('admin.parents.index')->with('error', 'Unable to unlink student from parent right now. Please try again.');
        }
    }

    private function findActiveStudentByIdentifier(string $identifier): ?User
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return null;
        }

        $unpadded = ltrim($clean, '0');

        return User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->where(function ($q) use ($clean, $unpadded) {
                $q->where('student_number', $clean);
                if ($unpadded !== '' && $unpadded !== $clean) {
                    $q->orWhere('student_number', $unpadded);
                }
            })
            ->first();
    }

    private function revokeUserSessionsAndTokens(User $user): void
    {
        $user->tokens()->delete();

        try {
            Cache::put("user_session_invalidated_at:{$user->id}", microtime(true), now()->addDays(7));
            if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
                DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
            }
        } catch (\Throwable) {
        }
    }
}
