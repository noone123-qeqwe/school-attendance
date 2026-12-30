<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\ClassSchedule;
use App\Models\Course;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\View\Composers\SidebarComposer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Classes, teachers and students for testing, which can be made, removed and made again.
 *
 * Every record comes from the fixed lists below, and only records on those lists are ever changed or
 * removed. The students have no semester and the sections have names no real student has, so the rule that
 * fills classes from matching profiles never mixes them with real people. They join by enrollment only.
 */
class TestDataService
{
    public const LABEL = '(Test)';
    public const LOCAL_PASSWORD = 'TestAccount#2026';
    private const OPEN_SETTING = 'test_class_opening';
    private const COURSE = 'BSIT';
    private const MADE_BY = 'Created by php artisan test-data.';
    private const STUDENTS_PER_SECTION = 5;

    /** Section => year level and its classes (code without the section => name). */
    private const SECTIONS = [
        '1-A' => [1, ['IT111' => 'Introduction to Computing', 'IT112' => 'Computer Programming 1']],
        '1-B' => [1, ['IT111' => 'Introduction to Computing', 'IT112' => 'Computer Programming 1']],
        '2-A' => [2, ['IT211' => 'Data Structures and Algorithms', 'IT212' => 'Networking 1']],
        '2-B' => [2, ['IT211' => 'Data Structures and Algorithms', 'IT212' => 'Networking 1']],
    ];

    /** Sign-in ID => name. The first teaches first year, the second teaches second year. */
    private const TEACHERS = ['TEST-T1' => 'Teresa Aquino', 'TEST-T2' => 'Ramon Bautista'];

    private const STUDENTS = [
        'Andrea Lim', 'Bryan Castillo', 'Camille Ramos', 'Daniel Flores', 'Erika Mendoza',
        'Francis Navarro', 'Grace Salazar', 'Harold Aguilar', 'Isabel Domingo', 'Jerome Pascual',
        'Katrina Valdez', 'Lorenzo Rivera', 'Monica Soriano', 'Nathan Mercado', 'Olivia Ferrer',
        'Paolo Santiago', 'Queenie Abad', 'Rafael Corpuz', 'Sophia Manalo', 'Tristan Velasco',
    ];

    private const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    /** In order of choice. The earliest hour comes last, for teachers with a full day. */
    private const TIMES = ['07:30' => '09:00', '09:00' => '10:30', '10:30' => '12:00', '13:00' => '14:30',
        '14:30' => '16:00', '16:00' => '17:30', '17:30' => '19:00', '19:00' => '20:30', '06:00' => '07:30'];

    /**
     * Makes what is missing and repairs the rest. Running it again adds nothing twice.
     *
     * @param User|null $teacher An existing teacher who gets every class, instead of the two test teachers.
     * @param string|null $password Null keeps the passwords of accounts that already exist.
     * @return array<string, int>
     */
    public function create(?User $teacher = null, ?string $password = null, int $historyWeeks = 0): array
    {
        $term = AcademicYear::current() ?? throw new RuntimeException('Set the current academic term first.');
        if ($teacher && (!$teacher->isTeacher() || !$teacher->isActive())) {
            throw new RuntimeException('The classes can only go to an active teacher account.');
        }
        $this->refuseTakenRecords();
        if ($password === null && $this->students()->count() < count(self::STUDENTS)) {
            throw new RuntimeException('New test accounts need a password.');
        }

        $result = DB::transaction(function () use ($term, $teacher, $password, $historyWeeks): array {
            ClassScheduleLock::acquire();
            $hash = $password === null ? null : Hash::make($password);
            $teachers = $teacher
                ? [1 => $teacher, 2 => $teacher]
                : array_combine([1, 2], array_map(fn (string $id) => $this->teacher($id, $hash), array_keys(self::TEACHERS)));
            $sections = $this->sections();
            $students = $this->makeStudents($hash);

            foreach (self::SECTIONS as $name => [$year, $classes]) {
                foreach ($classes as $code => $title) {
                    $subject = $this->subject($name, $code, $title, $year, $term, $teachers[$year]);
                    $this->schedule($subject, $sections[$name], $teachers[$year]);
                    foreach ($students[$name] as $student) {
                        Enrollment::firstOrCreate(['user_id' => $student->id, 'subject_id' => $subject->id]);
                    }
                }
            }
            if ($historyWeeks > 0) {
                $this->history($term, $historyWeeks);
            }
            if ($mixed = $this->mixedWithRealRecords()) {
                throw new RuntimeException('Nothing was saved, because test records would mix with real ones: '.implode(' ', $mixed));
            }

            return $this->counts();
        }, 3);

        $this->forgetCaches();

        return $result;
    }

