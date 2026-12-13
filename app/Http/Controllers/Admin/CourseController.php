<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Department;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'department_id' => 'nullable|integer']);
        $query = Course::with('department')->withCount('sections');
        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(fn ($q) => $q->whereLike('code', "%{$escaped}%", caseSensitive: false)->orWhereLike('name', "%{$escaped}%", caseSensitive: false));
        }
        if (!empty($filters['department_id'])) {
            $query->where('department_id', (int) $filters['department_id']);
        }
        $courses = $query->latest()->paginate(10)->withQueryString();
        $departments = Department::orderBy('name')->get();
        return view('admin.courses.index', compact('courses', 'departments'));
    }

    public function store(Request $request)
    {
        $request->merge([
            'code' => is_string($request->input('code')) ? strtoupper(trim($request->input('code'))) : $request->input('code'),
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);

        $validated = $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'code' => 'required|string|max:50|unique:courses,code',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $course = Course::create([
            'department_id' => (int) $validated['department_id'],
            'code' => $validated['code'],
            'name' => $validated['name'],
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
        ]);

        AnalyticsService::forgetAdminDashboardCache();

        activity('academic')
            ->causedBy(Auth::user())
            ->performedOn($course)
            ->log("Created course {$course->code} ({$course->name})");

        return redirect()->route('admin.courses.index')->with('success', 'Course created successfully.');
    }

    public function update(Request $request, Course $course)
    {
        $request->merge([
            'code' => is_string($request->input('code')) ? strtoupper(trim($request->input('code'))) : $request->input('code'),
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);

        $validated = $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'code' => ['required', 'string', 'max:50', Rule::unique('courses', 'code')->ignore($course->id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($course, $validated) {
            $locked = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();
            $oldCode = (string) $locked->code;
            $newCode = (string) $validated['code'];

            $locked->update([
                'department_id' => (int) $validated['department_id'],
                'code' => $newCode,
                'name' => $validated['name'],
                'description' => isset($validated['description']) ? trim($validated['description']) : null,
            ]);

            if (strcasecmp($oldCode, $newCode) !== 0 && $oldCode !== '') {
                Subject::whereRaw('LOWER(TRIM(course)) = ?', [mb_strtolower(trim($oldCode))])
                    ->update(['course' => $newCode]);
                User::where('role', 'student')
                    ->whereRaw('LOWER(TRIM(course)) = ?', [mb_strtolower(trim($oldCode))])
                    ->update(['course' => $newCode]);
            }

            activity('academic')
                ->causedBy(Auth::user())
                ->performedOn($locked)
                ->log("Updated course {$locked->code} ({$locked->name})");
        });

        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.courses.index')->with('success', 'Course updated successfully.');
    }

    public function destroy(Course $course)
    {
        $blocked = DB::transaction(function () use ($course) {
            $locked = Course::whereKey($course->id)->lockForUpdate()->firstOrFail();

            if ($locked->sections()->exists()) {
                return 'Cannot delete this course because one or more sections belong to it.';
            }

            $normalizedCode = mb_strtolower(trim((string) $locked->code));
            if ($normalizedCode !== '' && Subject::whereRaw('LOWER(TRIM(course)) = ?', [$normalizedCode])->exists()) {
                return 'Cannot delete this course because active subjects reference its course code.';
            }

            if ($normalizedCode !== '' && User::where('role', 'student')->whereRaw('LOWER(TRIM(course)) = ?', [$normalizedCode])->exists()) {
                return 'Cannot delete this course because students are currently enrolled under it.';
            }

            $code = $locked->code;
            $name = $locked->name;
            $locked->delete();

            activity('academic')
                ->causedBy(Auth::user())
                ->withProperties(['course_id' => $course->id, 'code' => $code])
                ->log("Deleted course {$code} ({$name})");

            return null;
        });

        if ($blocked !== null) {
            return redirect()->route('admin.courses.index')->with('error', $blocked);
        }

        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.courses.index')->with('success', 'Course deleted successfully.');
    }
}
