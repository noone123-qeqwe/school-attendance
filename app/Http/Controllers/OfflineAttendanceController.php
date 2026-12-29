<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class OfflineAttendanceController extends Controller
{
    /**
     * Sync a batch of offline attendance records from a teacher's device.
     *
     * Accepts an array of records, validates teacher ownership of each subject,
     * de-duplicates against existing records, and creates/updates attendance rows.
     *
     * POST /teacher/offline-attendance/sync
     */
    public function sync(Request $request)
    {
        $teacher = Auth::user();

        if (!$teacher || !$teacher->isTeacher()) {
            return response()->json([
                'success' => false,
                'message' => 'Only teachers can sync offline attendance records.',
            ], 403);
        }

        $request->validate([
            'records' => 'required|array|min:1|max:200',
        ]);

        $records = $request->input('records');

        // Pre-fetch subjects owned by this teacher for validation
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get()
            ->keyBy(fn (Subject $subject) => strtoupper(trim($subject->code)));
        $teacherSubjectCodes = $teacherSubjects->keys()->all();
        $rosterIdsBySubject = [];

        $synced = [];
        $failed = [];
        $skipped = [];
        $affectedStudentIds = [];
        $affectedDates = [];
        $academicYearId = \App\Models\AcademicYear::currentId();

        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                $failed[] = [
                    'index' => $index,
                    'local_id' => null,
                    'reason' => 'Invalid attendance record payload.',
                    'retryable' => false,
                ];
                continue;
            }

            $validator = Validator::make($record, [
                'subject_code' => 'required|string|max:50',
                'user_id'      => 'required|integer|exists:users,id',
                'status'       => 'required|string|in:Present,Absent,Late,Excused,present,absent,late,excused',
                'date'         => 'required|date|before_or_equal:' . now('Asia/Manila')->toDateString(),
                'time'         => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            ]);

            if ($validator->fails()) {
                $failed[] = [
                    'index'    => $index,
                    'local_id' => $record['local_id'] ?? null,
                    'reason'   => $validator->errors()->first(),
                    'retryable' => false,
                ];
                continue;
            }

            $subjectCode = strtoupper(trim($record['subject_code']));

            // Verify teacher owns this subject
            if (!in_array($subjectCode, $teacherSubjectCodes, true)) {
                $failed[] = [
                    'index'    => $index,
                    'local_id' => $record['local_id'] ?? null,
                    'reason'   => "You are not the instructor for subject '{$subjectCode}'.",
                    'retryable' => false,
                ];
                continue;
            }

            $subjectModel = $teacherSubjects[$subjectCode];
            $date = \Carbon\Carbon::parse($record['date'])->format('Y-m-d');
            $userId = (int) $record['user_id'];
            $statusNormalized = ucfirst(strtolower(trim($record['status'])));

            if (!isset($rosterIdsBySubject[$subjectCode])) {
                $rosterIdsBySubject[$subjectCode] = $subjectModel
                    ->getAllStudents()
                    ->where('role', 'student')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
            if (!in_array($userId, $rosterIdsBySubject[$subjectCode], true)) {
                $failed[] = [
                    'index' => $index,
                    'local_id' => $record['local_id'] ?? null,
                    'reason' => 'Student is not enrolled in this subject.',
                    'retryable' => false,
                ];
                continue;
            }

            // The date was already checked not to be in the future; today also needs a class that has begun.
            $recordable[$subjectCode . $date] ??= app(\App\Services\AttendanceWindow::class)->canRecordFor($subjectModel, $date);
            if (!$recordable[$subjectCode . $date]) {
                $failed[] = [
                    'index' => $index,
                    'local_id' => $record['local_id'] ?? null,
                    'reason' => app(\App\Services\AttendanceWindow::class)->forSubject($subjectModel)->fullMessage(),
                    'retryable' => false,
                ];
                continue;
            }

            // Never overwrite verified check-ins (QR, code, peer, manual, null/legacy), Escaped,
            // Excused, or soft-deleted records. Perform read + write atomically under a row lock.
            $overwritableMethods = ['offline_sync', Attendance::METHOD_AUTOMATIC_ABSENCE];

            try {
                $isExcused = $statusNormalized === 'Excused';
                $updateData = [
                    'subject_id'                => $subjectModel->id,
                    'subject_code'              => $subjectModel->code,
                    'subject_name'              => $subjectModel->name,
                    'class'                     => $subjectModel->section ?? 'Regular',
                    'academic_year_id'          => $academicYearId,
                    'status'                    => $statusNormalized,
                    'method'                    => 'offline_sync',
                    'excused'                   => $isExcused,
                    'excuse_note'               => $isExcused ? 'Marked excused via offline sync' : null,
                    'monitoring_status'         => in_array($statusNormalized, ['Absent', 'Excused'], true) ? 'inactive' : 'manual_verified',
                    'escaped_at'                => null,
                    'outside_since'             => null,
                    'consecutive_outside_count' => 0,
                ];

                if (in_array($statusNormalized, ['Absent', 'Excused'], true)) {
                    $updateData['time_in'] = null;
                } elseif (!empty($record['time'])) {
                    $updateData['time_in'] = strlen($record['time']) === 5 ? $record['time'] . ':00' : $record['time'];
                }

                $outcome = DB::transaction(function () use ($userId, $subjectModel, $date, $overwritableMethods, $updateData) {
                    $isProtected = static fn (Attendance $row): bool => (bool) $row->excused
                        || $row->status === 'Escaped'
                        || $row->status === 'Excused'
                        // An automatic absence that was corrected to Present or Late has been reviewed by a person.
                        || ($row->method === Attendance::METHOD_AUTOMATIC_ABSENCE && $row->status !== 'Absent')
                        || !in_array((string) $row->method, $overwritableMethods, true);

                    $findLocked = static fn (): ?Attendance => Attendance::withTrashed()
                        ->where('user_id', $userId)
                        ->where(function ($q) use ($subjectModel) {
                            $q->where('subject_id', $subjectModel->id)
                                ->orWhere('subject_code', $subjectModel->code);
                        })
                        ->where('date', $date)
                        ->lockForUpdate()
                        ->first();

                    $existing = $findLocked();
                    if ($existing) {
                        if ($isProtected($existing)) {
                            return [
                                'skipped' => true,
                                'reason' => 'Record already exists (created via ' . ($existing->method ?: $existing->status) . ').',
                                'existing_status' => $existing->status,
                            ];
                        }
                        if ($existing->trashed()) {
                            $existing->restore();
                        }
                        $existing->fill(array_merge([
                            'subject_id' => $subjectModel->id,
                            'subject_code' => $subjectModel->code,
                        ], $updateData))->save();
                        return ['skipped' => false, 'attendance' => $existing];
                    }

                    // Insert inside a nested savepoint so a concurrent QR/biometric check-in hitting the unique key
                    // is never overwritten; instead we re-lock and re-apply the verified-method guard.
                    try {
                        $attendance = DB::transaction(static fn () => Attendance::create(array_merge([
                            'user_id'      => $userId,
                            'subject_id'   => $subjectModel->id,
                            'subject_code' => $subjectModel->code,
                            'date'         => $date,
                        ], $updateData)));
                        return ['skipped' => false, 'attendance' => $attendance];
                    } catch (\Illuminate\Database\QueryException $e) {
                        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                        if (!in_array($sqlState, ['23000', '23505'], true)) {
                            throw $e;
                        }
                        $raced = $findLocked();
                        if ($raced && $isProtected($raced)) {
                            return [
                                'skipped' => true,
                                'reason' => 'Record already exists (created via ' . ($raced->method ?: $raced->status) . ').',
                                'existing_status' => $raced->status,
                            ];
                        }
                        if ($raced) {
                            if ($raced->trashed()) {
                                $raced->restore();
                            }
                            $raced->fill($updateData)->save();
                            return ['skipped' => false, 'attendance' => $raced];
                        }
                        throw $e;
                    }
                }, 3);

                if (!empty($outcome['skipped'])) {
                    $skipped[] = [
                        'index'    => $index,
                        'local_id' => $record['local_id'] ?? null,
                        'reason'   => $outcome['reason'],
                        'existing_status' => $outcome['existing_status'],
                    ];
                    continue;
                }

                $attendance = $outcome['attendance'];
                $affectedStudentIds[$userId] = true;
                $affectedDates[$date] = true;
                $synced[] = [
                    'index'         => $index,
                    'local_id'      => $record['local_id'] ?? null,
                    'attendance_id' => $attendance->id,
                    'status'        => $attendance->status,
                ];
            } catch (\Throwable $e) {
                Log::error('Offline attendance sync failed for record', [
                    'teacher_id' => $teacher->id,
                    'local_id' => $record['local_id'] ?? null,
                    'error_type' => get_class($e),
                ]);

                $failed[] = [
                    'index'    => $index,
                    'local_id' => $record['local_id'] ?? null,
                    'reason'   => 'The record could not be synchronized. Please retry.',
                    'retryable' => true,
                ];
            }
        }

        if ($affectedStudentIds !== []) {
            foreach (array_keys($affectedStudentIds) as $sid) {
                \App\View\Composers\SidebarComposer::forgetStudentCache($sid);
            }
            if ($affectedDates !== []) {
                foreach (array_keys($affectedDates) as $syncedDate) {
                    \App\Services\AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $syncedDate);
                }
            } else {
                \App\Services\AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);
            }
        }

        return response()->json([
            'success'  => true,
            'synced'   => $synced,
            'skipped'  => $skipped,
            'failed'   => $failed,
            'summary'  => [
                'total'   => count($records),
                'synced'  => count($synced),
                'skipped' => count($skipped),
                'failed'  => count($failed),
            ],
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Return the teacher's assigned subjects with enrolled students.
     * Used by the offline module to pre-cache class rosters for offline use.
     *
     * GET /teacher/offline-attendance/roster
     */
    public function roster(Request $request)
    {
        $teacher = Auth::user();

        if (!$teacher || !$teacher->isTeacher()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        $subjects = Subject::where('instructor_id', $teacher->id)
            ->inCurrentTerm()
            ->get();
        $roster = \App\Services\SubjectRosterService::rosterSummary($subjects);
        $people = User::whereIn('id', $roster['unique_student_ids'])->orderBy('id')
            ->get(['id', 'name', 'student_number', 'section', 'year_level', 'course']);

        $subjects = $subjects->toBase()
            ->map(function ($subject) use ($roster, $people) {
                $students = $people->only($roster['student_ids_by_subject_id'][(int) $subject->id] ?? [])->toBase()->map(function ($s) {
                    return [
                        'id'             => $s->id,
                        'name'           => $s->name,
                        'student_number' => $s->student_number,
                        'section'        => $s->section,
                        'year_level'     => $s->year_level,
                        'course'         => $s->course,
                    ];
                })->values();

                return [
                    'code'       => $subject->code,
                    'name'       => $subject->name,
                    'section'    => $subject->section,
                    'year_level' => $subject->year_level,
                    'course'     => $subject->course,
                    'semester'   => $subject->semester,
                    'students'   => $students,
                ];
            });

        return response()->json([
            'success'    => true,
            'teacher_id' => $teacher->id,
            'subjects'   => $subjects,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
