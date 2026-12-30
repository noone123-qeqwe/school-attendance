<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\StudentAssistantAttendanceReport;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use App\Services\SubjectRosterService;
use App\Services\TeacherDashboardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TeacherDashboardRedesignTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' Test User',
            'student_number' => $role === 'student' ? '2026-' . random_int(10000, 99999) : null,
            'employee_id' => $role === 'teacher' ? 'FAC-' . random_int(1000, 9999) : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '2',
            'semester' => '1',
            'email' => $role . '.' . uniqid('', true) . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    public function test_teacher_dashboard_enforces_strict_teacher_isolation(): void
    {
        $teacherA = $this->createUser('teacher', ['name' => 'Prof. Elena Santos']);
        $teacherB = $this->createUser('teacher', ['name' => 'Prof. Marco Reyes']);

        $studentA = $this->createUser('student', ['name' => 'Alice Mendoza', 'course' => 'BSCS', 'year_level' => '2']);
        $studentB = $this->createUser('student', ['name' => 'Bruno Alvarez', 'course' => 'BSIT', 'year_level' => '3']);

        $subjectA = Subject::create([
            'code' => 'CS201',
            'name' => 'Algorithms',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'instructor_id' => $teacherA->id,
            'section' => 'A',
        ]);
        $subjectA->enrolledStudents()->attach($studentA->id);

        $subjectB = Subject::create([
            'code' => 'IT399',
            'name' => 'Secret Other Class',
            'course' => 'BSIT',
            'year_level' => 3,
            'semester' => 1,
            'instructor_id' => $teacherB->id,
            'section' => 'Z',
        ]);
        $subjectB->enrolledStudents()->attach($studentB->id);

        $today = now('Asia/Manila')->toDateString();

        Attendance::create([
            'user_id' => $studentA->id,
            'subject_id' => $subjectA->id,
            'subject_code' => $subjectA->code,
            'date' => $today,
            'status' => 'Present',
            'excused' => false,
        ]);

        // Teacher B's student has 3 consecutive absences, pending excuse, pending correction, private meeting, and subject announcement
        foreach ([0, 1, 2] as $daysAgo) {
            $attB = Attendance::create([
                'user_id' => $studentB->id,
                'subject_id' => $subjectB->id,
                'subject_code' => $subjectB->code,
                'date' => now('Asia/Manila')->subDays($daysAgo)->toDateString(),
                'status' => 'Absent',
                'excused' => false,
            ]);
            if ($daysAgo === 0) {
                ExcuseSubmission::create([
                    'user_id' => $studentB->id,
                    'attendance_id' => $attB->id,
                    'reason' => 'Teacher B Private Excuse',
                    'description' => 'Detailed private excuse note for Teacher B.',
                    'status' => 'pending',
                ]);
                AttendanceCorrection::create([
                    'attendance_id' => $attB->id,
                    'student_id' => $studentB->id,
                    'reason' => 'Teacher B Private Correction',
                    'status' => 'pending',
                ]);
            }
        }

        Event::create([
            'name' => 'Teacher B Confidential Meeting',
            'type' => 'meeting',
            'status' => 'scheduled',
            'date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'start_time' => '14:00',
            'end_time' => '15:00',
            'organizer_id' => $teacherB->id,
            'created_by' => $teacherB->id,
        ]);

        Announcement::create([
            'title' => 'Teacher B Private Subject Notice',
            'content' => 'Only for IT399.',
            'target_audience' => 'Subject',
            'target_id' => $subjectB->id,
            'author_id' => $teacherB->id,
        ]);

        $response = $this->actingAs($teacherA)->get(route('teacher.dashboard'));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('CS201', $html);
        $this->assertStringNotContainsString('Recent Attendance Activity', $html);
        $this->assertTrue($response->viewData('recentAttendance')->contains('user_id', $studentA->id));
        $this->assertFalse($response->viewData('recentAttendance')->contains('user_id', $studentB->id));

        // Zero leakage from Teacher B
        $this->assertStringNotContainsString('IT399', $html);
        $this->assertStringNotContainsString('Secret Other Class', $html);
        $this->assertStringNotContainsString('Bruno Alvarez', $html);
        $this->assertStringNotContainsString('Teacher B Private Excuse', $html);
        $this->assertStringNotContainsString('Teacher B Private Correction', $html);
        $this->assertStringNotContainsString('Teacher B Confidential Meeting', $html);
        $this->assertStringNotContainsString('Teacher B Private Subject Notice', $html);
    }

    public function test_scheduled_now_without_qr_is_not_counted_as_recorded_and_live_qr_banner_shows_accurate_counts(): void
    {
        $frozenNow = Carbon::create(2026, 12, 14, 9, 30, 0, 'Asia/Manila'); // Monday 9:30 AM
        Carbon::setTestNow($frozenNow);

        try {
            $teacher = $this->createUser('teacher', ['name' => 'Prof. Clara Mendoza']);
            $s1 = $this->createUser('student', ['name' => 'Student One']);
            $s2 = $this->createUser('student', ['name' => 'Student Two']);

            // Subject 1: Currently in its scheduled window (9:00-10:30) with NO QR and NO attendance yet
            $schedNoRoll = Subject::create([
                'code' => 'CS101',
                'name' => 'Intro to Computing',
                'year_level' => 1,
                'semester' => 1,
                'instructor_id' => $teacher->id,
                'section' => 'A',
            ]);
            $schedNoRoll->enrolledStudents()->attach([$s1->id, $s2->id]);
            Schedule::create([
                'subject_id' => $schedNoRoll->id,
                'day' => 'Monday',
                'start_time' => '09:00',
                'end_time' => '10:30',
                'room' => 'Room 101',
            ]);

            // Subject 2: Ended earlier today (7:00-8:30) with NO attendance -> Missing Roll
            $endedMissed = Subject::create([
                'code' => 'CS102',
                'name' => 'Discrete Math',
                'year_level' => 1,
                'semester' => 1,
                'instructor_id' => $teacher->id,
                'section' => 'B',
            ]);
            $endedMissed->enrolledStudents()->attach([$s1->id]);
            Schedule::create([
                'subject_id' => $endedMissed->id,
                'day' => 'Monday',
                'start_time' => '07:00',
                'end_time' => '08:30',
                'room' => 'Room 102',
            ]);

            // Subject 3: Active Live QR session with 1/2 students checked in
            $liveSubject = Subject::create([
                'code' => 'CS205',
                'name' => 'Operating Systems',
                'year_level' => 2,
                'semester' => 1,
                'instructor_id' => $teacher->id,
                'section' => 'A',
            ]);
            $liveSubject->enrolledStudents()->attach([$s1->id, $s2->id]);
            Schedule::create([
                'subject_id' => $liveSubject->id,
                'day' => 'Monday',
                'start_time' => '09:00',
                'end_time' => '11:00',
                'room' => 'Lab 205',
            ]);

            $liveSession = AttendanceSession::create([
                'subject_code' => $liveSubject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => 'LIVE01',
                'expires_at' => $frozenNow->copy()->addMinutes(5),
                'session_ends_at' => $frozenNow->copy()->addMinutes(45),
                'active' => true,
            ]);

            Attendance::create([
                'user_id' => $s1->id,
                'subject_id' => $liveSubject->id,
                'subject_code' => $liveSubject->code,
                'session_id' => $liveSession->id,
                'date' => $frozenNow->toDateString(),
                'status' => 'Present',
                'excused' => false,
            ]);

            // Subject 4: Upcoming Wednesday class with different start time than Friday
            $upcomingSub = Subject::create([
                'code' => 'CS310',
                'name' => 'Database Systems',
                'year_level' => 3,
                'semester' => 1,
                'instructor_id' => $teacher->id,
            ]);
            Schedule::create([
                'subject_id' => $upcomingSub->id,
                'day' => 'Friday',
                'start_time' => '08:00',
                'end_time' => '09:30',
                'room' => 'Room 301',
            ]);
            Schedule::create([
                'subject_id' => $upcomingSub->id,
                'day' => 'Wednesday',
                'start_time' => '14:30',
                'end_time' => '16:00',
                'room' => 'Lab 305',
            ]);

            $service = app(TeacherDashboardService::class);
            $data = $service->buildFor($teacher, Request::create('/teacher/dashboard'), $frozenNow);

            // Only CS205 (Live QR) counts as recorded/active — CS101 (scheduled without roll) MUST NOT be counted!
            $this->assertSame(3, $data['todayCount']);
            $this->assertSame(1, $data['recordedTodayCount']);
            $this->assertSame(2, $data['needsAttendanceTodayCount']); // CS101 + CS102
            $this->assertSame(2, $data['totalStudents']); // Deduplicated across 3 overlapping classes!

            // Verify exact per-day upcoming slot time (Wednesday 2:30 PM, NOT Friday 8:00 AM)
            $upcomingRow = $data['upcomingRows']->firstWhere('subject.code', 'CS310');
            $this->assertNotNull($upcomingRow);
            $this->assertSame('Wed 2:30 PM', $upcomingRow->nextTimeLabel);
            $this->assertSame('Lab 305', $upcomingRow->room);

            // Verify rendered HTML shows accurate states
            $html = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
            $this->assertStringContainsString('QR code is open', $html);
            $this->assertStringContainsString('Open QR code (CS205)', $html);
            $this->assertStringContainsString('Now &middot; no attendance yet', $html);
            $this->assertStringContainsString('Ended &middot; no attendance yet', $html);
            $this->assertStringContainsString('3 classes today · 2 classes without attendance yet', html_entity_decode($html));
            $this->assertSame(1, substr_count($html, 'Open QR code</a>'), 'One button for the open class, in the top card only.');
            $this->assertStringNotContainsString('% avg', $html);
            $this->assertStringContainsString('Wed 2:30 PM', $html);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_class_without_students_is_never_reported_as_missing_attendance(): void
    {
        $frozenNow = Carbon::create(2026, 12, 14, 15, 0, 0, 'Asia/Manila'); // Monday 3:00 PM
        Carbon::setTestNow($frozenNow);

        try {
            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $make = function (string $code) use ($teacher): Subject {
                $subject = Subject::create(['code' => $code, 'name' => 'Class ' . $code, 'year_level' => 1, 'semester' => 1, 'instructor_id' => $teacher->id]);
                Schedule::create(['subject_id' => $subject->id, 'day' => 'Monday', 'start_time' => '07:00', 'end_time' => '08:30', 'room' => 'Room 1']);

                return $subject;
            };
            $make('EMPTY1');

            $html = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->assertViewHas('needsAttendanceTodayCount', 0)->getContent();
            $this->assertStringContainsString('No students yet', $html);
            $this->assertStringNotContainsString('no attendance yet', $html);

            // With students, the class card has the one main button and the page header has none.
            $make('FULL1')->enrolledStudents()->attach([$student->id]);
            $html = $this->get(route('teacher.dashboard'))->assertOk()->assertViewHas('needsAttendanceTodayCount', 1)->getContent();
            $this->assertStringContainsString('Ended today', $html);
            $this->assertSame(1, substr_count($html, '>Enter attendance</a>'));
            $this->assertStringNotContainsString('tf-btn-primary tf-take-att-btn', $html);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_holiday_banner_suppresses_missing_roll_alerts_on_holiday(): void
    {
        $frozenNow = Carbon::create(2026, 12, 14, 15, 0, 0, 'Asia/Manila'); // Monday 3:00 PM
        Carbon::setTestNow($frozenNow);

        try {
            $teacher = $this->createUser('teacher');
            $subject = Subject::create([
                'code' => 'CS150',
                'name' => 'Computer Organization',
                'year_level' => 1,
                'semester' => 1,
                'instructor_id' => $teacher->id,
            ]);
            Schedule::create([
                'subject_id' => $subject->id,
                'day' => 'Monday',
                'start_time' => '09:00',
                'end_time' => '10:30',
                'room' => 'Room 201',
            ]);

            Holiday::create([
                'date' => $frozenNow->toDateString(),
                'name' => 'Campus Foundation Day',
                'type' => 'school',
                'description' => 'All regular classes suspended for campus festivities.',
                'is_active' => true,
                'created_by' => $teacher->id,
            ]);

            $service = app(TeacherDashboardService::class);
            $data = $service->buildFor($teacher, Request::create('/teacher/dashboard'), $frozenNow);

            $this->assertNotNull($data['todayHoliday']);
            $this->assertSame(0, $data['needsAttendanceTodayCount']);
            $this->assertSame('holiday', $data['todayRows']->first()->stateKey);

            $html = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
            $this->assertStringContainsString('Campus Foundation Day', $html);
            $this->assertStringNotContainsString('no attendance yet', $html);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_student_concerns_accuracy_policy_safe_links_and_excused_exclusion(): void
    {
        $frozenNow = Carbon::create(2026, 12, 14, 11, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($frozenNow);

        try {
            $teacher = $this->createUser('teacher');
            $subject = Subject::create([
                'code' => 'CS301',
                'name' => 'Software Engineering',
                'year_level' => 3,
                'semester' => 1,
                'instructor_id' => $teacher->id,
                'section' => 'A',
            ]);

            // 1. OSAS Critical: 3 consecutive unexcused absences (enrolled)
            $osasStudent = $this->createUser('student', ['name' => 'Carlos Consecutive']);
            $subject->enrolledStudents()->attach($osasStudent->id);
            foreach ([0, 2, 4] as $d) {
                Attendance::create([
                    'user_id' => $osasStudent->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $frozenNow->copy()->subDays($d)->toDateString(),
                    'status' => 'Absent',
                    'excused' => false,
                ]);
            }

            // 2. Frequent Late: 3 lates, 100% attended (enrolled)
            $lateStudent = $this->createUser('student', ['name' => 'Diana Latecomer']);
            $subject->enrolledStudents()->attach($lateStudent->id);
            foreach ([0, 1, 2] as $d) {
                Attendance::create([
                    'user_id' => $lateStudent->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $frozenNow->copy()->subDays($d)->toDateString(),
                    'status' => 'Late',
                    'excused' => false,
                ]);
            }

            // 3. Excused absences ONLY -> MUST NOT trigger concern!
            $excusedStudent = $this->createUser('student', ['name' => 'Ethan Excused']);
            $subject->enrolledStudents()->attach($excusedStudent->id);
            foreach ([0, 1, 2] as $d) {
                Attendance::create([
                    'user_id' => $excusedStudent->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $frozenNow->copy()->subDays($d)->toDateString(),
                    'status' => 'Absent',
                    'excused' => true,
                ]);
            }

            // 4. Historical student NOT currently enrolled (different cohort) -> link must fall back to classroom records (never 403!)
            $historicalStudent = $this->createUser('student', [
                'name' => 'Fiona Historical',
                'course' => 'BSA',
                'year_level' => '4',
                'semester' => '2',
            ]);
            foreach ([0, 1] as $d) {
                Attendance::create([
                    'user_id' => $historicalStudent->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $frozenNow->copy()->subDays($d)->toDateString(),
                    'status' => 'Absent',
                    'excused' => false,
                ]);
            }

            // 5. Teacher's own faculty absence -> MUST be excluded from all student metrics!
            Attendance::create([
                'user_id' => $teacher->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $frozenNow->toDateString(),
                'status' => 'Absent',
                'excused' => false,
            ]);

            Warning::create([
                'user_id' => $osasStudent->id,
                'subject_code' => $subject->code,
                'type' => 'warning_consecutive_3',
                'message' => 'OSAS notice issued',
                'sent_by' => $teacher->id,
            ]);

            $service = app(TeacherDashboardService::class);
            $data = $service->buildFor($teacher, Request::create('/teacher/dashboard'), $frozenNow);

            $this->assertSame(3, $data['studentConcernsCount']); // Carlos, Diana, Fiona (NOT Ethan, NOT teacher)
            $this->assertSame(2, $data['criticalConcernsCount']); // Carlos (OSAS) + Fiona (0% rate < 65%)

            $items = $data['studentConcerns'];
            $this->assertSame('Carlos Consecutive', $items[0]->student_name);
            $this->assertTrue($items[0]->is_consecutive_3);
            $this->assertTrue($items[0]->has_warning);
            $this->assertTrue($items[0]->can_view_profile);

            $fionaItem = $items->firstWhere('student_name', 'Fiona Historical');
            $this->assertNotNull($fionaItem);
            $this->assertFalse($fionaItem->can_view_profile);

            $this->assertNull($items->firstWhere('student_name', 'Ethan Excused'));

            // Every single concern detail URL MUST return HTTP 200 (zero 403s)
            foreach ($items as $concern) {
                $this->actingAs($teacher)->get($concern->detail_url)->assertOk();
            }

            $html = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
            preg_match('/<section[^>]*id="studentConcernsCard"[^>]*>.*?<\/section>/s', $html, $concernMatch);
            $concernsHtml = $concernMatch[0] ?? '';
            $this->assertNotEmpty($concernsHtml);
            $this->assertStringContainsString('Carlos Consecutive', $concernsHtml);
            $this->assertStringContainsString('Absent 3 or more times in a row (OSAS)', $concernsHtml);
            $this->assertStringContainsString('Diana Latecomer', $concernsHtml);
            $this->assertStringContainsString('Late 3 times', $concernsHtml);
            $this->assertStringNotContainsString('Ethan Excused', $concernsHtml);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_unified_pending_reviews_attendance_math_trends_announcements_and_events(): void
    {
        $frozenNow = Carbon::create(2026, 12, 14, 10, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($frozenNow);

        try {
            $teacher = $this->createUser('teacher', ['name' => 'Prof. Gabriel Cruz']);
            $student = $this->createUser('student', ['name' => 'Hannah Rivera']);
            $assistant = $this->createUser('student', ['name' => 'Ian Assistant']);

            $subject = Subject::create([
                'code' => 'CS401',
                'name' => 'Machine Learning',
                'year_level' => 4,
                'semester' => 1,
                'instructor_id' => $teacher->id,
                'section' => 'A',
            ]);
            $subject->enrolledStudents()->attach([$student->id, $assistant->id]);

            // Current 7 days: 3 attended (1 Present, 1 Late, 1 Excused) + 1 Absent = 75.0%
            $attToday = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $frozenNow->toDateString(),
                'status' => 'Absent',
                'excused' => false,
            ]);
            Attendance::create([
                'user_id' => $assistant->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $frozenNow->toDateString(),
                'status' => 'Present',
                'excused' => false,
            ]);
            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $frozenNow->copy()->subDays(1)->toDateString(),
                'status' => 'Late',
                'excused' => false,
            ]);
            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $frozenNow->copy()->subDays(2)->toDateString(),
                'status' => 'Absent',
                'excused' => true,
            ]);

            // Prior 7 days (8-10 days ago): 2 Present out of 2 = 100% -> delta = 75.0 - 100.0 = -25.0
            foreach ([8, 9] as $d) {
                Attendance::create([
                    'user_id' => $student->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $frozenNow->copy()->subDays($d)->toDateString(),
                    'status' => 'Present',
                    'excused' => false,
                ]);
            }

            // 1 pending student excuse + 1 pending teacher's OWN excuse (must be excluded!)
            ExcuseSubmission::create([
                'user_id' => $student->id,
                'attendance_id' => $attToday->id,
                'reason' => 'Medical appointment',
                'description' => 'Scheduled clinic consultation with doctor certificate.',
                'status' => 'pending',
            ]);
            $teacherOwnAtt = Attendance::create([
                'user_id' => $teacher->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $frozenNow->toDateString(),
                'status' => 'Absent',
                'excused' => false,
            ]);
            ExcuseSubmission::create([
                'user_id' => $teacher->id,
                'attendance_id' => $teacherOwnAtt->id,
                'reason' => 'Faculty seminar leave',
                'description' => 'Attending regional academic summit.',
                'status' => 'pending',
            ]);

            // 1 pending attendance correction
            AttendanceCorrection::create([
                'attendance_id' => $attToday->id,
                'student_id' => $student->id,
                'reason' => 'QR scan failed due to Wi-Fi drop',
                'status' => 'pending',
            ]);

            // 1 pending student assistant attendance report
            $session = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => 'ASST01',
                'expires_at' => $frozenNow->copy()->subHour(),
                'session_ends_at' => $frozenNow->copy()->subMinutes(10),
                'active' => false,
            ]);
            StudentAssistantAttendanceReport::create([
                'attendance_session_id' => $session->id,
                'student_id' => $student->id,
                'submitted_by' => $assistant->id,
                'suggested_status' => 'present',
                'review_status' => 'pending',
                'reason' => 'Student arrived with dead battery',
            ]);

            // Teacher-scoped announcements (Faculty + Subject) & teacher's own meeting
            Announcement::create([
                'title' => 'Faculty Grade Submission Reminder',
                'content' => 'Please finalize midterm attendance sheets by Friday.',
                'target_audience' => 'Teacher',
                'author_id' => $teacher->id,
            ]);
            Announcement::create([
                'title' => 'CS401 Lab Room Relocation',
                'content' => 'Move to AI Lab 402 this Thursday.',
                'target_audience' => 'Subject',
                'target_id' => $subject->id,
                'author_id' => $teacher->id,
            ]);
            Event::create([
                'name' => 'Department Faculty Sync',
                'type' => 'meeting',
                'status' => 'scheduled',
                'date' => $frozenNow->copy()->addDays(3)->toDateString(),
                'start_time' => '13:30',
                'end_time' => '14:30',
                'location' => 'Conference Room B',
                'organizer_id' => $teacher->id,
                'created_by' => $teacher->id,
            ]);

            $service = app(TeacherDashboardService::class);
            $data = $service->buildFor($teacher, Request::create('/teacher/dashboard'), $frozenNow);

            // Overall: 5 attended / 6 total = 83.3%, WoW delta = -25.0
            $this->assertSame(83.3, $data['overallAttendanceRate']);
            $this->assertSame(-25.0, $data['attendanceTrendDelta']);

            // Today: 1 Present, 1 Absent, 0 Late, 0 Excused = 50.0%
            $this->assertSame(1, $data['todayAttendanceSummary']['present']);
            $this->assertSame(1, $data['todayAttendanceSummary']['absent']);
            $this->assertSame(50.0, $data['todayAttendanceSummary']['rate']);

            // Unified Pending Reviews: 1 student excuse + 1 correction + 1 assistant report = 3 (excludes teacher's own excuse!)
            $this->assertSame(1, $data['pendingExcuses']);
            $this->assertSame(1, $data['pendingCorrectionsCount']);
            $this->assertSame(1, $data['pendingAssistantReportsCount']);
            $this->assertSame(3, $data['totalPendingReviews']);

            $html = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
            $this->assertStringNotContainsString('id="classesBelowThresholdCard"', $html);
            $this->assertStringContainsString('data-updates-tab="events"', $html);
            $this->assertStringContainsString('data-updates-tab="announcements"', $html);
            $this->assertMatchesRegularExpression('/Requests to review<\/h2>\s*<span class="tf-oc-badge is-amber">3</', $html);
            $this->assertStringContainsString('Medical appointment', $html);
            $this->assertStringNotContainsString('Faculty seminar leave', $html);
            $this->assertStringContainsString('QR scan failed due to Wi-Fi drop', $html);
            $this->assertStringContainsString('1 list from your student assistant', $html);
            $this->assertStringContainsString('Faculty Grade Submission Reminder', $html);
            $this->assertStringContainsString('CS401 Lab Room Relocation', $html);
            $this->assertStringContainsString('Department Faculty Sync', $html);
            $this->assertStringContainsString('Conference Room B', $html);

            $detail = route('teacher.excuse.reviews', [
                'status' => 'pending', 'student_id' => $student->id, 'subject' => $subject->code,
            ]);
            $this->assertStringContainsString(e($detail), $html);
            $this->get($detail)->assertOk()->assertSee('Medical appointment')
                ->assertViewHas('excuseSubmissions', fn ($requests) => $requests->total() === 1
                    && $requests->first()->attendance_id === $attToday->id);

            // Verify dashboard action links return HTTP 200
            $this->actingAs($teacher)->get(route('teacher.reports', ['date' => $frozenNow->toDateString(), 'status' => 'present']))->assertOk();
            $this->actingAs($teacher)->get(route('teacher.corrections', ['status' => 'pending']))->assertOk()
                ->assertSee('QR scan failed due to Wi-Fi drop');
            $this->actingAs($teacher)->get(route('teacher.classroom.assistant-attendance.index', $subject->code))->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_batched_roster_summary_deduplicates_overlapping_enrollments_and_cohort_matches(): void
    {
        $teacher = $this->createUser('teacher');
        $enrolledBoth = $this->createUser('student', ['course' => 'BSCS', 'year_level' => '2', 'semester' => '1']);
        $cohortOnly = $this->createUser('student', ['course' => 'BSCS', 'year_level' => '2', 'semester' => '1']);
        $pendingStudent = $this->createUser('student', [
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'student_registration_pending' => true,
        ]);

        $sub1 = Subject::create([
            'code' => 'CS210',
            'name' => 'Data Structures',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'instructor_id' => $teacher->id,
        ]);
        $sub2 = Subject::create([
            'code' => 'CS211',
            'name' => 'Web Development',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'instructor_id' => $teacher->id,
        ]);

        $sub1->enrolledStudents()->attach([$enrolledBoth->id, $pendingStudent->id]);
        $sub2->enrolledStudents()->attach([$enrolledBoth->id]);

        $summary = SubjectRosterService::rosterSummary(collect([$sub1, $sub2]));

        // Both active students match both subjects; pending student is excluded; unique_total is 2 (not 4!)
        $this->assertSame(2, $summary['unique_total']);
        $this->assertSame(2, $summary['by_subject_id'][$sub1->id]);
        $this->assertSame(2, $summary['by_subject_id'][$sub2->id]);
    }

    public function test_brand_new_teacher_empty_state_renders_cleanly_without_errors(): void
    {
        $newTeacher = $this->createUser('teacher', ['name' => 'Prof. New Instructor']);

        $response = $this->actingAs($newTeacher)->get(route('teacher.dashboard'));
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('Add your first class', $html);
        $this->assertStringNotContainsString('tf-focus-tile', $html);
        $this->assertStringContainsString('No classes yet', $html);
        $this->assertStringNotContainsString('Attendance Overview', $html);
        $this->assertStringNotContainsString('Recent Attendance Activity', $html);
        $this->assertStringNotContainsString('No recent student attendance entries recorded yet.', $html);
        $this->assertStringContainsString('No events, exams or holidays in the next 30 days.', $html);
        // One message and one button, no cards about students who do not exist yet.
        $this->assertStringNotContainsString('No student needs a follow-up', $html);
        $this->assertStringNotContainsString('Nothing to review', $html);
        $this->assertSame(1, substr_count($html, 'Add your first class'));
    }

    public function test_bento_focus_tile_low_class_watchlist_and_schedule_overflow_cap(): void
    {
        $frozenNow = Carbon::create(2026, 12, 14, 9, 30, 0, 'Asia/Manila'); // Monday
        Carbon::setTestNow($frozenNow);

        try {
            $teacher = $this->createUser('teacher', ['name' => 'Prof. Bento Lead']);
            $student = $this->createUser('student', ['name' => 'Marco Enrolled']);

            $subjects = [];
            for ($i = 1; $i <= 10; $i++) {
                $code = sprintf('CS%03d', 500 + $i);
                $sub = Subject::create([
                    'code' => $code,
                    'name' => "Course {$i}",
                    'year_level' => 1,
                    'semester' => 1,
                    'instructor_id' => $teacher->id,
                    'section' => 'A',
                ]);
                $sub->enrolledStudents()->attach($student->id);
                Schedule::create([
                    'subject_id' => $sub->id,
                    'day' => 'Monday',
                    'start_time' => sprintf('%02d:00', 7 + $i),
                    'end_time' => sprintf('%02d:50', 7 + $i),
                    'room' => 'Room ' . (100 + $i),
                ]);
                $subjects[$i] = $sub;
            }

            // Live QR on CS501 -> promotes to Focus Tile
            AttendanceSession::create([
                'subject_code' => $subjects[1]->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => 'BEN501',
                'expires_at' => $frozenNow->copy()->addMinutes(20),
                'session_ends_at' => $frozenNow->copy()->addMinutes(20),
                'active' => true,
            ]);

            // Low attendance (< 80%) on CS502 -> populates Classes Below 80% watchlist (33%)
            foreach ([1, 2] as $d) {
                Attendance::create([
                    'user_id' => $student->id,
                    'subject_id' => $subjects[2]->id,
                    'subject_code' => $subjects[2]->code,
                    'date' => $frozenNow->copy()->subDays($d)->toDateString(),
                    'status' => 'Absent',
                    'excused' => false,
                ]);
            }
            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subjects[2]->id,
                'subject_code' => $subjects[2]->code,
                'date' => $frozenNow->copy()->subDays(3)->toDateString(),
                'status' => 'Present',
                'excused' => false,
            ]);

            $html = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();

            $this->assertStringContainsString('tf-focus-tile is-live', $html);
            $this->assertStringContainsString('Open QR code</a>', $html);
            $this->assertStringContainsString('id="classesBelowThresholdCard"', $html);
            $this->assertStringContainsString('CS502', $html);
            $this->assertStringContainsString('33%', $html);
            $this->assertStringContainsString('id="dashScheduleSearch"', $html);
            $this->assertStringContainsString('id="dashScheduleToggleBtn"', $html);
            $this->assertStringContainsString('Show 1 more class', $html);
            $this->assertSame(1, substr_count($html, 'data-sched-overflow="1"'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pages_of_a_teacher_without_classes_show_one_message_and_no_filters(): void
    {
        $newTeacher = $this->createUser('teacher', ['name' => 'Prof. New Instructor']);
        $this->actingAs($newTeacher);

        foreach (['teacher.classroom.index' => 'id="teacherClassSort"', 'teacher.students' => 'id="studentSearchInput"', 'teacher.reports' => 'id="teacherReportDate"',
            'teacher.excuse.reviews' => 'id="selectAllCheckbox"', 'teacher.corrections' => 'All Statuses', 'teacher.absent' => 'Unexcused'] as $route => $filter) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('No classes yet', $html, $route);
            $this->assertStringContainsString('Add your first class', $html, $route);
            $this->assertStringNotContainsString($filter, $html, $route);
        }
        $this->get(route('teacher.notifications'))->assertOk()
            ->assertSee('No notifications yet')->assertDontSee('id="notifStatusFilter"', false)->assertDontSee('id="pageMarkAllReadBtn"', false);
        // A search that finds nothing is not the same as having no classes.
        $this->get(route('teacher.classroom.index', ['search' => 'zzz']))->assertOk()
            ->assertSee('No classes match your search')->assertDontSee('Add your first class');
    }
}
