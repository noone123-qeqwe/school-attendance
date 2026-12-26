<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\Course;
use App\Models\Department;
use App\Models\Schedule;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use App\View\Composers\SidebarComposer;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

class ScannerTestSeeder extends Seeder
{
    public const TEACHER_EMPLOYEE_ID = 'jovelyn';
    public const TEACHER_EMAIL = 'jovelyn@example.com';
    public const TEACHER_PASSWORD = 'teacher123';

    public const STUDENT_NUMBER = '0703250';
    public const STUDENT_EMAIL = 'student0703250@example.com';
    public const STUDENT_PASSWORD = 'student123';

    public function run(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new \LogicException('ScannerTestSeeder can only be run in local or testing environments.');
        }

        $nowManila = now('Asia/Manila');
        $todayStr = $nowManila->toDateString();

        // 1. Ensure an active Academic Year covers today
        $academicYear = AcademicYear::where('is_current', true)->first();
        if (!$academicYear) {
            $academicYear = AcademicYear::updateOrCreate(
                ['name' => '2026-2027', 'semester' => 1],
                [
                    'start_date' => $nowManila->copy()->subMonths(3)->toDateString(),
                    'end_date'   => $nowManila->copy()->addMonths(3)->toDateString(),
                    'is_current' => true,
                ]
            );
        }

        // 2. Ensure core Department, Course, and Section exist
        $department = Department::withTrashed()->updateOrCreate(
            ['code' => 'CCS'],
            [
                'name'        => 'College of Computer Studies',
                'description' => 'Department of Computing, Information Technology, and Computer Science.',
                'deleted_at'  => null,
            ]
        );

        $course = Course::withTrashed()->updateOrCreate(
            ['code' => 'BSCS'],
            [
                'department_id' => $department->id,
                'name'          => 'Bachelor of Science in Computer Science',
                'description'   => 'Study of computing concepts, algorithms, data structures, and software development.',
                'deleted_at'    => null,
            ]
        );

        $section = Section::withTrashed()->updateOrCreate(
            ['course_id' => $course->id, 'name' => 'BSCS-4A'],
            [
                'year_level' => 4,
                'deleted_at' => null,
            ]
        );

        // 3. Create or update Teacher: Jovelyn
        $teacher = User::withTrashed()
            ->where('employee_id', self::TEACHER_EMPLOYEE_ID)
            ->orWhere('email', self::TEACHER_EMAIL)
            ->first();

        $teacherAttributes = [
            'name'                         => 'Jovelyn Patalinghug',
            'email'                        => self::TEACHER_EMAIL,
            'employee_id'                  => self::TEACHER_EMPLOYEE_ID,
            'role'                         => 'teacher',
            'department'                   => 'Computer Science',
            'position'                     => 'Instructor',
            'specialization'               => 'Software Development',
            'password'                     => Hash::make(self::TEACHER_PASSWORD),
            'is_active'                    => true,
            'must_change_password'         => false,
            'teacher_registration_pending' => false,
            'email_verified_at'            => $nowManila,
        ];

        if ($teacher) {
            if ($teacher->trashed()) {
                $teacher->restore();
            }
            $teacher->forceFill($teacherAttributes)->save();
        } else {
            $teacher = User::forceCreate($teacherAttributes);
        }

        // 4. Create or update primary test Student: 0703250 + 2 dummy classmates for live roster display
        $studentsSpec = [
            [
                'name'           => 'Ibn Kervi J. Amatos',
                'student_number' => self::STUDENT_NUMBER,
                'email'          => self::STUDENT_EMAIL,
            ],
            [
                'name'           => 'Alex R. Morales',
                'student_number' => '0703251',
                'email'          => 'student0703251@example.com',
            ],
            [
                'name'           => 'Bea C. Villanueva',
                'student_number' => '0703252',
                'email'          => 'student0703252@example.com',
            ],
        ];

