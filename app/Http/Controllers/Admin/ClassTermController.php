<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Services\AnalyticsService;
use App\Services\ClassScheduleLock;
use App\View\Composers\SidebarComposer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives many classes a term at once. A class without a term runs in every term.
 * MIS classes are left out because their term identifies them.
 */
class ClassTermController extends Controller
{
    private const LIMIT = 300;

    public function index(Request $request): View
    {
        $terms = AcademicYear::orderByDesc('start_date')->get();
        $from = $terms->firstWhere('id', $request->integer('term'));
        $classes = Subject::query()->whereNull('mis_section_no')->where('academic_year_id', $from?->id);

        $counts = (clone $classes)->toBase()->select('semester', DB::raw('count(*) as total'))->groupBy('semester')
            ->pluck('total', 'semester')->map(fn ($total): int => (int) $total)->all();
        $semester = $request->integer('semester');
        if (!in_array($semester, [1, 2, 3], true)) {
            $semester = $from->semester ?? $terms->firstWhere('is_current', true)->semester ?? 1;
            if (empty($counts[$semester]) && $counts !== []) {
                $semester = (int) min(array_keys($counts));
            }
        }

        return view('admin.class_terms.index', [
            'terms' => $terms,
            'from' => $from,
            'counts' => $counts,
            'semester' => $semester,
            'limit' => self::LIMIT,
            'classes' => $classes->where('semester', $semester)->with(['schedules', 'instructorUser:id,name'])
                ->orderBy('year_level')->orderBy('code')->limit(self::LIMIT)->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'classes' => ['required', 'array', 'max:' . self::LIMIT],
            'classes.*' => ['integer', 'distinct'],
            'from' => ['required', 'string'],
            'to' => ['required', 'string', 'different:from'],
        ], [
            'classes.required' => 'Choose at least one class.',
            'to.required' => 'Choose a term.',
            'to.different' => 'The classes are already there. Choose another term.',
        ]);

        $from = $this->term($data['from'], 'from');
        $to = $this->term($data['to'], 'to');
        $ids = array_map(intval(...), $data['classes']);

        $teachers = DB::transaction(function () use ($ids, $from, $to): array {
            ClassScheduleLock::acquire();
            $classes = Subject::whereKey($ids)->whereNull('mis_section_no')->where('academic_year_id', $from?->id)
                ->orderBy('code')->lockForUpdate()->get();
            if ($classes->count() !== count($ids)) {
                $this->refuse('Some of these classes were changed by someone else. Nothing was saved. Check the list and try again.');
            }

            if ($to !== null) {
                $wrong = $classes->filter(fn (Subject $class): bool => (int) $class->semester !== $to->semester);
                if ($wrong->isNotEmpty()) {
                    $this->refuse("Not a {$to->semester_label} class: {$wrong->pluck('code')->join(', ')}. Nothing was saved.");
                }

                $today = now('Asia/Manila')->toDateString();
                $runs = $to->is_current && $today >= $to->start_date->toDateString() && $today <= $to->end_date->toDateString();
                $open = $runs ? collect() : AttendanceSession::whereIn('subject_code', $classes->pluck('code'))
                    ->where('active', true)->distinct()->pluck('subject_code');
                if ($open->isNotEmpty()) {
                    $this->refuse("Attendance is open in {$open->join(', ')}. Close it first. Nothing was saved.");
                }
            }

            foreach ($classes as $class) {
                $class->update(['academic_year_id' => $to?->id]);
            }

            activity('academic')->causedBy(auth()->user())
                ->withProperties(['classes' => $classes->pluck('code')->all(), 'from' => $from?->id, 'to' => $to?->id])
                ->log("Changed the term of {$classes->count()} classes to " . $this->label($to));

            return $classes->pluck('instructor_id')->filter()->unique()->all();
        }, 3);

        foreach ($teachers as $id) {
            SidebarComposer::forgetTeacherCache((int) $id);
            AnalyticsService::forgetTeacherDashboardCache((int) $id);
        }
        AnalyticsService::forgetAdminDashboardCache();

        $count = count($ids);

        return back()->with('success', $count . ($count === 1 ? ' class' : ' classes') . ' moved to ' . $this->label($to) . '.');
    }

    private function term(string $value, string $field): ?AcademicYear
    {
        if ($value === 'none') {
            return null;
        }

        return (ctype_digit($value) ? AcademicYear::find((int) $value) : null)
            ?? throw ValidationException::withMessages([$field => 'This term no longer exists. Choose another one.']);
    }

    private function label(?AcademicYear $term): string
    {
        return $term === null ? 'no term' : "{$term->semester_label} {$term->name}";
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['classes' => $message]);
    }
}