    /**
     * Removes the test records and everything saved with them. Nothing else.
     *
     * @return array<string, int> What was removed.
     */
    public function reset(): array
    {
        $before = $this->counts();
        $this->close();

        $files = DB::transaction(function (): Collection {
            ClassScheduleLock::acquire();
            $subjects = $this->subjects()->pluck('code', 'id');
            $people = $this->people()->pluck('id');
            $sessions = DB::table('attendance_sessions')->whereIn('subject_code', $subjects)->pluck('id');
            $attendances = DB::table('attendances')
                ->where(fn ($query) => $query->whereIn('subject_id', $subjects->keys())->orWhereIn('subject_code', $subjects)->orWhereIn('user_id', $people))
                ->pluck('id');
            $files = ExcuseSubmission::whereIn('attendance_id', $attendances)->pluck('attachments')->flatten()->filter()->values();

            // These hold a class code or a person without being tied to them, or stop the deletes below.
            DB::table('attendance_qr_tokens')->where(fn ($query) => $query->whereIn('attendance_session_id', $sessions)->orWhereIn('generated_by', $people))->delete();
            DB::table('attendance_sessions')->whereIn('id', $sessions)->delete();
            DB::table('attendances')->whereIn('id', $attendances)->delete();
            DB::table('warnings')->where(fn ($query) => $query->whereIn('subject_code', $subjects)->orWhereIn('user_id', $people))->delete();
            DB::table('notifications')->where(fn ($query) => $query->whereIn('subject_code', $subjects)->orWhereIn('related_user_id', $people))->delete();
            DB::table('class_student_assistants')->where(fn ($query) => $query->whereIn('subject_id', $subjects->keys())->orWhereIn('assigned_by_teacher_id', $people))->delete();
            DB::table('sessions')->whereIn('user_id', $people)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $people)->delete();

            // The rest goes with these: enrollments, schedules, excuses, devices.
            DB::table('subjects')->whereIn('id', $subjects->keys())->delete();
            DB::table('users')->whereIn('id', $people)->delete();
            Section::withTrashed()->whereIn('name', $this->sectionNames())->forceDelete();
            $this->removeOwnCourse();

            return $files;
        }, 3);

        if ($files->isNotEmpty()) {
            Storage::disk(app(ExcuseAttachmentStorage::class)->diskName())->delete($files->filter(fn ($path) => is_string($path))->all());
        }

        return $before;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $subjects = $this->subjects()->pluck('id');

