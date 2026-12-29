<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Setting;
use App\Models\Subject;
use App\Rules\ValidAcademicYear;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademicYearController extends Controller
{
    /**
     * Display a listing of academic years and semesters.
     */
    public function index()
    {
        $academicYears = AcademicYear::withCount('attendances')
            ->orderBy('is_current', 'desc')
            ->orderBy('start_date', 'desc')
            ->paginate(15);

        // The current year sorts first, so it is normally on the page already.
        $currentAcademicYear = $academicYears->getCollection()->firstWhere('is_current', true)
            ?? AcademicYear::withCount('attendances')->where('is_current', true)->first();

        $classesWithoutTerm = Subject::whereNull('academic_year_id')->count();

        return view('admin.academic_years.index', compact('academicYears', 'currentAcademicYear', 'classesWithoutTerm'));
    }

    /**
     * Store a newly created academic year in storage.
     */
    public function store(Request $request)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);

        $semesterInput = $request->input('semester');
        $hasValidSemester = is_scalar($semesterInput) && in_array((string) $semesterInput, ['1', '2', '3'], true);

        $nameRules = ['required', 'string', 'max:50', new ValidAcademicYear($request->input('start_date'), $request->input('end_date'))];
        if ($hasValidSemester) {
            $nameRules[] = Rule::unique('academic_years', 'name')
                ->where(fn ($query) => $query->where('semester', (int) $semesterInput));
        }

        $validated = $request->validate([
            'semester' => 'bail|required|integer|in:1,2,3',
            'name' => $nameRules,
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after:start_date',
            'is_current' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($request, $validated) {
            AcademicYear::query()->orderBy('id')->lockForUpdate()->get(['id']);

            $duplicate = AcademicYear::where('name', $validated['name'])
                ->where('semester', (int) $validated['semester'])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'name' => 'This academic year and semester already exists.',
                ]);
            }

            $isCurrent = $request->boolean('is_current');
            if ($isCurrent) {
                AcademicYear::query()->update(['is_current' => false]);
            }

            $academicYear = AcademicYear::create([
                'name' => $validated['name'],
                'semester' => (int) $validated['semester'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'is_current' => $isCurrent,
            ]);

            if ($isCurrent) {
                Setting::updateOrCreate(['key' => 'academic_year'], ['value' => $academicYear->name]);
                Setting::updateOrCreate(['key' => 'current_semester'], ['value' => $academicYear->semester_label]);
                DB::afterCommit(static function () {
                    Setting::flushCache();
                    Cache::forget('current_academic_year_start');
                    Cache::forget('academic_year:current_id:v1');
                    AnalyticsService::forgetAdminDashboardCache();
                });
            }

            activity('academic')
                ->performedOn($academicYear)
                ->causedBy(Auth::user())
                ->log("Created academic year: {$academicYear->name} - {$academicYear->semester_label}");
        });

        return redirect()->route('admin.academic-years.index')->with('success', 'Academic year term created successfully.');
    }

    /**
     * Update the specified academic year in storage.
     */
    public function update(Request $request, AcademicYear $academicYear)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);

        $semesterInput = $request->input('semester');
        $hasValidSemester = is_scalar($semesterInput) && in_array((string) $semesterInput, ['1', '2', '3'], true);

        $nameRules = ['required', 'string', 'max:50', new ValidAcademicYear($request->input('start_date'), $request->input('end_date'))];
        if ($hasValidSemester) {
            $nameRules[] = Rule::unique('academic_years', 'name')
                ->where(fn ($query) => $query->where('semester', (int) $semesterInput))
                ->ignore($academicYear->id);
        }

        $validated = $request->validate([
            'semester' => 'bail|required|integer|in:1,2,3',
            'name' => $nameRules,
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after:start_date',
            'is_current' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($request, $academicYear, $validated) {
            AcademicYear::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = AcademicYear::whereKey($academicYear->id)->lockForUpdate()->firstOrFail();

            $duplicate = AcademicYear::where('name', $validated['name'])
                ->where('semester', (int) $validated['semester'])
                ->where('id', '!=', $locked->id)
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'name' => 'This academic year and semester already exists.',
                ]);
            }

            $wasCurrent = (bool) $locked->is_current;
            $isCurrent = $request->boolean('is_current');
            if ($wasCurrent && !$isCurrent) {
                $hasAnotherActive = AcademicYear::where('id', '!=', $locked->id)
                    ->where('is_current', true)
                    ->exists();
                if (!$hasAnotherActive) {
                    throw ValidationException::withMessages([
                        'is_current' => 'At least one academic term must remain active. Activate another term first.',
                    ]);
                }
            }

            if ($isCurrent) {
                AcademicYear::where('id', '!=', $locked->id)->update(['is_current' => false]);
            }

            $locked->update([
                'name' => $validated['name'],
                'semester' => (int) $validated['semester'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'is_current' => $isCurrent,
            ]);

            if ($isCurrent) {
                Setting::updateOrCreate(['key' => 'academic_year'], ['value' => $locked->name]);
                Setting::updateOrCreate(['key' => 'current_semester'], ['value' => $locked->semester_label]);
            }

            if ($isCurrent || $wasCurrent) {
                DB::afterCommit(static function () {
                    Setting::flushCache();
                    Cache::forget('current_academic_year_start');
                    Cache::forget('academic_year:current_id:v1');
                    AnalyticsService::forgetAdminDashboardCache();
                });
            }

            activity('academic')
                ->performedOn($locked)
                ->causedBy(Auth::user())
                ->log("Updated academic year: {$locked->name} - {$locked->semester_label}");
        });

        return redirect()->route('admin.academic-years.index')->with('success', 'Academic year term updated successfully.');
    }

    /**
     * Set the specified academic year as the active current term.
     */
    public function setCurrent(AcademicYear $academicYear)
    {
        $activated = DB::transaction(function () use ($academicYear) {
            AcademicYear::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = AcademicYear::whereKey($academicYear->id)->lockForUpdate()->firstOrFail();

            AcademicYear::query()->update(['is_current' => false]);
            $locked->update(['is_current' => true]);

            Setting::updateOrCreate(['key' => 'academic_year'], ['value' => $locked->name]);
            Setting::updateOrCreate(['key' => 'current_semester'], ['value' => $locked->semester_label]);

            DB::afterCommit(static function () {
                Setting::flushCache();
                Cache::forget('current_academic_year_start');
                Cache::forget('academic_year:current_id:v1');
                AnalyticsService::forgetAdminDashboardCache();
            });

            activity('academic')
                ->performedOn($locked)
                ->causedBy(Auth::user())
                ->log("Activated academic year: {$locked->name} - {$locked->semester_label}");

            return $locked;
        });

        return back()->with('success', "Active term switched to {$activated->name} ({$activated->semester_label}).");
    }

    /**
     * Remove the specified academic year from storage.
     */
    public function destroy(AcademicYear $academicYear)
    {
        $blocked = DB::transaction(function () use ($academicYear) {
            $locked = AcademicYear::whereKey($academicYear->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_current) {
                return 'Cannot delete the currently active academic year. Switch active terms first.';
            }

            if ($locked->attendances()->withTrashed()->exists()) {
                return 'Cannot delete this academic year because attendance records are associated with it.';
            }

            if (Subject::withTrashed()->where('academic_year_id', $locked->id)->exists()) {
                return 'Cannot delete this academic year because classes belong to it.';
            }

            $name = "{$locked->name} ({$locked->semester_label})";
            $locked->delete();

            activity('academic')
                ->causedBy(Auth::user())
                ->withProperties(['academic_year_id' => $academicYear->id])
                ->log("Deleted academic year term: {$name}");

            return null;
        });

        if ($blocked !== null) {
            return back()->with('error', $blocked);
        }

        return redirect()->route('admin.academic-years.index')->with('success', 'Academic year term deleted successfully.');
    }
}
