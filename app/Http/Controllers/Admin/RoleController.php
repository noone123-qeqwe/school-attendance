<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\SecurityAlertService;
use App\Services\StudentAssistantAssignmentService;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Only administrators can manage roles.');

        $validated = $request->validate([
            'role' => 'nullable|in:admin,teacher,student,parent',
            'search' => 'nullable|string|max:100',
        ]);

        $query = User::query();

        if (!empty($validated['role'])) {
            $query->where('role', $validated['role']);
        }

        if (!empty($validated['search'])) {
            $escaped = addcslashes(trim($validated['search']), '%_\\');
            $like = "%{$escaped}%";
            $query->where(function ($q) use ($like) {
                $q->whereLike('name', $like, caseSensitive: false)
                  ->orWhereLike('email', $like, caseSensitive: false)
                  ->orWhereLike('student_number', $like, caseSensitive: false)
                  ->orWhereLike('employee_id', $like, caseSensitive: false);
            });
        }

        $users = $query->latest()->paginate(15)->withQueryString();

        return view('admin.roles.index', compact('users'));
    }

    public function update(Request $request, User $role)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Only administrators can change roles.');

        $user = $role; // Route model binding uses 'role' as the parameter name

        $validated = $request->validate([
            'role' => 'required|in:admin,teacher,student,parent',
            'admin_sub_role' => 'required_if:role,admin|nullable|in:admin,auditor',
        ]);

        $newRole = $validated['role'];
        $newSubRole = $newRole === 'admin' ? $validated['admin_sub_role'] : null;

        abort_if(
            (int) $user->id === (int) Auth::id() &&
            ($newRole !== $user->role || $newSubRole !== $user->admin_sub_role),
            403,
            'Unauthorized. You cannot change your own role or sub-role.'
        );

        $oldRole = $user->role;
        $oldSubRole = $user->admin_sub_role;
        $roleChanged = false;

        $blockedLastAdmin = DB::transaction(function () use ($user, $newRole, $newSubRole, &$oldRole, &$oldSubRole, &$roleChanged): bool {
            // Single deterministic ORDER BY id lock prevents AB-BA deadlocks across concurrent role changes
            $lockedUsers = User::where(function ($q) use ($user) {
                    $q->whereKey($user->id)
                        ->orWhere(fn ($admins) => $admins->activeFullAdmins());
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var User|null $lockedUser */
            $lockedUser = $lockedUsers->firstWhere('id', $user->id);
            abort_if(!$lockedUser, 404);

            $oldRole = $lockedUser->role;
            $oldSubRole = $lockedUser->admin_sub_role;
            $roleChanged = ($newRole !== $oldRole) || ($newSubRole !== $oldSubRole);

            if ($lockedUser->canMutateAsAdmin() && ($newRole !== 'admin' || $newSubRole !== User::ADMIN_SUB_ROLE_FULL)) {
                $activeAdmins = $lockedUsers->filter(fn (User $candidate) => $candidate->canMutateAsAdmin())->count();
                if ($activeAdmins <= 1) {
                    return true;
                }
            }

            $lockedUser->forceFill([
                'role' => $newRole,
                'admin_sub_role' => $newSubRole,
                'remember_token' => Str::random(60),
            ])->save();

            return false;
        }, 3);

        if ($blockedLastAdmin) {
            return redirect()->route('admin.roles.index')
                ->with('error', 'Cannot demote the last active administrator.');
        }

        if ($roleChanged) {
            // Close orphaned teacher attendance sessions / QR tokens when demoting a teacher
            if ($oldRole === 'teacher' && $newRole !== 'teacher') {
                $subjectCodes = Subject::where('instructor_id', $user->id)->pluck('code')->all();
                DB::transaction(function () use ($user, $subjectCodes): void {
                    $sessions = AttendanceSession::where('active', true)
                        ->where(function ($q) use ($user, $subjectCodes) {
                            $q->where('created_by', $user->id);
                            if ($subjectCodes !== []) {
                                $q->orWhereIn('subject_code', $subjectCodes);
                            }
                        })
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($sessions as $session) {
                        $session->forceFill([
                            'active' => false,
                            'webauthn_challenge' => null,
                        ])->save();

                        AttendanceQrToken::where('attendance_session_id', $session->id)
                            ->whereNull('invalidated_at')
                            ->update([
                                'active_session_id' => null,
                                'invalidated_at' => now(),
                            ]);
                    }
                });
            }

            // Detach parent-student links and reconcile guardian_email when transitioning a parent out of parent role
            if ($oldRole === 'parent' && $newRole !== 'parent') {
                $affectedChildIds = DB::table('parent_student')
                    ->where('parent_id', $user->id)
                    ->pluck('student_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                if ($affectedChildIds !== []) {
                    sort($affectedChildIds);
                    DB::transaction(function () use ($user, $affectedChildIds): void {
                        DB::table('parent_student')->where('parent_id', $user->id)->delete();

                        foreach ($affectedChildIds as $childId) {
                            $child = User::whereKey($childId)->lockForUpdate()->first();
                            if (!$child || !$child->isStudent()) {
                                continue;
                            }
                            if (!empty($user->email) && strcasecmp((string) $child->guardian_email, (string) $user->email) === 0) {
                                $replacementEmail = $child->parents()
                                    ->where('users.role', 'parent')
                                    ->where(fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
                                    ->orderBy('users.id')
                                    ->value('users.email');

                                $child->forceFill(['guardian_email' => $replacementEmail])->save();
                            }
                        }
                    }, 3);

                    foreach ($affectedChildIds as $childId) {
                        SidebarComposer::forgetStudentCache($childId);
                    }
                }
            }

            // Revoke active student-assistant slots and parent links when transitioning a student out of student role
            if ($oldRole === 'student' && $newRole !== 'student') {
                $actor = Auth::user();
                $assignments = ClassStudentAssistant::with('subject')
                    ->where('student_id', $user->id)
                    ->whereNotNull('active_slot')
                    ->whereNull('revoked_at')
                    ->get();
                if ($actor instanceof User && $assignments->isNotEmpty()) {
                    $service = app(StudentAssistantAssignmentService::class);
                    foreach ($assignments as $assignment) {
                        if ($assignment->subject instanceof Subject) {
                            $service->revokeForStudentLifecycle($assignment->subject, $actor, $assignment, 'role_changed');
                        }
                    }
                }
                Cache::forget("student:assistant_codes:{$user->id}");

                $affectedParentIds = DB::table('parent_student')
                    ->where('student_id', $user->id)
                    ->pluck('parent_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                if ($affectedParentIds !== [] || $user->guardian_email !== null) {
                    DB::transaction(function () use ($user): void {
                        DB::table('parent_student')->where('student_id', $user->id)->delete();
                        User::whereKey($user->id)->update(['guardian_email' => null]);
                    });

                    foreach ($affectedParentIds as $parentId) {
                        SidebarComposer::forgetParentCache($parentId);
                    }
                }
            }

            // Revoke API tokens & active sessions across all session drivers so old privileges do not persist
            $user->tokens()->delete();
            try {
                Cache::put("user_session_invalidated_at:{$user->id}", microtime(true), now()->addDays(7));
                if (config('session.driver') === 'database') {
                    DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }
            } catch (\Throwable) {
            }

            activity('security')
                ->performedOn($user)
                ->causedBy(Auth::user())
                ->withProperties([
                    'old_role' => $oldRole,
                    'old_admin_sub_role' => $oldSubRole,
                    'new_role' => $newRole,
                    'new_admin_sub_role' => $newSubRole,
                    'ip' => $request->ip(),
                ])
                ->log('Updated user role and privileges');

            if ($oldRole === 'admin' || $newRole === 'admin') {
                $label = static fn (string $role, ?string $subRole): string => match (true) {
                    $role !== 'admin' => ucfirst($role),
                    $subRole === User::ADMIN_SUB_ROLE_AUDITOR => 'Auditor',
                    default => 'Administrator',
                };
                app(SecurityAlertService::class)->adminAction('admin_role_changed', 'Administrator access changed',
                    "{$user->name}: {$label($oldRole, $oldSubRole)} to {$label($newRole, $newSubRole)}");
            }

            SidebarComposer::forgetAllAdminCaches();
            SidebarComposer::forgetTeacherCache((int) $user->id);
            SidebarComposer::forgetStudentCache((int) $user->id);
            SidebarComposer::forgetParentCache((int) $user->id);
            AnalyticsService::forgetAdminDashboardCache();
        }

        return redirect()->route('admin.roles.index')->with('success', 'User role updated successfully.');
    }
}
