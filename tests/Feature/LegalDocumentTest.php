<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegalDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_switch_documents_and_return_to_sign_in(): void
    {
        foreach (['privacy' => 12, 'terms' => 13] as $route => $sections) {
            $response = $this->get(route($route))->assertOk()
                ->assertSee('class="legal-masthead"', false)
                ->assertSee('css/legal.css')
                ->assertSee('js/legal-document.js')
                ->assertSee(route($route === 'privacy' ? 'terms' : 'privacy'))
                ->assertSee(route('login'));
            $this->assertMatchesRegularExpression(
                '~href="'.preg_quote(route($route), '~').'"\s+aria-current="page"~',
                $response->getContent()
            );
            $this->assertSame($sections, substr_count($response->getContent(), 'class="policy-section"'));
        }
    }

    public function test_custom_content_replaces_default_sections_and_preserves_version(): void
    {
        app(PolicyService::class)->updatePrivacyPolicy('<h2>Record access</h2><p>Custom notice</p>', '2.3', '2026-02-01');
        $this->get(route('privacy'))->assertOk()
            ->assertSee('Record access')->assertSee('Custom notice')
            ->assertSee('2.3')->assertSee('February 1, 2026')
            ->assertDontSee('href="#introduction"', false);
    }

    public function test_signed_in_students_keep_their_portal_navigation(): void
    {
        $student = User::forceCreate([
            'name' => 'Test Student', 'role' => 'student', 'student_number' => '2026-L-1',
            'email' => 'legal@example.test', 'password' => bcrypt('example'),
            'course' => 'BSCS', 'year_level' => '1', 'semester' => '1', 'is_active' => true,
        ]);
        foreach (['terms', 'privacy'] as $route) {
            $this->actingAs($student)->get(route($route))->assertOk()
                ->assertSee('css/student-frontend.css')->assertSee('css/legal.css')
                ->assertSee('Return to portal')->assertDontSee('class="legal-masthead"', false);
        }
    }
}
