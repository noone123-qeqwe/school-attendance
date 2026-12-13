<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'sort' => 'nullable|in:newest,name']);
        $query = Department::withCount('courses');
        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(fn ($q) => $q->whereLike('code', "%{$escaped}%", caseSensitive: false)->orWhereLike('name', "%{$escaped}%", caseSensitive: false));
        }
        ($filters['sort'] ?? 'newest') === 'name' ? $query->orderBy('name') : $query->latest();
        $departments = $query->paginate(10)->withQueryString();
        return view('admin.departments.index', compact('departments'));
    }

    public function store(Request $request)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'code' => is_string($request->input('code')) ? strtoupper(trim($request->input('code'))) : $request->input('code'),
        ]);

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:departments,name',
            'code' => 'required|string|max:20|unique:departments,code',
            'description' => 'nullable|string|max:1000',
        ]);

        $department = Department::create([
            'name' => $validated['name'],
            'code' => $validated['code'],
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
        ]);

        AnalyticsService::forgetAdminDashboardCache();

        activity('academic')
            ->causedBy(Auth::user())
            ->performedOn($department)
            ->log("Created department {$department->code} ({$department->name})");

        return redirect()->route('admin.departments.index')->with('success', 'Department created successfully.');
    }

    public function update(Request $request, Department $department)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'code' => is_string($request->input('code')) ? strtoupper(trim($request->input('code'))) : $request->input('code'),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->ignore($department->id)],
            'code' => ['required', 'string', 'max:20', Rule::unique('departments', 'code')->ignore($department->id)],
            'description' => 'nullable|string|max:1000',
        ]);

        $department->update([
            'name' => $validated['name'],
            'code' => $validated['code'],
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
        ]);

        AnalyticsService::forgetAdminDashboardCache();

        activity('academic')
            ->causedBy(Auth::user())
            ->performedOn($department)
            ->log("Updated department {$department->code} ({$department->name})");

        return redirect()->route('admin.departments.index')->with('success', 'Department updated successfully.');
    }

    public function destroy(Department $department)
    {
        $blocked = DB::transaction(function () use ($department) {
            $locked = Department::whereKey($department->id)->lockForUpdate()->firstOrFail();

            if ($locked->courses()->exists()) {
                return 'Cannot delete this department because one or more courses are still assigned to it.';
            }

            $code = $locked->code;
            $name = $locked->name;
            $locked->delete();

            activity('academic')
                ->causedBy(Auth::user())
                ->withProperties(['department_id' => $department->id, 'code' => $code])
                ->log("Deleted department {$code} ({$name})");

            return null;
        });

        if ($blocked !== null) {
            return redirect()->route('admin.departments.index')->with('error', $blocked);
        }

        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.departments.index')->with('success', 'Department deleted successfully.');
    }
}
