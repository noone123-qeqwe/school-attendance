<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\ClassSchedule;
use App\Models\Schedule;
use App\Models\SchedulePublication;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Rules\ValidScheduleSlot;
use App\Services\AnalyticsService;
use App\Services\ClassScheduleLock;
use App\Services\SchedulePublicationService;
use App\View\Composers\SidebarComposer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClassScheduleController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'day' => 'nullable|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday',
            'section_id' => 'nullable|integer',
            'subject_id' => 'nullable|integer',
        ]);

        $query = ClassSchedule::with(['subject', 'teacher', 'section.course'])->latest();

        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->whereLike('room', "%{$escaped}%", caseSensitive: false)
                    ->orWhereHas('subject', function ($sq) use ($escaped) {
                        $sq->whereLike('code', "%{$escaped}%", caseSensitive: false)
                            ->orWhereLike('name', "%{$escaped}%", caseSensitive: false);
                    })
                    ->orWhereHas('teacher', function ($tq) use ($escaped) {
                        $tq->whereLike('name', "%{$escaped}%", caseSensitive: false);
                    })
                    ->orWhereHas('section', function ($secq) use ($escaped) {
                        $secq->whereLike('name', "%{$escaped}%", caseSensitive: false);
                    });
            });
        }

        if (!empty($filters['day'])) {
            $query->where('day_of_week', $filters['day']);
        }

        if (!empty($filters['section_id'])) {
            $query->where('section_id', (int) $filters['section_id']);
        }

        if (!empty($filters['subject_id'])) {
            $query->where('subject_id', (int) $filters['subject_id']);
        }

        $schedules = $query->paginate(15)->withQueryString();
        $misSlots = $this->misSlots($filters);
        $subjects = Subject::orderBy('code')->get();
        $sections = Section::with('course')->orderBy('name')->get();
        $teachers = User::where('role', 'teacher')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $statsRow = ClassSchedule::query()
            ->toBase()
            ->selectRaw('COUNT(*) as total, COUNT(DISTINCT subject_id) as subjects, COUNT(DISTINCT section_id) as sections, COUNT(DISTINCT room) as rooms')
            ->first();

        $stats = [
            'total' => (int) ($statsRow->total ?? 0),
            'subjects' => (int) ($statsRow->subjects ?? 0),
            'sections' => (int) ($statsRow->sections ?? 0),
            'rooms' => (int) ($statsRow->rooms ?? 0),
        ];

        $academicYear = AcademicYear::current();
        $publication = $academicYear
            ? SchedulePublication::query()->where('academic_year_id', $academicYear->id)->first()
            : null;
        $publicationStatus = $academicYear ? app(SchedulePublicationService::class)->status($academicYear) : null;
        $isSchedulePublished = $publication && $publicationStatus
            && hash_equals($publication->schedule_hash, $publicationStatus['hash']);

        return view('admin.class_schedules.index', compact(
            'schedules', 'misSlots', 'subjects', 'sections', 'teachers', 'stats',
            'academicYear', 'publication', 'publicationStatus', 'isSchedulePublished',
        ));
    }

    /**
     * Meeting times of classes from MIS. They have no student block, so they are not in class_schedules.
     *
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, Schedule>
     */
    private function misSlots(array $filters): LengthAwarePaginator
    {
        $search = addcslashes(trim((string) ($filters['search'] ?? '')), '%_\\');

        return Schedule::query()
            ->with(['subject.instructorUser', 'subject.academicYear'])
            ->whereHas('subject', fn ($q) => $q->whereNotNull('mis_section_no'))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->whereLike('room', "%{$search}%", caseSensitive: false)
                ->orWhereHas('subject', fn ($sq) => $sq->where(fn ($any) => $any
                    ->whereLike('code', "%{$search}%", caseSensitive: false)
                    ->orWhereLike('name', "%{$search}%", caseSensitive: false)
                    ->orWhereHas('instructorUser', fn ($tq) => $tq->whereLike('name', "%{$search}%", caseSensitive: false))))))
            ->when(!empty($filters['day']), fn ($query) => $query->where('day', $filters['day']))
            ->when(!empty($filters['subject_id']), fn ($query) => $query->where('subject_id', (int) $filters['subject_id']))
            ->when(!empty($filters['section_id']), fn ($query) => $query->whereRaw('1 = 0'))
            ->latest('id')
            ->paginate(15, ['*'], 'mis_page')
            ->withQueryString();
    }

    public function publish(Request $request, SchedulePublicationService $publicationService)
    {
        $result = DB::transaction(function () use ($request, $publicationService) {
            ClassScheduleLock::acquire();
            $academicYear = AcademicYear::query()->current()->lockForUpdate()->first();
            if (!$academicYear) {
                throw ValidationException::withMessages([
                    'publish' => 'Set a current academic term before publishing schedules.',
                ]);
            }

            $res = $publicationService->publish($academicYear, (int) $request->user()->id);

            if ($res['published']) {
                activity('academic')
                    ->causedBy($request->user())
                    ->performedOn($academicYear)
                    ->withProperties(['notified' => $res['notified']])
                    ->log("Published class schedules for {$academicYear->name} ({$academicYear->semester_label})");
            }

            return $res;
        }, 3);

        if (!$result['published']) {
            return redirect()->route('admin.class-schedules.index')
                ->with('info', 'These schedules are already published. No duplicate notifications were sent.');
        }

        return redirect()->route('admin.class-schedules.index')->with(
            'success',
            "Schedules published. {$result['notified']} student and teacher notification(s) sent.",
        );
    }

    public function store(Request $request)
    {
        $teacherId = DB::transaction(function () use ($request) {
            ClassScheduleLock::acquire();
            $subject = $this->validateScheduleRequest($request);

            $startTime = Carbon::parse($request->start_time)->format('H:i');
            $endTime = Carbon::parse($request->end_time)->format('H:i');
            $room = trim((string) $request->room);
            $slot = $this->attendanceSlot((int) $request->subject_id, $request->day_of_week, $startTime, $endTime);

            $created = ClassSchedule::create([
                'subject_id' => (int) $request->subject_id,
                'teacher_id' => (int) $request->teacher_id,
                'section_id' => (int) $request->section_id,
                'day_of_week' => $request->day_of_week,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'room' => $room,
            ]);

            $this->assignUnownedSubject($subject, (int) $request->teacher_id);
            $this->syncAttendanceSchedule(null, $slot, $room);

            activity('academic')
                ->causedBy(Auth::user())
                ->performedOn($created)
                ->log("Created class schedule for {$subject->code} ({$request->day_of_week} {$startTime}-{$endTime})");

            return (int) $request->teacher_id;
        }, 3);

        $this->flushScheduleCaches([$teacherId]);

        return redirect()->route('admin.class-schedules.index')->with('success', 'Class schedule assigned successfully.');
    }

    public function update(Request $request, ClassSchedule $classSchedule)
    {
        $teacherIds = DB::transaction(function () use ($request, $classSchedule) {
            ClassScheduleLock::acquire();
            $classSchedule = ClassSchedule::whereKey($classSchedule->id)->lockForUpdate()->firstOrFail();
            $oldTeacherId = (int) $classSchedule->teacher_id;
            $subject = $this->validateScheduleRequest($request, $classSchedule);

            $startTime = Carbon::parse($request->start_time)->format('H:i');
            $endTime = Carbon::parse($request->end_time)->format('H:i');
            $oldSlot = $this->attendanceSlot(
                (int) $classSchedule->subject_id,
                $classSchedule->day_of_week,
                Carbon::parse($classSchedule->start_time)->format('H:i'),
                Carbon::parse($classSchedule->end_time)->format('H:i'),
            );
            $newSlot = $this->attendanceSlot((int) $request->subject_id, $request->day_of_week, $startTime, $endTime);
            $room = trim((string) $request->room);

            $classSchedule->update([
                'subject_id' => (int) $request->subject_id,
                'teacher_id' => (int) $request->teacher_id,
                'section_id' => (int) $request->section_id,
                'day_of_week' => $request->day_of_week,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'room' => $room,
            ]);

            $this->assignUnownedSubject($subject, (int) $request->teacher_id);
            $this->syncAttendanceSchedule($oldSlot, $newSlot, $room);

            activity('academic')
                ->causedBy(Auth::user())
                ->performedOn($classSchedule)
                ->log("Updated class schedule for {$subject->code} ({$request->day_of_week} {$startTime}-{$endTime})");

            return array_values(array_unique([$oldTeacherId, (int) $request->teacher_id]));
        }, 3);

        $this->flushScheduleCaches($teacherIds);

        return redirect()->route('admin.class-schedules.index')->with('success', 'Class schedule updated successfully.');
    }

    private function validateScheduleRequest(Request $request, ?ClassSchedule $current = null): Subject
    {
        $request->validate([
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->whereNull('deleted_at')],
            'teacher_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'teacher')
                    ->where('is_active', true)
                    ->whereNull('deleted_at')),
            ],
            'section_id' => ['required', 'integer', Rule::exists('sections', 'id')->whereNull('deleted_at')],
            'day_of_week' => 'required|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'room' => [
                'required',
                'string',
                'max:50',
                new ValidScheduleSlot(
                    is_scalar($request->input('day_of_week')) ? (string) $request->input('day_of_week') : '',
                    is_scalar($request->input('start_time')) ? (string) $request->input('start_time') : '',
                    is_scalar($request->input('end_time')) ? (string) $request->input('end_time') : '',
                    $request->filled('teacher_id') && is_scalar($request->input('teacher_id')) ? (int) $request->input('teacher_id') : null,
                    is_scalar($request->input('room')) ? (string) $request->input('room') : '',
                    $current?->id,
                    $request->filled('section_id') && is_scalar($request->input('section_id')) ? (int) $request->input('section_id') : null,
                    is_scalar($request->input('subject_id')) ? Subject::find((int) $request->input('subject_id')) : null,
                ),
            ],
        ]);

        $subject = Subject::findOrFail((int) $request->subject_id);
        $teacherId = (int) $request->teacher_id;
        if ($subject->instructor_id !== null && (int) $subject->instructor_id !== $teacherId) {
            throw ValidationException::withMessages(['teacher_id' => 'This class is assigned to another teacher. Change the teacher of the class first.']);
        }

        $differentTeacherAssigned = ClassSchedule::query()
            ->where('subject_id', $subject->id)
            ->when($current, fn ($query) => $query->whereKeyNot($current->id))
            ->where('teacher_id', '!=', $teacherId)
            ->exists();
        if ($differentTeacherAssigned) {
            throw ValidationException::withMessages(['teacher_id' => 'All schedules for a class must use the same teacher.']);
        }

        $section = Section::with('course')->findOrFail((int) $request->section_id);
        if ((int) $subject->year_level !== (int) $section->year_level
            || (filled($subject->course) && strcasecmp(trim((string) $subject->course), trim((string) $section->course?->code)) !== 0)
            || (filled($subject->section) && strcasecmp(trim((string) $subject->section), trim((string) $section->name)) !== 0)) {
            throw ValidationException::withMessages(['section_id' => 'The section must match the course, year level, and section of the class.']);
        }

        return $subject;
    }

    public function destroy(ClassSchedule $classSchedule)
    {
        $teacherId = DB::transaction(function () use ($classSchedule) {
            ClassScheduleLock::acquire();
            $classSchedule = ClassSchedule::whereKey($classSchedule->id)->lockForUpdate()->firstOrFail();
            $teacherId = (int) $classSchedule->teacher_id;
            $slot = $this->attendanceSlot(
                (int) $classSchedule->subject_id,
                $classSchedule->day_of_week,
                Carbon::parse($classSchedule->start_time)->format('H:i'),
                Carbon::parse($classSchedule->end_time)->format('H:i'),
            );
            $scheduleId = $classSchedule->id;
            $classSchedule->delete();
            $this->removeAttendanceScheduleIfUnused($slot);

            activity('academic')
                ->causedBy(Auth::user())
                ->withProperties(['class_schedule_id' => $scheduleId, 'subject_id' => $slot['subject_id']])
                ->log("Deleted class schedule #{$scheduleId} ({$slot['day']} {$slot['start_time']}-{$slot['end_time']})");

            return $teacherId;
        }, 3);

        $this->flushScheduleCaches([$teacherId]);

        return redirect()->route('admin.class-schedules.index')->with('success', 'Class schedule deleted successfully.');
    }

    /** @return array{subject_id: int, day: string, start_time: string, end_time: string} */
    private function attendanceSlot(int $subjectId, string $day, string $startTime, string $endTime): array
    {
        return [
            'subject_id' => $subjectId,
            'day' => $day,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ];
    }

    private function assignUnownedSubject(Subject $subject, int $teacherId): void
    {
        if ($subject->instructor_id === null) {
            $teacher = User::findOrFail($teacherId);
            $subject->update(['instructor_id' => $teacherId, 'instructor' => $teacher->name]);
        }
    }

    /**
     * @param array{subject_id: int, day: string, start_time: string, end_time: string}|null $oldSlot
     * @param array{subject_id: int, day: string, start_time: string, end_time: string} $newSlot
     */
    private function syncAttendanceSchedule(?array $oldSlot, array $newSlot, string $room): void
    {
        if ($oldSlot !== null && $oldSlot !== $newSlot) {
            $this->removeAttendanceScheduleIfUnused($oldSlot);
        }

        Schedule::updateOrCreate($newSlot, ['room' => $room]);
    }

    /** @param array{subject_id: int, day: string, start_time: string, end_time: string} $slot */
    private function removeAttendanceScheduleIfUnused(array $slot): void
    {
        $remaining = ClassSchedule::query()
            ->where('subject_id', $slot['subject_id'])
            ->where('day_of_week', $slot['day'])
            ->whereIn('start_time', [$slot['start_time'], $slot['start_time'] . ':00'])
            ->whereIn('end_time', [$slot['end_time'], $slot['end_time'] . ':00'])
            ->first();

        if (!$remaining) {
            Schedule::where('subject_id', $slot['subject_id'])
                ->where('day', $slot['day'])
                ->whereIn('start_time', [$slot['start_time'], $slot['start_time'] . ':00'])
                ->whereIn('end_time', [$slot['end_time'], $slot['end_time'] . ':00'])
                ->delete();
        } else {
            Schedule::where('subject_id', $slot['subject_id'])
                ->where('day', $slot['day'])
                ->whereIn('start_time', [$slot['start_time'], $slot['start_time'] . ':00'])
                ->whereIn('end_time', [$slot['end_time'], $slot['end_time'] . ':00'])
                ->update(['room' => $remaining->room]);
        }
    }

    /** @param int[] $teacherIds */
    private function flushScheduleCaches(array $teacherIds): void
    {
        AnalyticsService::forgetAdminDashboardCache();
        foreach ($teacherIds as $tid) {
            if ($tid > 0) {
                SidebarComposer::forgetTeacherCache($tid);
                AnalyticsService::forgetTeacherDashboardCache($tid);
            }
        }
    }
}
