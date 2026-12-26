<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Services\SubjectScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class FormAndHistoryUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_class_day_buttons_show_the_saved_days_and_send_them_unchanged(): void
    {
        $html = Blade::render('<x-day-picker id="d" value="TTH" />');

        $this->assertStringContainsString('name="days" id="d" value="TTH"', $html);
        $this->assertSame(6, substr_count($html, 'type="checkbox"'));
        $this->assertMatchesRegularExpression('/value="T" aria-label="Tuesday"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/value="TH" aria-label="Thursday"\s+checked/', $html);
        $this->assertSame(2, substr_count($html, ' checked'));

        $locked = Blade::render('<x-day-picker id="d" value="M" :disabled="true" />');
        $this->assertMatchesRegularExpression('/<fieldset[^>]*\sdisabled/', $locked);
    }

    public function test_days_joined_by_commas_keep_tuesday_and_sunday_apart(): void
    {
        $subject = Subject::create(['code' => 'DAY101', 'name' => 'Days', 'year_level' => '1', 'semester' => '1']);

        SubjectScheduleService::replace($subject, 'T,U', '08:00', '09:00');

        $this->assertSame(['Tuesday', 'Sunday'], $subject->schedules()->orderBy('id')->pluck('day')->all());
        $this->assertSame(7, substr_count(Blade::render('<x-day-picker id="d" value="T,U" />'), 'type="checkbox"'));
    }

    public function test_the_scanner_offers_a_real_button_when_location_is_blocked(): void
    {
        $scanner = File::get(resource_path('views/partials/student-scanner-modal.blade.php'));

        $this->assertSame(2, substr_count($scanner, 'data-action="allow-location"'));
        $this->assertStringContainsString("case 'allow-location': requestLocationAccess()", $scanner);
        $this->assertStringNotContainsString('Enable location permission to check in', $scanner);
    }

    public function test_student_histories_start_with_ten_rows(): void
    {
        foreach (['admin/student', 'teacher/student-detail'] as $view) {
            $html = File::get(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString('history-table', $html);
            $this->assertStringContainsString('data-show-more="attendanceHistoryRows"', $html);
            $this->assertStringContainsString('>= 10) hidden', $html);
        }
    }

    public function test_an_unknown_address_leads_back_into_the_app(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('Return to App')->assertDontSee('>Sign In<', false);
    }

    public function test_excuse_forms_show_missed_fields_in_the_page(): void
    {
        foreach (['excuses/create', 'excuses/create_general', 'parent/excuse-form', 'parent/excuse-form-general', 'teacher/my_excuses/create'] as $view) {
            $this->assertStringContainsString('data-inline-errors', File::get(resource_path("views/{$view}.blade.php")), $view);
        }
    }
}
