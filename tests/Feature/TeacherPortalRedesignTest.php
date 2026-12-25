<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TeacherPortalRedesignTest extends TestCase
{
    use RefreshDatabase;

    private function createSyntheticUser(string $role, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' Redesign User',
            'student_number' => $role === 'student' ? '2026-REDESIGN-01' : null,
            'employee_id' => $role === 'teacher' ? 'FAC-REDESIGN-01' : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '1',
            'semester' => '1',
            'email' => $role . '.redesign.' . uniqid() . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => true,
        ], $overrides));
    }

    public function test_teacher_dashboard_renders_unified_command_canvas_navigation_and_live_hooks(): void
    {
        $teacher = $this->createSyntheticUser('teacher', [
            'name' => 'Prof. Clara Mendoza',
            'employee_id' => 'FAC-2026-900',
        ]);
        $student = $this->createSyntheticUser('student', [
            'name' => 'Synthetic Student One',
            'student_number' => '2026-9901',
        ]);

        $subject = Subject::create([
            'code' => 'CS301',
            'name' => 'Algorithms & Data Structures',
            'year_level' => 3,
            'semester' => 1,
            'instructor_id' => $teacher->id,
            'section' => 'A',
        ]);

        Schedule::create([
            'subject_id' => $subject->id,
            'day' => now()->format('l'),
            'start_time' => '09:00',
            'end_time' => '10:30',
            'room' => 'Room 304',
        ]);

        Attendance::create([
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'date' => now()->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        $response = $this->actingAs($teacher)->get(route('teacher.dashboard'));
        $response->assertOk();

        $html = $response->getContent();

        $this->assertStringNotContainsString('id="dashLaunchQrBtn"', $html);

        // Dedicated Teacher Oxblood/Porcelain frontend + Inter & JetBrains Mono typography
        $this->assertStringContainsString('family=Inter', $html);
        $this->assertStringContainsString('JetBrains+Mono', $html);
        $this->assertStringContainsString('css/teacher-frontend.css', $html);
        $this->assertStringContainsString('js/teacher-frontend.js', $html);
        $this->assertStringNotContainsString('student-frontend.css', $html);

        // Streamlined single-line sidebar without subtitle clutter or duplicate Notifications/Profile
        $this->assertStringContainsString('teacher-sidebar-nav', $html);
        $this->assertStringNotContainsString('Teacher workspace', $html);
        preg_match('/<nav class="sidebar-nav teacher-sidebar-nav[^"]*".*?<\/nav>/s', $html, $sidebarMatches);
        $sidebarHtml = $sidebarMatches[0] ?? '';
        $this->assertNotEmpty($sidebarHtml);
        $this->assertStringNotContainsString('teacher-nav-divider', $sidebarHtml);
        $this->assertStringNotContainsString('teacher-nav-description', $sidebarHtml);
        $this->assertStringNotContainsString('My Profile', $sidebarHtml);
        $this->assertStringNotContainsString('Take Attendance', $sidebarHtml);
        $this->assertStringNotContainsString('Student Roster', $sidebarHtml);
        $this->assertStringNotContainsString('Student Record', $sidebarHtml);

        // Neither the desktop nor the phone account menu lists Student Record or Manage devices.
        $this->assertSame(1, preg_match('/id="tfAccountPopover".*?Log out/s', $html, $menu));
        $this->assertSame(1, preg_match('/id="tfMobileAccountModal".*?Log out/s', $html, $phoneMenu));
        foreach ([$menu[0], $phoneMenu[0]] as $menuHtml) {
            $this->assertStringContainsString('Settings', $menuHtml);
            $this->assertStringNotContainsString('Student Record', $menuHtml);
            $this->assertStringNotContainsString('Manage devices', $menuHtml);
        }
        $this->assertStringNotContainsString('Absent Report', $sidebarHtml);
        $this->assertStringNotContainsString('Attendance Records', $sidebarHtml);
        $this->assertStringNotContainsString(route('teacher.attendance'), $sidebarHtml);
        $this->assertStringNotContainsString(route('teacher.absent'), $sidebarHtml);
        $this->assertStringNotContainsString(route('teacher.notifications'), $sidebarHtml);
        $this->assertStringContainsString(route('teacher.excuse.reviews'), $sidebarHtml);
        $this->assertStringContainsString('Excuses &amp; Corrections', $sidebarHtml);
        $this->assertStringNotContainsString(route('teacher.corrections'), $sidebarHtml);
        $this->assertStringNotContainsString(route('teacher.excuses'), $sidebarHtml);
        $this->assertStringNotContainsString('Correction Requests', $sidebarHtml);
        $this->assertStringNotContainsString('My Excuses', $sidebarHtml);
        $this->assertStringContainsString(route('teacher.classroom.index'), $sidebarHtml);

        // 5-slot Mobile Bottom Nav with center featured Live QR button
        $this->assertStringContainsString('mbn-item-featured', $html);
        $this->assertStringContainsString('tf-bn-fab', $html);
        $this->assertStringContainsString(route('teacher.classroom.index', ['task' => 'attendance']), $html);

        // Focused Faculty Hero Command Bar + Two-Column Schedule & Excuse Submissions Workspace
        $this->assertStringContainsString('tf-hero', $html);
        $this->assertStringContainsString('tf-dash-grid', $html);
        $this->assertStringContainsString('tf-schedule-list', $html);
        $this->assertStringContainsString('tf-stage-foot', $html);
        $this->assertStringContainsString('Prof. Clara Mendoza', $html);
        $this->assertStringContainsString('FAC-2026-900', $html);
        $this->assertStringContainsString('CS301', $html);
        $this->assertStringNotContainsString('id="needsAttentionHeading"', $html);
        $this->assertStringNotContainsString('tf-attention-row', $html);
        $this->assertStringContainsString('tf-kpi-card-label">Needs Attention</span>', $html);

        // Preserved real-time Echo DOM hooks
        $this->assertStringContainsString('id="peerLiveNotice"', $html);
        $this->assertStringContainsString('id="peerLiveConnection"', $html);
        $this->assertStringContainsString('data-alert-key="peer-live-connection"', $html);
        $this->assertStringContainsString('data-alert-key="peer-live-attendance"', $html);
        $this->assertStringContainsString('aria-label="Dismiss live updates notice"', $html);
        $this->assertStringContainsString('aria-label="Dismiss live attendance notification"', $html);
        $this->assertStringContainsString('data-banner-message', $html);

        // Command palette points Live QR directly to attendance picker & includes Corrections
        $this->assertStringContainsString('window.__TF_COMMANDS__', $html);
        $this->assertStringContainsString('Correction Requests', $html);

        // Sidebar collapse toggle sits inside the sidebar header rather than inside topHeader
        preg_match('/<aside\b[^>]*\bid="sidebar"[^>]*>(.*?)<\/aside>/s', $html, $asideMatch);
        $this->assertStringContainsString('id="burgerBtn"', $asideMatch[1] ?? '');
        preg_match('/<header\b[^>]*\bid="topHeader"[^>]*>(.*?)<\/header>/s', $html, $headerMatch);
        $this->assertStringNotContainsString('id="burgerBtn"', $headerMatch[1] ?? '');

        // Zero mojibake
        $this->assertStringNotContainsString('â€”', $html);
        $this->assertStringNotContainsString('â€¢', $html);
        $this->assertStringNotContainsString('â‰¥', $html);
    }

    public function test_all_teacher_subpages_render_with_unified_design_system_and_clean_encoding(): void
    {
        $teacher = $this->createSyntheticUser('teacher');
        $student = $this->createSyntheticUser('student');

        $subject = Subject::create([
            'code' => 'CS402',
            'name' => 'Software Architecture',
            'year_level' => 1,
            'semester' => 1,
            'instructor_id' => $teacher->id,
            'section' => 'B',
        ]);
        $subject->enrolledStudents()->attach($student->id);

        Attendance::create([
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'date' => now()->toDateString(),
            'status' => 'Present',
            'excused' => false,
        ]);

        $routes = [
            route('teacher.classroom.index'),
            route('teacher.classroom.index', ['task' => 'attendance']),
            route('teacher.classroom.index', ['task' => 'records']),
            route('teacher.classroom.show', $subject->code),
            route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']),
            route('teacher.qr', $subject->code),
            route('teacher.absent'),
            route('teacher.excuse.reviews'),
            route('teacher.corrections'),
            route('teacher.students'),
            route('teacher.student', $student),
            route('teacher.subjects.create'),
            route('teacher.subjects.students', $subject->code),
            route('teacher.reports'),
            route('teacher.calendar'),
            route('teacher.notifications'),
            route('teacher.profile'),
            route('teacher.excuses'),
            route('teacher.excuses.create'),
        ];

        foreach ($routes as $url) {
            $response = $this->actingAs($teacher)->get($url);
            $this->assertSame(200, $response->getStatusCode(), "Expected HTTP 200 on {$url}");
            $html = $response->getContent();
            $this->assertStringContainsString('css/teacher-frontend.css', $html, "Missing teacher frontend CSS on {$url}");
            $this->assertStringContainsString('js/teacher-frontend.js', $html, "Missing teacher frontend JS on {$url}");
            $this->assertStringNotContainsString('â€”', $html, "Mojibake detected on {$url}");
            $this->assertStringNotContainsString('â€¢', $html, "Mojibake bullet detected on {$url}");
            $this->assertStringNotContainsString('â‰¥', $html, "Mojibake >= detected on {$url}");
        }

        $this->actingAs($teacher)->get(route('teacher.attendance'))
            ->assertRedirect(route('teacher.classroom.index', ['task' => 'records']));
    }

    public function test_student_portal_remains_unaffected_by_teacher_redesign(): void
    {
        $student = $this->createSyntheticUser('student');

        $response = $this->actingAs($student)->get(route('home'));
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('student-frontend.css', $html);
        $this->assertStringContainsString('student-frontend.js', $html);
        $this->assertStringContainsString('sf-topbar', $html);
        preg_match('/<aside\b[^>]*\bid="sidebar"[^>]*>(.*?)<\/aside>/s', $html, $asideMatch);
        $this->assertStringContainsString('id="burgerBtn"', $asideMatch[1] ?? '');
        $this->assertStringNotContainsString('sidebar-edge-toggle', $html);
        $this->assertStringNotContainsString('teacher-portal-master.css', $html);
        $this->assertStringNotContainsString('portal-unified-foundation.css', $html);
    }

    public function test_teacher_portal_hardening_dark_oxblood_only_mobile_hygiene_excused_math_and_gate(): void
    {
        $teacher = $this->createSyntheticUser('teacher', [
            'name' => 'Prof. Audit Hardening',
            'employee_id' => 'FAC-AUDIT-99',
        ]);
        $student = $this->createSyntheticUser('student', [
            'name' => 'Excused Math Student',
            'student_number' => '2026-EXC-01',
        ]);

        $subject = Subject::create([
            'code' => 'CS505',
            'name' => 'Systems Design',
            'year_level' => 3,
            'semester' => 1,
            'instructor_id' => $teacher->id,
            'section' => 'A',
        ]);
        $subject->enrolledStudents()->attach($student->id);

        // 1 Present + 1 Excused Absent = 100% non-penalized attendance rate
        Attendance::create([
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'date' => now()->subDay()->toDateString(),
            'status' => 'Present',
            'time_in' => '09:05:00',
            'excused' => false,
        ]);
        Attendance::create([
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'date' => now()->toDateString(),
            'status' => 'Absent',
            'excused' => true,
            'excuse_note' => 'Medical certificate verified',
        ]);

        // 1. Dashboard: Dark Oxblood only, role-aware install prompt, no gps-sampler, deferred JS, notif dropdown outside topbar, reusable confirm modal
        $dashHtml = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Light Porcelain', $dashHtml);
        $this->assertStringNotContainsString('Switch Light / Dark Theme', $dashHtml);
        $this->assertStringNotContainsString('Install Student App', $dashHtml);
        $this->assertStringContainsString('Install Teacher App', $dashHtml);
        $this->assertStringNotContainsString('js/gps-sampler.js', $dashHtml);
        $this->assertStringContainsString('id="tfConfirmModal"', $dashHtml);
        // Menu numbers are for open work only, never totals such as the number of classes.
        $this->assertStringNotContainsString('data-has-badge="true"', $dashHtml);
        $this->assertSame(1, substr_count($dashHtml, '<meta name="csrf-token"'));

        // Notification dropdown is mounted outside <header id="topHeader"> (escapes backdrop-filter fixed trap)
        preg_match('/<header\b[^>]*\bid="topHeader"[^>]*>(.*?)<\/header>/s', $dashHtml, $headerMatch);
        $this->assertStringNotContainsString('id="tfNotifDropdown"', $headerMatch[1] ?? '');
        $this->assertStringContainsString('id="tfNotifDropdown"', $dashHtml);

        // 2. Excused attendance math counts excused absences fairly (100%, not 50%) in Classroom Roster, Student Directory, and Student Detail
        $classroomHtml = $this->actingAs($teacher)->get(route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'roster']))->assertOk()->getContent();
        $this->assertStringContainsString('<strong>100%</strong>', $classroomHtml);

        $studentsHtml = $this->actingAs($teacher)->get(route('teacher.students'))->assertOk()->getContent();
        $this->assertStringContainsString('100%', $studentsHtml);
        $this->assertStringContainsString('data-label="Attendance Rate"', $studentsHtml);

        $detailHtml = $this->actingAs($teacher)->get(route('teacher.student', $student))->assertOk()->getContent();
        $this->assertStringContainsString('100%', $detailHtml);
        $this->assertStringContainsString('data-label="Time In"', $detailHtml);
        $this->assertStringContainsString('9:05 AM', $detailHtml);
        $this->assertStringNotContainsString("confirm('Delete this note?')", $detailHtml);

        // 3. QR Studio loads gps-sampler.js, uses safe global toast (no innerHTML XSS toast), and keeps geofencing silent without clutter cards
        $qrHtml = $this->actingAs($teacher)->get(route('teacher.qr', $subject->code))->assertOk()->getContent();
        $this->assertStringContainsString('js/gps-sampler.js', $qrHtml);
        $this->assertStringNotContainsString('id="headerGeofenceBadge"', $qrHtml);
        $this->assertStringNotContainsString('id="locationStatus"', $qrHtml);
        $this->assertStringContainsString('resolveSessionGeofence', $qrHtml);
        $this->assertStringNotContainsString('toast.innerHTML = `<span style="font-size:1.1rem;">${icon}</span><span>${message}</span>`', $qrHtml);
        $this->assertStringNotContainsString("confirm('Replace the current QR", $qrHtml);

        // 4. Profile Settings: no Light Porcelain theme picker, compact sidebar hidden on mobile
        $profileHtml = $this->actingAs($teacher)->get(route('teacher.profile'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Light Porcelain', $profileHtml);
        $this->assertStringNotContainsString('setTeacherTheme', $profileHtml);
        $this->assertStringContainsString('ts-pref-tile tf-desktop-only', $profileHtml);

        // 5. Force-password-change gate renders distraction-free Teacher card without sidebar/bottom nav
        $this->flushSession();
        $gatedTeacher = $this->createSyntheticUser('teacher');
        $gatedTeacher->forceFill(['must_change_password' => true])->save();
        $gateHtml = $this->actingAs($gatedTeacher)->get(route('password.change.form'))->assertOk()->getContent();
        $this->assertStringContainsString('tf-gate-mode', $gateHtml);
        $this->assertStringContainsString('data-tf-toggle-pw="password"', $gateHtml);
        $this->assertStringNotContainsString('id="mobileBottomNav"', $gateHtml);
        $this->assertStringNotContainsString('id="sidebar"', $gateHtml);

        // 6. CSS tokens, WCAG AA muted contrast, mobile stacked cards, safe-areas, reduced-motion, touch targets, and dead assets removed
        $teacherCss = file_get_contents(public_path('css/teacher-frontend.css'));
        $this->assertIsString($teacherCss);
        $this->assertStringNotContainsString('[data-teacher-theme="light"]', $teacherCss);
        $this->assertStringContainsString('--tf-text-muted: var(--oc-text-muted, #A39698);', $teacherCss);
        $this->assertStringContainsString('safe-area-inset-top', $teacherCss);
        $this->assertStringContainsString('safe-area-inset-bottom', $teacherCss);
        $this->assertStringContainsString('pointer: coarse', $teacherCss);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $teacherCss);
        $this->assertStringContainsString('body.tf-body.keyboard-open .tf-bottom-nav', $teacherCss);
        $this->assertStringContainsString(':has(td[data-label])', $teacherCss);

        $this->assertFileDoesNotExist(public_path('css/teacher-portal-master.css'));
        $this->assertFileDoesNotExist(public_path('css/teacher-portal-redesign.css'));
        $this->assertFileDoesNotExist(public_path('css/teacher-simple.css'));
        $this->assertFileDoesNotExist(resource_path('views/teacher/excuse-reviews.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/teacher/absent-report.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/teacher/subjects/index.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/teacher/my_excuses/index.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/partials/teacher-page-header.blade.php'));
    }

    public function test_teacher_my_classes_desktop_workspace_renders_kpis_filters_grid_and_table(): void
    {
        $teacher = $this->createSyntheticUser('teacher');
        $student = $this->createSyntheticUser('student', ['year_level' => '2', 'semester' => '1']);

        $todayName = now('Asia/Manila')->format('l');

        $subjectToday = Subject::create([
            'code' => 'CS201',
            'name' => 'Data Structures & Algorithms',
            'year_level' => 2,
            'semester' => 1,
            'instructor_id' => $teacher->id,
            'section' => 'A',
        ]);
        $subjectToday->enrolledStudents()->attach($student->id);

        Schedule::create([
            'subject_id' => $subjectToday->id,
            'day' => $todayName,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'room' => 'Lab 204',
        ]);

        $subjectOther = Subject::create([
            'code' => 'CS302',
            'name' => 'Operating Systems',
            'year_level' => 3,
            'semester' => 2,
            'instructor_id' => $teacher->id,
            'section' => 'B',
        ]);

        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subjectToday->id,
            'subject_code' => $subjectToday->code,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'excused' => false,
        ]);

        $html = $this->actingAs($teacher)->get(route('teacher.classroom.index'))->assertOk()->getContent();

        // Executive header, 4-card KPI strip, unified filter/search/sort/layout bar, 3-col grid & desktop table
        $this->assertStringContainsString('id="teacherMyClassesRoot"', $html);
        $this->assertStringContainsString('tf-mc-kpi-strip', $html);
        $this->assertStringContainsString('tf-mc-toolbar-card', $html);
        $this->assertStringContainsString('id="classesGrid"', $html);
        $this->assertStringContainsString('id="classesTablePanel"', $html);
        $this->assertStringContainsString('id="mcViewGridBtn"', $html);
        $this->assertStringContainsString('id="mcViewTableBtn"', $html);
        $this->assertStringContainsString('data-mc-menu-btn', $html);
        $this->assertStringContainsString('tf-mc-btn-claret', $html);
        $this->assertStringNotContainsString('tf-class-disclosure', $html);

        // Computed metrics and smart-sorted subject content
        $this->assertStringContainsString('CS201', $html);
        $this->assertStringContainsString('CS302', $html);
        $this->assertStringContainsString('Lab 204', $html);
        $this->assertStringContainsString('100%', $html);
        $this->assertLessThan(strpos($html, 'Operating Systems'), strpos($html, 'Data Structures &amp; Algorithms'));
    }
}