        return [
            'sections' => Section::whereIn('name', $this->sectionNames())->count(),
            'classes' => $subjects->count(),
            'test teachers' => $this->people()->where('role', 'teacher')->count(),
            'students' => $this->students()->count(),
            'enrollments' => Enrollment::whereIn('subject_id', $subjects)->count(),
            'class times' => ClassSchedule::whereIn('subject_id', $subjects)->count(),
            'attendance records' => Attendance::whereIn('subject_id', $subjects)->count(),
            'excuse requests' => ExcuseSubmission::whereIn('user_id', $this->people()->pluck('id'))->count(),
        ];
    }

    /**
     * Problems with the saved records, in plain words. Empty when all is well.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $counts = $this->counts();
        foreach (['sections' => 4, 'classes' => 8, 'students' => 20, 'class times' => 16] as $name => $expected) {
            if ($counts[$name] !== $expected) {
                $problems[] = "Expected {$expected} {$name}, found {$counts[$name]}.";
            }
        }
        foreach ($this->subjects()->with(['schedules', 'instructorUser', 'enrolledStudents'])->get() as $subject) {
            if (!$subject->instructorUser?->isTeacher()) {
                $problems[] = "{$subject->code} has no teacher.";
            }
            if (!$subject->isInCurrentTerm()) {
                $problems[] = "{$subject->code} is not in the current term. Run create again.";
            }
            if ($subject->enrolledStudents->count() < self::STUDENTS_PER_SECTION) {
                $problems[] = "{$subject->code} is missing students.";
            }
            $own = $subject->schedules->map(fn (Schedule $slot) => $slot->day.substr((string) $slot->start_time, 0, 5))->sort()->values()->all();
            $timetable = ClassSchedule::where('subject_id', $subject->id)->get()
                ->map(fn (ClassSchedule $slot) => $slot->day_of_week.substr((string) $slot->start_time, 0, 5))->sort()->values()->all();
            if ($own !== $timetable) {
                $problems[] = "{$subject->code} has different times in the timetable and in attendance.";
            }
        }

        return [...$problems, ...$this->mixedWithRealRecords()];
    }

    /** @return Collection<int, Subject> */
    public function classes(): Collection
    {
        return $this->subjects()->with(['schedules', 'instructorUser'])->orderBy('code')->get();
    }

    /** The existing teacher who has the classes now, if they are not with the test teachers. */
    public function realTeacher(): ?User
    {
        return User::where('role', 'teacher')->whereNotIn('email', $this->emails())
            ->whereIn('id', $this->subjects()->select('instructor_id'))->first();
    }

    /** @return Collection<int, User> */
    public function accounts(): Collection
    {
        return $this->people()->orderByDesc('role')->orderBy('id')->get();
    }

    /** @return list<string> */
    private function mixedWithRealRecords(): array
    {
        $mixed = [];
        $people = $this->people()->pluck('id');
        foreach ($this->subjects()->get() as $subject) {
            $real = $subject->getAllStudents()->whereNotIn('id', $people)->count();
            $enrolled = $subject->enrolledStudents()->whereNotIn('users.id', $people)->count();
            if ($real > $enrolled) {
                $mixed[] = ($real - $enrolled)." real student(s) would fall into {$subject->code}.";
            }
        }
        $codes = $this->codes();
        foreach ($this->students()->get() as $student) {
            $other = $student->getAllSubjects()->whereNotIn('code', $codes)->pluck('code');
            if ($other->isNotEmpty()) {
                $mixed[] = "{$student->name} would fall into {$other->implode(', ')}.";
            }
        }

        return $mixed;
    }

    /** Someone else's record may already use one of the fixed codes. It is left alone. */
    private function refuseTakenRecords(): void
    {
        $taken = Subject::withTrashed()->whereIn('code', $this->codes())->where('name', 'not like', '%'.self::LABEL)->pluck('code')
            ->merge(User::withTrashed()->whereIn('student_number', $this->studentNumbers())->whereNotIn('email', $this->emails())->pluck('student_number'))
            ->merge(User::withTrashed()->whereIn('employee_id', array_keys(self::TEACHERS))->whereNotIn('email', $this->emails())->pluck('employee_id'));
        if ($taken->isNotEmpty()) {
            throw new RuntimeException('Already used by other records: '.$taken->implode(', ').'. Nothing was changed.');
        }
    }

    private function teacher(string $id, ?string $hash): User
    {
        return $this->account($this->email($id), $hash, [
            'name' => self::TEACHERS[$id].' Test',
            'role' => 'teacher',
            'employee_id' => $id,
            'department' => 'Information Technology',
            'position' => 'Instructor',
        ]);
    }

    /** @return array<string, list<User>> Section => students. */
    private function makeStudents(?string $hash): array
    {
        $students = [];
        foreach ($this->studentNumbers() as $i => $number) {
            $section = array_keys(self::SECTIONS)[intdiv($i, self::STUDENTS_PER_SECTION)];
            $students[$section][] = $this->account($this->email($number), $hash, [
                'name' => self::STUDENTS[$i].' Test',
                'role' => 'student',
                'student_number' => $number,
                'course' => self::COURSE,
                'year_level' => (string) self::SECTIONS[$section][0],
                'section' => $this->sectionName($section),
                // Empty on purpose: see the note at the top.
                'semester' => null,
            ]);
        }

        return $students;
    }

    /** @param array<string, mixed> $values */
    private function account(string $email, ?string $hash, array $values): User
    {
        $user = User::withTrashed()->firstWhere('email', $email) ?? new User();
        if (!$user->exists && $hash === null) {
            throw new RuntimeException('New test accounts need a password.');
        }
        $user->forceFill($values + [
            'email' => $email,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'is_active' => true,
            'must_change_password' => false,
            'student_registration_pending' => false,
            'teacher_registration_pending' => false,
            'notification_preferences' => ['in_app' => true, 'email' => false, 'email_notifications' => false, 'sms' => false],
            'deleted_at' => null,
        ] + ($hash === null ? [] : ['password' => $hash]));
        // Quiet, so making twenty accounts does not start MIS matching or fill the activity log.
        $user->saveQuietly();

        return $user;
    }

    /** @return array<string, Section> */
    private function sections(): array
    {
        $course = Course::firstWhere('code', self::COURSE) ?? Course::create([
            'code' => self::COURSE,
            'name' => 'Bachelor of Science in Information Technology',
            'description' => self::MADE_BY,
            'department_id' => (Department::query()->orderBy('id')->first() ?? Department::create([
                'code' => 'TEST', 'name' => 'Test Department', 'description' => self::MADE_BY,
            ]))->id,
        ]);

        $sections = [];
        foreach (self::SECTIONS as $name => [$year]) {
            $section = Section::withTrashed()->firstOrNew(['name' => $this->sectionName($name)]);
            $section->forceFill(['course_id' => $course->id, 'year_level' => $year, 'deleted_at' => null])->save();
            $sections[$name] = $section;
        }

        return $sections;
    }

    private function subject(string $section, string $code, string $title, int $year, AcademicYear $term, User $teacher): Subject
    {
        $subject = Subject::withTrashed()->firstOrNew(['code' => $this->code($code, $section)]);
        $subject->forceFill([
            'name' => $title.' '.self::LABEL,
            'course' => self::COURSE,
            'year_level' => $year,
            'semester' => $term->semester,
            'academic_year_id' => $term->id,
            'section' => $this->sectionName($section),
            'units' => 3,
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
            'deleted_at' => null,
        ])->save();

        return $subject;
    }

    /** Two meetings a week, at times when neither the teacher nor the section has another class. */
    private function schedule(Subject $subject, Section $section, User $teacher): void
    {
        $existing = ClassSchedule::where('subject_id', $subject->id)->get();
        if ($existing->count() === 2 && $existing->every(fn (ClassSchedule $slot) => (int) $slot->teacher_id === (int) $teacher->id)
            && Schedule::where('subject_id', $subject->id)->count() === 2) {
            return;
        }
        ClassSchedule::withTrashed()->where('subject_id', $subject->id)->forceDelete();
        Schedule::where('subject_id', $subject->id)->delete();

        $busy = ClassSchedule::query()->whereHas('subject')
            ->where(fn ($query) => $query->where('teacher_id', $teacher->id)->orWhere('section_id', $section->id))
            ->get()->map(fn (ClassSchedule $slot) => [$slot->day_of_week, $slot->start_time, $slot->end_time])
            ->concat(Schedule::whereHas('subject', fn ($query) => $query->where('instructor_id', $teacher->id))
                ->get()->map(fn (Schedule $slot) => [$slot->day, $slot->start_time, $slot->end_time]));

        $placed = [];
        foreach (self::TIMES as $start => $end) {
            foreach (self::DAYS as $day) {
                $free = !in_array($day, $placed, true) && $busy->doesntContain(fn (array $slot) => strcasecmp($slot[0], $day) === 0
                    && substr((string) $slot[1], 0, 5) < $end && substr((string) $slot[2], 0, 5) > $start);
                if ($free && count($placed) < 2) {
                    $room = 'Test Room '.$section->year_level;
                    ClassSchedule::create(['subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'section_id' => $section->id,
                        'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'room' => $room]);
                    $subject->schedules()->create(['day' => $day, 'start_time' => $start, 'end_time' => $end, 'room' => $room]);
                    $placed[] = $day;
                }
            }
        }
        if (count($placed) < 2) {
            throw new RuntimeException("{$teacher->name} has no free time left for {$subject->code}. Nothing was saved.");
        }
    }

    /** Past meetings with a fixed mix of marks, so reports always show the same numbers. No alerts are sent. */
    private function history(AcademicYear $term, int $weeks): void
    {
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        // After the term is over, use its last weeks: no class met since then.
        $termEnd = CarbonImmutable::parse($term->end_date->toDateString(), 'Asia/Manila');
        $until = $today->greaterThan($termEnd) ? $termEnd->addDay() : $today;
        $from = $until->subWeeks($weeks);
        $termStart = CarbonImmutable::parse($term->start_date->toDateString(), 'Asia/Manila');
        $from = $from->lessThan($termStart) ? $termStart : $from;
        $closed = [];

        foreach ($this->subjects()->with(['schedules', 'enrolledStudents' => fn ($query) => $query->whereIn('users.email', $this->emails())->orderBy('users.id')])->get() as $subject) {
            for ($day = $from, $meeting = 0; $day->lessThan($until); $day = $day->addDay()) {
                $slot = $subject->schedules->firstWhere('day', $day->format('l'));
                $date = $day->toDateString();
                if (!$slot || ($closed[$date] ??= Holiday::closedOn($date) !== null)) {
                    continue;
                }
                $meeting++;
                foreach ($subject->enrolledStudents->values() as $i => $student) {
                    $status = match (($i + $meeting) % 5) {
                        0 => 'Absent',
                        1 => 'Late',
                        default => 'Present',
                    };
                    $start = CarbonImmutable::parse($date.' '.$slot->start_time, 'Asia/Manila');
                    $attendance = Attendance::withTrashed()->where('user_id', $student->id)->where('subject_id', $subject->id)->whereDate('date', $date)->first()
                        ?? Attendance::withoutEvents(fn () => Attendance::forceCreate([
                            'user_id' => $student->id,
                            'subject_id' => $subject->id,
                            'subject_code' => $subject->code,
                            'subject_name' => $subject->name,
                            'class' => $subject->section,
                            'academic_year_id' => $term->id,
                            'date' => $date,
                            'status' => $status,
                            'time_in' => $status === 'Absent' ? null : $start->addMinutes($status === 'Late' ? 25 : 3 + $i)->format('H:i:s'),
                            'method' => 'manual',
                            'excused' => false,
                        ]));
                    // One request waits for an answer in every class.
                    if ($meeting === 1 && $attendance->status === 'Absent') {
                        ExcuseSubmission::withoutEvents(fn () => ExcuseSubmission::firstOrCreate(
                            ['attendance_id' => $attendance->id],
                            ['user_id' => $student->id, 'reason' => 'Medical appointment', 'description' => 'Sample request for testing.', 'status' => 'pending'],
                        ));
                    }
                }
            }
        }
    }

    private function removeOwnCourse(): void
    {
        $course = Course::where('code', self::COURSE)->where('description', self::MADE_BY)->first();
        if (!$course || Section::withTrashed()->where('course_id', $course->id)->exists()
            || User::where('course', self::COURSE)->exists() || Subject::where('course', self::COURSE)->exists()) {
            return;
        }
        $course->forceDelete();
        $department = Department::where('code', 'TEST')->where('description', self::MADE_BY)->first();
        if ($department && !Course::withTrashed()->where('department_id', $department->id)->exists()) {
            $department->forceDelete();
        }
    }

    private function forgetCaches(): void
    {
        foreach ($this->subjects()->pluck('instructor_id')->filter()->unique() as $id) {
            SidebarComposer::forgetTeacherCache((int) $id);
            AnalyticsService::forgetTeacherDashboardCache((int) $id);
        }
        foreach ($this->students()->get() as $student) {
            SidebarComposer::forgetStudentCache((int) $student->id);
            StudentScheduleService::forget($student);
        }
        AnalyticsService::forgetAdminDashboardCache();
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Subject> */
    private function subjects(): \Illuminate\Database\Eloquent\Builder
    {
        return Subject::withTrashed()->whereIn('code', $this->codes())->where('name', 'like', '%'.self::LABEL);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<User> */
    private function people(): \Illuminate\Database\Eloquent\Builder
    {
        return User::withTrashed()->whereIn('email', $this->emails());
    }

    /** @return \Illuminate\Database\Eloquent\Builder<User> */
    private function students(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->people()->where('role', 'student');
    }

    /** @return list<string> */
    private function codes(): array
    {
        $codes = [];
        foreach (self::SECTIONS as $section => [, $classes]) {
            foreach (array_keys($classes) as $code) {
                $codes[] = $this->code($code, $section);
            }
        }

        return $codes;
    }

    /** Opens one test class from now to the end of the last date. Real classes are refused. */
    public function open(string $code, CarbonImmutable $lastDate): Subject
    {
        $subject = $this->classes()->firstWhere('code', $code);
        if (!$subject) {
            throw new RuntimeException("\"{$code}\" is not one of the test classes.");
        }
        $now = CarbonImmutable::now('Asia/Manila');
        if ($lastDate->lt($now->startOfDay()) || $lastDate->gt($now->startOfDay()->addDays(7))) {
            throw new RuntimeException('Choose a last date from today to seven days from now.');
        }
        Setting::set(self::OPEN_SETTING, json_encode([
            'code' => $subject->code, 'from' => $now->toDateTimeString(), 'last_date' => $lastDate->toDateString(),
        ]));
        $this->forgetCaches();

        return $subject;
    }

    /** Ends the opening. The class follows its normal schedule again. */
    public function close(): void
    {
        Setting::where('key', self::OPEN_SETTING)->first()?->delete();
        $this->forgetCaches();
    }

    public static function isTestClass(?Subject $subject): bool
    {
        return $subject !== null && str_starts_with((string) $subject->code, 'TEST-') && str_ends_with((string) $subject->name, self::LABEL);
    }

    /**
     * The hours of an opened test class on one date, or null when nothing was opened.
     *
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    public static function openingOn(Subject $subject, CarbonImmutable $date): ?array
    {
        if (!self::isTestClass($subject)) {
            return null;
        }
        $opening = json_decode((string) Setting::get(self::OPEN_SETTING, ''), true);
        if (!is_array($opening) || ($opening['code'] ?? null) !== $subject->code || !isset($opening['from'], $opening['last_date'])) {
            return null;
        }
        $day = $date->startOfDay();
        $from = CarbonImmutable::parse($opening['from'], $day->getTimezone());
        if ($day->lt($from->startOfDay()) || $day->toDateString() > $opening['last_date']) {
            return null;
        }

        return [$from->gt($day) ? $from : $day, $day->addDay()];
    }

    /** The opening as a class time for the dashboards, which show classes of one day only. */
    public static function openingSlot(Subject $subject, \Carbon\CarbonInterface $date): ?object
    {
        $opening = self::openingOn($subject, CarbonImmutable::parse($date->toDateString(), 'Asia/Manila'));

        return $opening ? (object) [
            'id' => null, 'subject_id' => $subject->id, 'day' => $date->format('l'),
            'start_time' => $opening[0]->format('H:i:s'), 'end_time' => '23:59:59',
            'room' => $subject->schedules->first()?->room,
        ] : null;
    }

    private function code(string $code, string $section): string
    {
        return "TEST-{$code}-".str_replace('-', '', $section);
    }

    private function sectionName(string $section): string
    {
        return 'TEST '.self::COURSE." {$section}";
    }

    /** @return list<string> */
    private function sectionNames(): array
    {
        return array_map($this->sectionName(...), array_keys(self::SECTIONS));
    }

    /** @return list<string> Seven digits, like real ones. */
    private function studentNumbers(): array
    {
        return array_map(fn (int $i): string => (string) (9900101 + $i), array_keys(self::STUDENTS));
    }

    /** @return list<string> */
    private function emails(): array
    {
        return array_map($this->email(...), [...array_keys(self::TEACHERS), ...$this->studentNumbers()]);
    }

    /** example.com is reserved, so no message can reach a real person. */
    private function email(string $id): string
    {
        return 'test.'.strtolower(str_replace('TEST-', '', $id)).'@example.com';
    }
}