        $students = [];
        foreach ($studentsSpec as $spec) {
            $student = User::withTrashed()
                ->where('student_number', $spec['student_number'])
                ->orWhere('email', $spec['email'])
                ->first();

            $studentAttributes = [
                'name'                         => $spec['name'],
                'student_number'               => $spec['student_number'],
                'email'                        => $spec['email'],
                'role'                         => 'student',
                'course'                       => 'BSCS',
                'year_level'                   => '4',
                'semester'                     => (string) $academicYear->semester,
                'section'                      => 'A',
                'password'                     => Hash::make(self::STUDENT_PASSWORD),
                'is_active'                    => true,
                'must_change_password'         => false,
                'student_registration_pending' => false,
                'email_verified_at'            => $nowManila,
            ];

            if ($student) {
                if ($student->trashed()) {
                    $student->restore();
                }
                $student->forceFill($studentAttributes)->save();
            } else {
                $student = User::forceCreate($studentAttributes);
            }

            $students[] = $student;
        }

        $primaryStudent = $students[0];
        $studentIds = array_map(static fn (User $u): int => (int) $u->id, $students);

        // 5. Create or update dummy subjects with schedules covering every day (SCAN101) + realistic weekend/weekday classes
        $allDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $subjectsSpec = [
            [
                'code'      => 'SCAN101',
                'name'      => 'Attendance Scanner Test Lab',
                'room'      => 'CCS-Lab-101',
                'schedules' => array_map(
                    static fn (string $day): array => ['day' => $day, 'start' => '09:30', 'end' => '17:00'],
                    $allDays
                ),
            ],
            [
                'code'      => 'THS103',
                'name'      => 'Capstone Project & Thesis 2',
                'room'      => 'CCS-Lab-201',
                'schedules' => [
                    ['day' => 'Monday',    'start' => '10:00', 'end' => '12:00'],
                    ['day' => 'Wednesday', 'start' => '10:00', 'end' => '12:00'],
                    ['day' => 'Saturday',  'start' => '10:00', 'end' => '14:00'],
                ],
            ],
            [
                'code'      => 'SDM401',
                'name'      => 'Software Deployment & Testing',
                'room'      => 'CCS-Lab-202',
                'schedules' => [
                    ['day' => 'Tuesday',  'start' => '13:00', 'end' => '16:00'],
                    ['day' => 'Thursday', 'start' => '13:00', 'end' => '16:00'],
                    ['day' => 'Saturday', 'start' => '13:00', 'end' => '16:00'],
                ],
            ],
        ];

        $seededSubjects = [];
        foreach ($subjectsSpec as $spec) {
            $subject = Subject::withTrashed()->where('code', $spec['code'])->first();
            $subjectAttributes = [
                'code'             => $spec['code'],
                'name'             => $spec['name'],
                'course'           => 'BSCS',
                'year_level'       => 4,
                'semester'         => (int) $academicYear->semester,
                'section'          => 'A',
                'units'            => 3,
                'instructor'       => $teacher->name,
                'instructor_id'    => $teacher->id,
                'academic_year_id' => $academicYear->id,
                'mis_section_no'   => null,
                'mis_subject_code' => null,
            ];

            if ($subject) {
                if ($subject->trashed()) {
                    $subject->restore();
                }
                $subject->forceFill($subjectAttributes)->save();
            } else {
                $subject = Subject::create($subjectAttributes);
            }

            // Replace schedules idempotently for this subject
            Schedule::where('subject_id', $subject->id)->delete();
            ClassSchedule::withTrashed()->where('subject_id', $subject->id)->forceDelete();

            foreach ($spec['schedules'] as $slot) {
                Schedule::create([
                    'subject_id' => $subject->id,
                    'day'        => $slot['day'],
                    'start_time' => $slot['start'],
                    'end_time'   => $slot['end'],
                    'room'       => $spec['room'],
                ]);

                ClassSchedule::create([
                    'subject_id'  => $subject->id,
                    'teacher_id'  => $teacher->id,
                    'section_id'  => $section->id,
                    'room'        => $spec['room'],
                    'day_of_week' => $slot['day'],
                    'start_time'  => $slot['start'] . ':00',
                    'end_time'    => $slot['end'] . ':00',
                ]);
            }

            // Explicit enrollment in enrollments pivot table
            $subject->enrolledStudents()->syncWithoutDetaching($studentIds);

            // Reset any prior attendance today so live scanner testing starts clean
            Attendance::withTrashed()
                ->whereIn('user_id', $studentIds)
                ->whereDate('date', $todayStr)
                ->where(function ($q) use ($subject): void {
                    $q->where('subject_id', $subject->id)
                        ->orWhere('subject_code', $subject->code);
                })
                ->forceDelete();

            // Close any leftover active QR sessions for this test subject
            AttendanceSession::where('subject_code', $subject->code)
                ->where('active', true)
                ->update([
                    'active'             => false,
                    'expires_at'         => now(),
                    'webauthn_challenge' => null,
                ]);

            $seededSubjects[] = $subject;
        }

