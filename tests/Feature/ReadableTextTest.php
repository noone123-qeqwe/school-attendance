<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ReadableTextTest extends TestCase
{
    /** Pixel sizes ignore the text size a person picks in their browser. */
    public function test_text_sizes_follow_the_browser_setting_and_stay_readable(): void
    {
        $problems = [];
        foreach (File::glob(public_path('css/*.css')) as $path) {
            if (str_ends_with($path, '.min.css')) {
                continue;
            }
            $css = preg_replace('#/\*.*?\*/#s', '', File::get($path));
            preg_match_all('/(?<![\w-])font-size\s*:\s*([\d.]+)(px|rem)\b/', $css, $sizes, PREG_SET_ORDER);
            foreach ($sizes as [$rule, $size, $unit]) {
                $size = (float) $size;
                if ($size > 0 && ($unit === 'px' || $size < 0.75)) {
                    $problems[] = basename($path).' '.$rule;
                }
            }
        }

        $this->assertSame([], $problems, 'Use rem for text, 0.75rem (12px) or more.');
    }

    public function test_next_class_countdown_shows_seconds_only_in_the_last_hour(): void
    {
        $view = File::get(resource_path('views/home.blade.php'));

        $this->assertStringContainsString("if (days === 0) parts.push(mins + 'm');", $view);
        $this->assertStringContainsString("if (days === 0 && hours === 0) parts.push(String(secs)", $view);
    }

    public function test_admin_dashboard_has_one_main_heading(): void
    {
        $this->assertSame(1, substr_count(File::get(resource_path('views/admin/dashboard.blade.php')), '<h1'));
    }
}
