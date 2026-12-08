<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AnalyticsService;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403, 'Unauthorized. Only super_admin can manage roles.');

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
                $q->where('name', 'like', $like)
                  ->orWhere('email', 'like', $like)
                  ->orWhere('student_number', 'like', $like)
                  ->orWhere('employee_id', 'like', $like);
            });
        }

        $users = $query->latest()->paginate(15)->withQueryString();

        return view('admin.roles.index', compact('users'));
    }

    public function update(Request $request, User $role)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403, 'Unauthorized. Only super_admin can change roles.');

        $user = $role; // Route model binding uses 'role' as the parameter name

        $validated = $request->validate([
            'role' => 'required|in:admin,teacher,student,parent',
            'admin_sub_role' => 'required_if:role,admin|nullable|in:super_admin,data_entry,auditor',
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
        $roleChanged = ($newRole !== $oldRole) || ($newSubRole !== $oldSubRole);

        $blockedLastSuperAdmin = DB::transaction(function () use ($user, $newRole, $newSubRole): bool {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($lockedUser->isSuperAdmin() && $lockedUser->isActive() && ($newRole !== 'admin' || $newSubRole !== 'super_admin')) {
                $activeSuperAdmins = User::where('role', 'admin')
                    ->where('admin_sub_role', 'super_admin')
                    ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id'])
                    ->count();
                if ($activeSuperAdmins <= 1) {
                    return true;
                }
            }

            $lockedUser->forceFill([
                'role' => $newRole,
                'admin_sub_role' => $newSubRole,
                'remember_token' => Str::random(60),
            ])->save();

            return false;
        });

        if ($blockedLastSuperAdmin) {
            return redirect()->route('admin.roles.index')
                ->with('error', 'Cannot demote the last active Super Admin account.');
        }

        if ($roleChanged) {
            // Revoke API tokens & active database sessions so old privileges do not persist
            $user->tokens()->delete();
            try {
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

            SidebarComposer::forgetAllAdminCaches();
            SidebarComposer::forgetTeacherCache((int) $user->id);
            SidebarComposer::forgetStudentCache((int) $user->id);
            SidebarComposer::forgetParentCache((int) $user->id);
            AnalyticsService::forgetAdminDashboardCache();
        }

        return redirect()->route('admin.roles.index')->with('success', 'User role updated successfully.');
    }
}