        // 6. Seed 3 past days of dummy historical attendance (never today, so today is open to scan)
        $pastDays = [];
        $cursor = $nowManila->copy()->startOfDay();
        while (count($pastDays) < 3) {
            $cursor->subDay();
            if (!$cursor->isSunday()) {
                $pastDays[] = $cursor->copy();
            }
        }

        foreach ($pastDays as $dayIndex => $pastDay) {
            $dateStr = $pastDay->toDateString();
            foreach ($seededSubjects as $subjIndex => $subject) {
                foreach ($students as $studentIdx => $student) {
                    $isLate = ($dayIndex === 1 && $studentIdx === 1) || ($dayIndex === 2 && $subjIndex === 2 && $studentIdx === 0);
                    $status = $isLate ? 'Late' : 'Present';
                    $timeIn = $isLate ? '09:52:00' : '09:34:00';

                    Attendance::updateOrCreate(
                        [
                            'user_id'      => $student->id,
                            'subject_code' => $subject->code,
                            'date'         => $dateStr,
                        ],
                        [
                            'subject_id'        => $subject->id,
                            'subject_name'      => $subject->name,
                            'class'             => $subject->section,
                            'status'            => $status,
                            'excused'           => false,
                            'time_in'           => $timeIn,
                            'checked_in_at'     => Carbon::parse($dateStr . ' ' . $timeIn, 'Asia/Manila'),
                            'method'            => 'qr',
                            'monitoring_status' => 'disabled',
                            'academic_year_id'  => $academicYear->id,
                        ]
                    );
                }
            }
        }

        // 7. Configure local-friendly scanner settings (can be re-enabled anytime in /admin/settings)
        Setting::set('late_threshold', (string) Setting::get('late_threshold', '15'), false);
        Setting::set('academic_year', $academicYear->name, false);
        Setting::set('current_semester', (string) $academicYear->semester, false);
        Setting::set('presence_grace_minutes', (string) Setting::get('presence_grace_minutes', '5'), false);
        if (Setting::get('gps_lat') === null || Setting::get('gps_lng') === null) {
            Setting::set('gps_lat', '12.371487', false);
            Setting::set('gps_lng', '123.619190', false);
            Setting::set('gps_radius', '50', false);
        }
        // Allow direct QR & 6-digit PIN scanner testing on localhost without blocking on
        // desktop GPS accuracy, personal device binding, or pre-enrolled passkey/face setup.
        Setting::set('feature.gps_verification', '0', false);
        Setting::set('enforce_device_binding', '0', false);
        Setting::set('require_biometric', '0', false);
        Setting::flushCache();

        Cache::forget('application_feature_flags');
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);
        foreach ($students as $student) {
            SidebarComposer::forgetStudentCache((int) $student->id);
        }

        if ($this->command) {
            $this->command->info('ScannerTestSeeder finished!');
            $this->command->info('Teacher: ' . self::TEACHER_EMPLOYEE_ID . ' (or ' . self::TEACHER_EMAIL . ') / ' . self::TEACHER_PASSWORD);
            $this->command->info('Student: ' . self::STUDENT_NUMBER . ' (or ' . self::STUDENT_EMAIL . ') / ' . self::STUDENT_PASSWORD);
            $this->command->info('Classes: SCAN101 (daily 09:30-17:00), THS103 (Sat 10:00-14:00), SDM401 (Sat 13:00-16:00)');
        }
    }
}
