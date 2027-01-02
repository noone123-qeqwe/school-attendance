<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\ClassSchedule;
use App\Models\Course;
use App\Models\Department;
use App\Models\ExcuseComment;
use App\Models\ExcuseSubmission;
use App\Models\FaceBiometricEnrollment;
use App\Models\Notification;
use App\Models\PhoneNotificationDevice;
use App\Models\ProfileFacePhoto;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\SubjectMaterial;
use App\Models\User;
use App\Models\Warning;
use App\Services\AnalyticsService;
use App\Services\Biometric\FaceBiometricOrchestrator;
use App\Services\FaceOwnershipGuard;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, array $overrides = []): User
    {
        static $seq = 0;
        $seq++;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . " User {$seq}",
            'student_number' => $role === 'student' ? sprintf('2610%03d', $seq) : null,
            'employee_id' => $role !== 'student' ? strtoupper($role) . "-{$seq}" : null,
            'course' => $role === 'student' ? 'BSCS' : strtoupper($role),
            'year_level' => '1',
            'semester' => '1',
            'section' => $role === 'student' ? 'A' : null,
            'email' => "dbopt_{$role}_{$seq}@example.test",
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => true,
            'student_registration_pending' => false,
            'teacher_registration_pending' => false,
            'email_verified_at' => now(),
        ], $overrides));
    }

    public function test_index_optimization_migration_adds_new_indexes_drops_duplicates_and_reverses_cleanly(): void
    {
        $expectedAdded = [
            'sections' => ['perf_sections_course_del_idx', 'perf_sections_del_year_name_idx'],
            'courses' => ['perf_courses_dept_del_idx', 'perf_courses_name_del_idx'],
            'subjects' => ['perf_subjects_del_term_code_idx', 'perf_subjects_del_name_idx'],
            'announcements' => ['perf_ann_del_created_idx'],
            'class_schedules' => ['perf_csched_del_created_idx', 'perf_csched_del_updated_idx'],
            'excuse_submissions' => ['perf_excuse_created_idx'],
            'attendance_corrections' => ['perf_corr_created_idx'],
            'excuse_comments' => ['perf_exc_comments_sub_cr_idx'],
            'subject_materials' => ['perf_subj_materials_subj_cr_idx'],
            'phone_notification_devices' => ['perf_phone_notif_user_cr_idx'],
            'face_biometric_sessions' => ['perf_face_sess_user_purp_stat_idx'],
            'profile_face_photos' => ['perf_pfphotos_source_user_idx'],
            'mis_import_changes' => ['perf_mis_changes_batch_idx', 'perf_mis_changes_user_idx'],
            'mis_aliases' => ['perf_mis_aliases_user_idx'],
            'leaves' => ['perf_leaves_student_status_idx'],
            'event_attendances' => ['perf_ev_attd_event_stu_idx'],
            'event_attendee_groups' => ['perf_ev_grp_event_idx'],
            'event_reschedule_logs' => ['perf_ev_resched_event_cr_idx'],
            'backup_logs' => ['perf_backup_logs_created_idx'],
            'jobs' => ['perf_jobs_queue_res_avail_idx'],
            'personal_access_tokens' => ['perf_pat_expires_idx'],
        ];

        $expectedDropped = [
            'attendance_corrections' => ['idx_attendance_corrections_attendance_status'],
            'otps' => ['otps_email_purpose_index', 'otps_email_index'],
            'jobs' => ['jobs_queue_index'],
        ];

        foreach ($expectedAdded as $table => $names) {
            $existing = array_column(Schema::getIndexes($table), 'name');
            foreach ($names as $name) {
                $this->assertContains($name, $existing, "Missing expected index {$name} on {$table}");
            }
        }

        foreach ($expectedDropped as $table => $names) {
            $existing = array_column(Schema::getIndexes($table), 'name');
            foreach ($names as $name) {
                $this->assertNotContains($name, $existing, "Redundant index {$name} should have been dropped on {$table}");
            }
        }

        // Verify clean rollback (down) and idempotent re-application (up).
        $migration = require database_path('migrations/2027_01_02_000001_optimize_database_indexes.php');
        $migration->down();

        foreach ($expectedAdded as $table => $names) {
            $existing = array_column(Schema::getIndexes($table), 'name');
            foreach ($names as $name) {
                $this->assertNotContains($name, $existing, "Index {$name} on {$table} should be removed after down()");
            }
        }
        foreach ($expectedDropped as $table => $names) {
            $existing = array_column(Schema::getIndexes($table), 'name');
            foreach ($names as $name) {
                $this->assertContains($name, $existing, "Index {$name} on {$table} should be restored after down()");
            }
        }

        $migration->up();
        $migration->up(); // Idempotent second call

        foreach ($expectedAdded as $table => $names) {
            $existing = array_column(Schema::getIndexes($table), 'name');
            foreach ($names as $name) {
                $this->assertContains($name, $existing, "Index {$name} on {$table} should exist after re-applying up()");
            }
        }
    }

    public function test_explain_query_plan_uses_new_indexes_without_full_table_scans(): void
    {
        $queries = [
            'sections' => [
                'sql' => Section::query()->where('course_id', 1)->toRawSql(),
                'index' => 'perf_sections_course_del_idx',
            ],
            'phone_notification_devices' => [
                'sql' => PhoneNotificationDevice::query()->where('user_id', 1)->toRawSql(),
                'index' => 'perf_phone_notif_user_cr_idx',
            ],
            'profile_face_photos' => [
                'sql' => ProfileFacePhoto::query()->where('source_path', ProfileFacePhotoService::CAMERA_ENROLLMENT_SOURCE)->select('user_id')->toRawSql(),
                'index' => 'perf_pfphotos_source_user_idx',
            ],
            'excuse_comments' => [
                'sql' => ExcuseComment::query()->where('excuse_submission_id', 1)->orderBy('created_at')->toRawSql(),
                'index' => 'perf_exc_comments_sub_cr_idx',
            ],
            'subject_materials' => [
                'sql' => SubjectMaterial::query()->where('subject_id', 1)->toRawSql(),
                'index' => 'perf_subj_materials_subj_cr_idx',
            ],
            'announcements' => [
                'sql' => Announcement::query()->selectRaw('COUNT(*) as total')->toRawSql(),
                'index' => 'perf_ann_del_created_idx',
            ],
        ];

        foreach ($queries as $table => $case) {
            $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $case['sql']))->pluck('detail')->join(' | ');
            $this->assertStringContainsString(
                $case['index'],
                $plan,
                "Expected {$table} query to use {$case['index']}; got plan: {$plan}"
            );
        }
    }

    public function test_prepare_older_faces_skips_already_enrolled_templates_in_constant_queries(): void
    {
        $photos = app(ProfileFacePhotoService::class);
        $cache = app(FaceReferenceEmbeddingCache::class);

        mt_srand(42);
        $vec = base64_encode(pack('g*', ...array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 128))));

        for ($i = 0; $i < 15; $i++) {
            $student = $this->makeUser('student');
            $photos->saveCameraEnrollment($student, UploadedFile::fake()->image("face{$i}.jpg", 240, 240)->get());
            FaceBiometricEnrollment::create([
                'user_id' => $student->id,
                'status' => 'enrolled',
                'provider' => 'local_live',
                'external_ref_id' => "local_live_{$student->id}",
                'reference_format' => 'sface-f32le-v1',
                'template_ciphertext' => $cache->encryptTemplate($cache->metadata($student->id, true)['version'], $student->id, [$vec]),
            ]);
        }

        $guard = app(FaceOwnershipGuard::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $prepared = $guard->prepareOlderFaces();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $prepared);
        $this->assertLessThanOrEqual(3, $queryCount, "Expected O(1) queries when all 15 faces already have templates; ran {$queryCount}");
    }

    public function test_check_attendance_rate_and_process_warnings_use_batched_queries_and_issue_expected_warnings(): void
    {
        Setting::set('attendance_rate_threshold', '75');
        Setting::set('warning_threshold', '3');

        $parent = $this->makeUser('parent');
        $belowStudent = $this->makeUser('student');
        $parent->children()->attach($belowStudent->id);

        // 1 present, 3 unexcused absences => 25% rate (<75%) and 3 absences (>=3)
        Attendance::withoutEvents(function () use ($belowStudent): void {
            Attendance::forceCreate(['user_id' => $belowStudent->id, 'subject_code' => 'CS101', 'date' => '2026-12-01', 'status' => 'Present', 'excused' => false]);
            Attendance::forceCreate(['user_id' => $belowStudent->id, 'subject_code' => 'CS101', 'date' => '2026-12-02', 'status' => 'Absent', 'excused' => false]);
            Attendance::forceCreate(['user_id' => $belowStudent->id, 'subject_code' => 'CS101', 'date' => '2026-12-03', 'status' => 'Absent', 'excused' => false]);
            Attendance::forceCreate(['user_id' => $belowStudent->id, 'subject_code' => 'CS101', 'date' => '2026-12-04', 'status' => 'Absent', 'excused' => false]);
        });

        // 24 healthy students with 100% attendance (must not cause N+1 queries)
        Attendance::withoutEvents(function (): void {
            for ($i = 0; $i < 24; $i++) {
                $ok = $this->makeUser('student');
                Attendance::forceCreate(['user_id' => $ok->id, 'subject_code' => 'CS101', 'date' => '2026-12-01', 'status' => 'Present', 'excused' => false]);
                Attendance::forceCreate(['user_id' => $ok->id, 'subject_code' => 'CS101', 'date' => '2026-12-02', 'status' => 'Present', 'excused' => false]);
            }
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('attendance:check-rate')->assertSuccessful();
        $rateQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Previously 25 students ran 50+ per-student attendance count queries alone; now bounded.
        $this->assertLessThan(20, $rateQueries, "attendance:check-rate ran {$rateQueries} queries for 25 students");
        $this->assertTrue(Warning::where('user_id', $belowStudent->id)->where('type', 'Low Attendance Rate')->exists());
        $this->assertTrue(Notification::where('user_id', $parent->id)->where('related_user_id', $belowStudent->id)->where('type', 'warning')->exists());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('attendance:warnings')->assertSuccessful();
        $warningQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(20, $warningQueries, "attendance:warnings ran {$warningQueries} queries for 25 students");
        $this->assertTrue(Warning::where('user_id', $belowStudent->id)->where('type', 'system_absence_threshold')->exists());
        $this->assertTrue(Notification::where('user_id', $parent->id)->where('related_user_id', $belowStudent->id)->where('type', 'warning_3')->exists());
    }

    public function test_cached_children_reuses_preloaded_relation_without_extra_query(): void
    {
        $parent = $this->makeUser('parent');
        $child = $this->makeUser('student');
        $parent->children()->attach($child->id);

        $loaded = $parent->children()->get();
        $parent->setRelation('children', $loaded);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $parent->cachedChildren(['users.id', 'users.name', 'users.student_number', 'users.course', 'users.section']);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $result);
        $this->assertSame($child->id, $result->first()->id);
        $this->assertCount(0, $queries, 'cachedChildren() should reuse already-loaded children relation without re-querying');
    }

    public function test_face_enrollment_status_avoids_duplicate_photo_query_and_skips_ciphertext(): void
    {
        $student = $this->makeUser('student');
        $photos = app(ProfileFacePhotoService::class);
        $photos->saveCameraEnrollment($student, UploadedFile::fake()->image('enroll.jpg', 240, 240)->get());

        FaceBiometricEnrollment::create([
            'user_id' => $student->id,
            'status' => 'enrolled',
            'provider' => 'local_live',
            'external_ref_id' => "local_live_{$student->id}",
            'reference_format' => 'sface-f32le-v1',
            'template_ciphertext' => 'encrypted-blob-payload',
            'sample_count' => 3,
        ]);

        $orchestrator = app(FaceBiometricOrchestrator::class);
        $request = Request::create('/api/biometrics/face/enroll/status', 'GET');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $status = $orchestrator->enrollmentStatus($student, $request);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($status['enrolled']);
        $this->assertTrue($status['has_preview_photo']);

        $photoQueries = array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'profile_face_photos'));
        $enrollQueries = array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'face_biometric_enrollments'));

        $this->assertNotEmpty($photoQueries);
        foreach ($photoQueries as $q) {
            $this->assertStringNotContainsString('select exists(', strtolower($q['query']), 'enrollmentStatus should not run redundant hasCameraEnrollment EXISTS query');
            $this->assertStringNotContainsString('image_ciphertext', $q['query'], 'enrollmentStatus should not read image_ciphertext');
        }
        $this->assertNotEmpty($enrollQueries);
        foreach ($enrollQueries as $q) {
            $this->assertStringNotContainsString('template_ciphertext', $q['query'], 'enrollmentStatus should not read template_ciphertext');
        }
    }

    public function test_admin_collapsed_stats_for_parents_schedules_and_academic_overview_stay_accurate(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher');
        $pendingTeacher = $this->makeUser('teacher', ['teacher_registration_pending' => true]);
        $student = $this->makeUser('student');
        $pendingStudent = $this->makeUser('student', ['student_registration_pending' => true]);

        $linkedParent = $this->makeUser('parent', ['is_active' => true]);
        $linkedParent->children()->attach($student->id);
        $unlinkedActiveParent = $this->makeUser('parent', ['is_active' => true]);
        $inactiveParent = $this->makeUser('parent', ['is_active' => false]);

        $term = AcademicYear::create([
            'name' => '2026-2027',
            'semester' => 1,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonths(2)->toDateString(),
            'is_current' => true,
        ]);
        $dept = Department::create(['code' => 'CCS', 'name' => 'Computing']);
        $course = Course::create(['department_id' => $dept->id, 'code' => 'BSCS', 'name' => 'BS Computer Science']);
        $section = Section::create(['course_id' => $course->id, 'name' => 'A', 'year_level' => 1]);

        $subjWithTeacher = Subject::create([
            'code' => 'CS101', 'name' => 'Intro', 'year_level' => 1, 'semester' => 1,
            'course' => 'BSCS', 'section' => 'A', 'instructor_id' => $teacher->id, 'academic_year_id' => $term->id,
        ]);
        $subjNoTeacherNoTerm = Subject::create([
            'code' => 'CS102', 'name' => 'Unassigned', 'year_level' => 1, 'semester' => 1,
            'course' => 'BSCS', 'section' => 'A', 'instructor_id' => null, 'academic_year_id' => null,
        ]);

        ClassSchedule::create([
            'subject_id' => $subjWithTeacher->id,
            'teacher_id' => $teacher->id,
            'section_id' => $section->id,
            'day_of_week' => 'Monday',
            'start_time' => '08:00',
            'end_time' => '10:00',
            'room' => 'RM-101',
        ]);
        ClassSchedule::create([
            'subject_id' => $subjWithTeacher->id,
            'teacher_id' => $teacher->id,
            'section_id' => $section->id,
            'day_of_week' => 'Wednesday',
            'start_time' => '08:00',
            'end_time' => '10:00',
            'room' => 'RM-102',
        ]);

        $att = Attendance::withoutEvents(fn () => Attendance::forceCreate([
            'user_id' => $student->id,
            'subject_id' => $subjWithTeacher->id,
            'subject_code' => $subjWithTeacher->code,
            'date' => now()->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]));
        ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $att->id,
            'reason' => 'Illness',
            'description' => 'Doctor note',
            'status' => 'pending',
        ]);
        AttendanceCorrection::create([
            'student_id' => $student->id,
            'attendance_id' => $att->id,
            'reason' => 'Missed scan',
            'status' => 'pending',
        ]);

        // 1. ParentManagementController::index stats
        $parentResp = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.parents.index'))
            ->assertOk();
        $parentStats = $parentResp->viewData('stats');
        $this->assertSame(3, $parentStats['total']);
        $this->assertSame(2, $parentStats['active']);
        $this->assertSame(1, $parentStats['inactive']);
        $this->assertSame(1, $parentStats['linked']);
        $this->assertSame(2, $parentStats['unlinked']);

        // 2. ClassScheduleController::index stats
        $schedResp = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.class-schedules.index'))
            ->assertOk();
        $schedStats = $schedResp->viewData('stats');
        $this->assertSame(2, $schedStats['total']);
        $this->assertSame(1, $schedStats['subjects']);
        $this->assertSame(1, $schedStats['sections']);
        $this->assertSame(2, $schedStats['rooms']);

        // 3. AnalyticsService::getAcademicOverviewData collapsed attention & directory counts
        $overview = app(AnalyticsService::class)->getAcademicOverviewData();
        $this->assertSame(2, $overview['directoryCounts']['students']);
        $this->assertSame(2, $overview['directoryCounts']['teachers']);
        $this->assertSame(1, $overview['attention']['pendingStudents']);
        $this->assertSame(1, $overview['attention']['pendingTeachers']);
        $this->assertSame(1, $overview['attention']['pendingExcuses']);
        $this->assertSame(1, $overview['attention']['pendingCorrections']);
        $this->assertSame(1, $overview['attention']['classesWithoutTeacher']);
        $this->assertSame(1, $overview['attention']['classesWithoutTerm']);
    }
}
