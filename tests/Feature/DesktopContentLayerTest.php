<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DesktopContentLayerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_layer_never_sets_a_colour_and_leaves_phones_alone(): void
    {
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(public_path('css/desktop-content.css')));

        // Each role keeps its own palette, so only layout, size and type belong here.
        $this->assertDoesNotMatchRegularExpression('/(rgba?|hsla?|color-mix)\(/i', $css);
        $this->assertDoesNotMatchRegularExpression(
            '/[{;]\s*(color|background[a-z-]*|fill|stroke|box-shadow|border(-(top|right|bottom|left))?(-color)?|opacity|filter)\s*:/i',
            $css
        );

        preg_match_all('/@media[^{]*/', $css, $queries);
        $this->assertNotEmpty($queries[0]);
        foreach ($queries[0] as $query) {
            $this->assertMatchesRegularExpression('/^@media screen and \(min-width: (\d+)px\)/', $query);
            preg_match('/min-width: (\d+)px/', $query, $width);
            $this->assertGreaterThanOrEqual(768, (int) $width[1]);
        }
    }

    public function test_it_loads_after_the_page_styles_and_only_when_signed_in(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('css/desktop-content.css');

        $parent = User::forceCreate([
            'name' => 'Layout Parent', 'email' => 'layout.parent@example.test',
            'password' => bcrypt('password'), 'role' => 'parent', 'is_active' => true,
        ]);

        $html = $this->actingAs($parent)->get(route('parent.link.form'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'css/desktop-content.css'));
        $this->assertGreaterThan(strpos($html, 'css/portal-sidebar.css'), strpos($html, 'css/desktop-content.css'));
    }
}
