<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\Holiday;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UnifiedCalendarUiTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => ucfirst($role).' Calendar User',
            'student_number' => $role === 'student' ? '2026-CAL-'.random_int(100, 999) : null,
            'employee_id' => $role === 'teacher' ? 'FAC-CAL-'.random_int(100, 999) : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '4',
            'semester' => '2',
            'email' => $role.'.cal.'.uniqid().'@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => true,
            'must_change_password' => false,
        ], $overrides));
    }

    public function test_student_calendar_renders_monthly_pulse_and_ssr_events(): void
    {
        $teacher = $this->createUser('teacher');
        $student = $this->createUser('student');

        $subject = Subject::create([
            'code' => 'CAL401',
            'name' => 'Software Architecture',
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
            'course' => 'BSCS',
            'year_level' => '4',
            'semester' => '2',
            'section' => '4-1',
            'room' => 'Room 402',
        ]);

        Attendance::create([
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'date' => now()->toDateString(),
            'time_in' => '08:30:00',
            'status' => 'Present',
        ]);

        $response = $this->actingAs($student)->get(route('student.calendar'))->assertOk();
        $response->assertViewHas('initialCalendarEvents');
        $html = $response->getContent();

        $this->assertStringContainsString('id="scalPulseRate"', $html);
        $this->assertStringContainsString('id="scalTodayBtn"', $html);
        $this->assertStringContainsString('id="sdUpcomingWrap"', $html);
        $this->assertStringContainsString('id="scalTabCalendar"', $html);
        $this->assertStringContainsString('data-cal-workspace-tabs', $html);
        $this->assertStringContainsString('data-initial-tab="calendar"', $html);
        $this->assertStringContainsString('tabindex="0"', $html);
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertStringContainsString('js/student-calendar-tabs.js', $html);
        $this->assertStringContainsString('aria-current="date"', $html);
        $this->assertStringContainsString('class="scal-today-tag"', $html);
    }

    public function test_student_calendar_record_filters_focus_the_records_tab_on_load(): void
    {
        $student = $this->createUser('student');

        $response = $this->actingAs($student)
            ->get(route('student.calendar', ['status' => 'Late']))
            ->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-initial-tab="records"', $html);
        $this->assertMatchesRegularExpression('/id="scalTabRecords"[^>]*aria-selected="true"[^>]*tabindex="0"/s', $html);
        $this->assertMatchesRegularExpression('/id="scalTabCalendar"[^>]*aria-selected="false"[^>]*tabindex="-1"/s', $html);
    }

    public function test_teacher_calendar_renders_native_oxblood_workspace_without_fullcalendar_cdn(): void
    {
        $teacher = $this->createUser('teacher');
        $subject = Subject::create([
            'code' => 'CAL402',
            'name' => 'Distributed Systems',
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
            'course' => 'BSCS',
            'year_level' => '4',
            'semester' => '2',
            'section' => '4-1',
            'room' => 'Room 405',
        ]);

        Event::create([
            'name' => 'Midterm Oral Defense',
            'description' => 'Oral architecture review.',
            'date' => now()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'type' => 'exam',
            'status' => 'scheduled',
            'location' => 'AVR 1',
            'class_id' => $subject->id,
            'organizer_id' => $teacher->id,
            'created_by' => $teacher->id,
        ]);

        $response = $this->actingAs($teacher)->get(route('teacher.calendar'))->assertOk();
        $response->assertViewHas('initialCalendarEvents');
        $html = $response->getContent();

        $this->assertStringContainsString('id="tfCalendarApp"', $html);
        $this->assertStringContainsString('id="tfCalGrid"', $html);
        $this->assertStringContainsString('role="group" aria-label="Filter calendar by event type"', $html);
        $this->assertStringContainsString('aria-pressed="true"', $html);
        $this->assertStringContainsString('max-width: 359.98px', $html);
        $this->assertStringContainsString('id="tfRescheduleModal"', $html);
        $this->assertStringContainsString('Midterm Oral Defense', $html);
        $this->assertStringContainsString('css/attendance-calendar.css', $html);
        $this->assertStringContainsString('tf-cal-today-tag', $html);
        $this->assertStringContainsString('tf-cal-dot is-today', $html);
        $this->assertStringNotContainsString('tf-cal-kbd-hint', $html);
        $this->assertStringNotContainsString('tfCalTodayBtn', $html, 'One Today button is enough.');
        $this->assertStringNotContainsString('fullcalendar', strtolower($html));
    }

    public function test_parent_calendar_with_linked_child_renders_pulse_ssr_events_and_valid_excuse_link(): void
    {
        $teacher = $this->createUser('teacher');
        $student = $this->createUser('student');
        $parent = $this->createUser('parent');
        $parent->children()->attach($student->id);

        Holiday::create([
            'date' => now()->startOfMonth()->toDateString(),
            'name' => 'Institutional Wellness Day',
            'description' => 'No scheduled classes.',
            'type' => 'school',
            'is_active' => true,
            'created_by' => $teacher->id,
        ]);

        $response = $this->actingAs($parent)->get(route('parent.calendar'))->assertOk();
        $response->assertViewHas('initialCalendarEvents');
        $html = $response->getContent();

        $this->assertStringContainsString('id="pfPulseRate"', $html);
        $this->assertStringContainsString('id="pfUpcomingWrap"', $html);
        $this->assertStringContainsString(route('parent.excuses.create_general'), $html);
        $this->assertStringContainsString('Institutional Wellness Day', $html);
        $this->assertStringContainsString('aria-current="date"', $html);
        $this->assertStringContainsString('class="scal-today-tag"', $html);
    }
}
