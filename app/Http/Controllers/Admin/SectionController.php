<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SectionController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'course_id' => 'nullable|integer']);
        $query = Section::with('course.department')->withCount('schedules');
        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->whereLike('name', "%{$escaped}%", caseSensitive: false);
        }
        if (!empty($filters['course_id'])) {
            $query->where('course_id', (int) $filters['course_id']);
        }
        $sections = $query->latest()->paginate(10)->withQueryString();
        $courses = Course::orderBy('code')->get();
        return view('admin.sections.index', compact('sections', 'courses'));
    }

    public function store(Request $request)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);

        $validated = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'year_level' => 'required|integer|between:1,5',
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('sections')->where(function ($query) use ($request) {
                    return $query->where('course_id', (int) $request->input('course_id'))
                        ->where('year_level', (int) $request->input('year_level'))
                        ->whereNull('deleted_at');
                }),
            ],
        ]);

        $section = Section::create([
            'course_id' => (int) $validated['course_id'],
            'year_level' => (int) $validated['year_level'],
            'name' => $validated['name'],
        ]);

        AnalyticsService::forgetAdminDashboardCache();

        activity('academic')
            ->causedBy(Auth::user())
            ->performedOn($section)
            ->log("Created section {$section->name} (Year {$section->year_level})");

        return redirect()->route('admin.sections.index')->with('success', 'Section created successfully.');
    }

    public function update(Request $request, Section $section)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);

        $validated = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'year_level' => 'required|integer|between:1,5',
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('sections')->where(function ($query) use ($request) {
                    return $query->where('course_id', (int) $request->input('course_id'))
                        ->where('year_level', (int) $request->input('year_level'))
                        ->whereNull('deleted_at');
                })->ignore($section->id),
            ],
        ]);

        $blocked = DB::transaction(function () use ($section, $validated) {
            $locked = Section::with('course')->whereKey($section->id)->lockForUpdate()->firstOrFail();

            $courseOrYearChanged = (int) $locked->course_id !== (int) $validated['course_id']
                || (int) $locked->year_level !== (int) $validated['year_level'];
            $nameChanged = strcasecmp(trim((string) $locked->name), trim((string) $validated['name'])) !== 0;

            if (($courseOrYearChanged || $nameChanged) && $locked->schedules()->exists()) {
                return 'Cannot change the course, year level, or name of a section that already has class schedules assigned.';
            }

            $oldCourseCode = mb_strtolower(trim((string) ($locked->course?->code ?? '')));
            $oldSectionName = mb_strtolower(trim((string) $locked->name));
            $oldYearLevel = (string) $locked->year_level;

            if ($courseOrYearChanged && $oldCourseCode !== '' && $oldSectionName !== '') {
                $hasStudents = User::where('role', 'student')
                    ->where('year_level', $oldYearLevel)
                    ->whereRaw('LOWER(TRIM(course)) = ?', [$oldCourseCode])
                    ->whereRaw('LOWER(TRIM(section)) = ?', [$oldSectionName])
                    ->exists();
                $hasSubjects = Subject::where('year_level', (int) $locked->year_level)
                    ->whereRaw('LOWER(TRIM(course)) = ?', [$oldCourseCode])
                    ->whereRaw('LOWER(TRIM(section)) = ?', [$oldSectionName])
                    ->exists();
                if ($hasStudents || $hasSubjects) {
                    return 'Cannot change the course or year level of a section that still has students or subjects assigned.';
                }
            }

            $locked->update([
                'course_id' => (int) $validated['course_id'],
                'year_level' => (int) $validated['year_level'],
                'name' => $validated['name'],
            ]);

            if ($nameChanged && !$courseOrYearChanged && $oldCourseCode !== '' && $oldSectionName !== '') {
                User::where('role', 'student')
                    ->where('year_level', $oldYearLevel)
                    ->whereRaw('LOWER(TRIM(course)) = ?', [$oldCourseCode])
                    ->whereRaw('LOWER(TRIM(section)) = ?', [$oldSectionName])
                    ->update(['section' => $validated['name']]);

                Subject::whereNull('mis_section_no')
                    ->where('year_level', (int) $locked->year_level)
                    ->whereRaw('LOWER(TRIM(course)) = ?', [$oldCourseCode])
                    ->whereRaw('LOWER(TRIM(section)) = ?', [$oldSectionName])
                    ->update(['section' => $validated['name']]);
            }

            activity('academic')
                ->causedBy(Auth::user())
                ->performedOn($locked)
                ->log("Updated section {$locked->name} (Year {$locked->year_level})");

            return null;
        });

        if ($blocked !== null) {
            return redirect()->route('admin.sections.index')->with('error', $blocked);
        }

        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.sections.index')->with('success', 'Section updated successfully.');
    }

    public function destroy(Section $section)
    {
        $blocked = DB::transaction(function () use ($section) {
            $locked = Section::with('course')->whereKey($section->id)->lockForUpdate()->firstOrFail();

            if ($locked->schedules()->exists()) {
                return 'Cannot delete this section because class schedules are still assigned to it.';
            }

            $courseCode = mb_strtolower(trim((string) ($locked->course?->code ?? '')));
            $sectionName = mb_strtolower(trim((string) $locked->name));
            if ($courseCode !== '' && $sectionName !== '') {
                $hasStudents = User::where('role', 'student')
                    ->where('year_level', (string) $locked->year_level)
                    ->whereRaw('LOWER(TRIM(course)) = ?', [$courseCode])
                    ->whereRaw('LOWER(TRIM(section)) = ?', [$sectionName])
                    ->exists();
                if ($hasStudents) {
                    return 'Cannot delete this section because students are still assigned to it.';
                }

                $hasSubjects = Subject::where('year_level', (int) $locked->year_level)
                    ->whereRaw('LOWER(TRIM(course)) = ?', [$courseCode])
                    ->whereRaw('LOWER(TRIM(section)) = ?', [$sectionName])
                    ->exists();
                if ($hasSubjects) {
                    return 'Cannot delete this section because active subjects are still assigned to it.';
                }
            }

            $name = $locked->name;
            $locked->delete();

            activity('academic')
                ->causedBy(Auth::user())
                ->withProperties(['section_id' => $section->id, 'name' => $name])
                ->log("Deleted section {$name}");

            return null;
        });

        if ($blocked !== null) {
            return redirect()->route('admin.sections.index')->with('error', $blocked);
        }

        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.sections.index')->with('success', 'Section deleted successfully.');
    }
}
