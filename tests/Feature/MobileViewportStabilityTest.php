<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileViewportStabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_android_native_wrapper_and_pwa_enforce_transparent_edge_to_edge_system_bars(): void
    {
        $mainActivity = file_get_contents(base_path('apps/android_app/app/src/main/java/com/school/attendance/MainActivity.java'));
        $this->assertIsString($mainActivity);

        $this->assertStringContainsString('WindowCompat.setDecorFitsSystemWindows(window, false)', $mainActivity);
        $this->assertStringContainsString('window.setStatusBarColor(Color.TRANSPARENT)', $mainActivity);
        $this->assertStringContainsString('window.setNavigationBarColor(Color.TRANSPARENT)', $mainActivity);
        $this->assertStringContainsString('window.setNavigationBarDividerColor(Color.TRANSPARENT)', $mainActivity);
        $this->assertStringContainsString('setStatusBarContrastEnforced(false)', $mainActivity);
        $this->assertStringContainsString('setNavigationBarContrastEnforced(false)', $mainActivity);
        $this->assertSame(1, substr_count($mainActivity, 'configureEdgeToEdge();'));
        $this->assertStringNotContainsString('scheduleTransparentSystemBars()', $mainActivity);
        $this->assertSame(1, substr_count($mainActivity, 'controller.show(WindowInsetsCompat.Type.systemBars());'));
        $this->assertStringContainsString('isDockedKeyboardVisible()', $mainActivity);
        $this->assertStringNotContainsString('controller.hide(WindowInsetsCompat.Type.systemBars())', $mainActivity);
        $this->assertStringNotContainsString('SYSTEM_UI_FLAG_IMMERSIVE_STICKY', $mainActivity);
        $this->assertStringContainsString('WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout()', $mainActivity);
        $this->assertStringContainsString('lp.setFitInsetsTypes(0)', $mainActivity);
        $this->assertStringContainsString('ViewCompat.setOnApplyWindowInsetsListener(root,', $mainActivity);
        $this->assertStringNotContainsString('ViewCompat.setOnApplyWindowInsetsListener(decor,', $mainActivity);
        $this->assertStringContainsString('seedInitialSystemSafeInsets', $mainActivity);
        $this->assertStringContainsString('hasAuthoritativeInsets', $mainActivity);
        $this->assertStringContainsString('onConfigurationChanged', $mainActivity);
        $this->assertStringContainsString('minKeyboardDeltaPx', $mainActivity);
        $this->assertStringContainsString('BEHAVIOR_DEFAULT', $mainActivity);
        $this->assertStringNotContainsString('BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE', $mainActivity);
        $this->assertStringContainsString('firstAuthoritative', $mainActivity);
        $this->assertStringContainsString('SYSTEM_UI_FLAG_LAYOUT_STABLE', $mainActivity);
        $this->assertStringContainsString('return WindowInsetsCompat.CONSUMED;', $mainActivity);
        $this->assertStringContainsString('getInsetsIgnoringVisibility(WindowInsetsCompat.Type.navigationBars())', $mainActivity);
        $this->assertStringContainsString('insets.isVisible(ime) && imeBottom > (navBottom + minKeyboardDeltaPx)', $mainActivity);
        $this->assertStringContainsString('root.setPadding(0, 0, 0, keyboard)', $mainActivity);
        $this->assertStringContainsString('pushSafeAreaInsetsToWebView()', $mainActivity);
        $this->assertStringContainsString('refreshAfterResume()', $mainActivity);
        $this->assertStringContainsString('getStaticSafeAreaInsets', $mainActivity);
        $this->assertStringContainsString('getStableViewportHeight', $mainActivity);
        $this->assertStringContainsString('getCurrentWindowMetrics().getBounds().height()', $mainActivity);
        $this->assertStringContainsString('getDefaultDisplay().getRealSize(displaySize)', $mainActivity);
        $this->assertStringNotContainsString('viewportHeightPx', $mainActivity);
        $this->assertStringNotContainsString('decor.addOnLayoutChangeListener', $mainActivity);
        $this->assertStringNotContainsString('Math.max(imeHeight, navHeight)', $mainActivity);

        $manifest = file_get_contents(base_path('apps/android_app/app/src/main/AndroidManifest.xml'));
        $this->assertIsString($manifest);
        $this->assertStringContainsString('android:windowSoftInputMode="adjustNothing"', $manifest);

        $baseTheme = file_get_contents(base_path('apps/android_app/app/src/main/res/values/themes.xml'));
        $this->assertIsString($baseTheme);
        $this->assertStringContainsString('<item name="android:windowFullscreen">false</item>', $baseTheme);
        $this->assertStringContainsString('<item name="android:windowTranslucentStatus">false</item>', $baseTheme);
        $this->assertStringContainsString('<item name="android:windowTranslucentNavigation">false</item>', $baseTheme);
        $this->assertStringContainsString('<item name="android:statusBarColor">@android:color/transparent</item>', $baseTheme);
        $this->assertStringContainsString('<item name="android:navigationBarColor">@android:color/transparent</item>', $baseTheme);
        $this->assertStringContainsString('<item name="android:windowLightStatusBar">false</item>', $baseTheme);

        $v27Theme = file_get_contents(base_path('apps/android_app/app/src/main/res/values-v27/themes.xml'));
        $this->assertIsString($v27Theme);
        $this->assertStringContainsString('<item name="android:windowLightNavigationBar">false</item>', $v27Theme);

        $v28Theme = file_get_contents(base_path('apps/android_app/app/src/main/res/values-v28/themes.xml'));
        $this->assertIsString($v28Theme);
        $this->assertStringContainsString('<item name="android:navigationBarDividerColor">@android:color/transparent</item>', $v28Theme);

        $v29Theme = file_get_contents(base_path('apps/android_app/app/src/main/res/values-v29/themes.xml'));
        $this->assertIsString($v29Theme);
        $this->assertStringContainsString('<item name="android:enforceStatusBarContrast">false</item>', $v29Theme);
        $this->assertStringContainsString('<item name="android:enforceNavigationBarContrast">false</item>', $v29Theme);
        $this->assertStringContainsString('<item name="android:navigationBarDividerColor">@android:color/transparent</item>', $v29Theme);

        $v30Theme = file_get_contents(base_path('apps/android_app/app/src/main/res/values-v30/themes.xml'));
        $this->assertIsString($v30Theme);
        $this->assertStringContainsString('<item name="android:windowLayoutInDisplayCutoutMode">always</item>', $v30Theme);
        $this->assertStringContainsString('<item name="android:enforceStatusBarContrast">false</item>', $v30Theme);
        $this->assertStringContainsString('<item name="android:enforceNavigationBarContrast">false</item>', $v30Theme);
        $this->assertStringContainsString('<item name="android:navigationBarDividerColor">@android:color/transparent</item>', $v30Theme);

        $webManifest = json_decode((string) file_get_contents(public_path('manifest.json')), true);
        $this->assertIsArray($webManifest);
        $this->assertSame('standalone', $webManifest['display'] ?? null);
        $this->assertSame('standalone', $webManifest['display_override'][0] ?? null);
        $this->assertSame('any', $webManifest['orientation'] ?? null);
    }

    public function test_login_has_one_stable_layout_inside_the_keyboard_scroll_area(): void
    {
        $page = new \DOMDocument();
        $page->loadHTML($this->get(route('login'))->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($page);
        $layout = '//body/div[@class="login-layout"]';
        $this->assertSame(1, $xpath->query($layout)->length);
        foreach (['header', 'main', 'footer'] as $tag) {
            $this->assertSame(1, $xpath->query($layout.'/'.$tag)->length);
        }

        $css = file_get_contents(public_path('css/auth-login.css'));
        $this->assertMatchesRegularExpression('/html\.oc-vh-locked \.login-layout\s*\{[^}]*height: var\(--oc-stable-h\)/', $css);
    }

    public function test_auth_pages_and_global_shells_use_three_zone_fixed_mobile_app_shell(): void
    {
        foreach ([route('login'), route('register'), '/forgot-password'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('viewport-fit=cover', $html);
            $this->assertStringContainsString('name="apple-mobile-web-app-status-bar-style" content="black-translucent"', $html);
            $this->assertStringContainsString('name="color-scheme" content="dark"', $html);
            $this->assertStringContainsString('js/viewport-lock.js', $html);
            $this->assertStringContainsString('oc-scroll-page', $html);
            $this->assertStringNotContainsString('function syncViewportState()', $html);
            $this->assertStringNotContainsString("docEl.style.removeProperty(prop)", $html);
            $this->assertStringNotContainsString('interactive-widget=resizes-content', $html);
        }

        foreach ([
            'resources/views/layouts/biometric-flow.blade.php',
            'resources/views/parent/guest-excuse.blade.php',
            'resources/views/parent/guest-excuse-result.blade.php',
        ] as $standaloneView) {
            $viewContent = file_get_contents(base_path($standaloneView));
            $this->assertIsString($viewContent);
            $this->assertStringContainsString('viewport-fit=cover', $viewContent, "{$standaloneView} must set viewport-fit=cover");
            $this->assertStringContainsString('apple-mobile-web-app-status-bar-style" content="black-translucent"', $viewContent, "{$standaloneView} must enable translucent iOS status bar");
        }

        $tokensCss = file_get_contents(public_path('css/osmena-tokens.css'));
        $this->assertIsString($tokensCss);
        $this->assertStringContainsString('--oc-sat-static', $tokensCss);
        $this->assertStringContainsString('--oc-keyboard-inset', $tokensCss);
        $this->assertStringContainsString('--oc-stable-h: 100svh;', $tokensCss);
        $this->assertStringContainsString('--oc-bg-h: 100lvh;', $tokensCss);
        $this->assertStringContainsString('height: var(--oc-stable-h, 100svh);', $tokensCss);
        $this->assertStringContainsString('--oc-topbar: rgba(14, 7, 9, 0.72);', $tokensCss);
        $this->assertStringContainsString('--oc-bottomnav: rgba(19, 9, 12, 0.76);', $tokensCss);
        $this->assertStringContainsString('--oc-bar-blur:', $tokensCss);

        $this->assertStringContainsString('html.oc-mobile-shell.oc-vh-locked:not(.oc-kb-open) > body', $tokensCss);
        $sharedCss = file_get_contents(public_path('css/pwa-ui.css'));
        $this->assertStringContainsString('html.oc-vh-locked.oc-scroll-page > body', $sharedCss);
        $this->assertStringContainsString('height: var(--oc-usable-h,', $sharedCss);
        $this->assertStringContainsString('.oc-sys-nav-scrim', $sharedCss);
        $this->assertMatchesRegularExpression(
            '/html:is\(\.oc-edge-to-edge, \.oc-vh-locked\)\.oc-has-sab:not\(\.oc-kb-open\)[^{]*\.oc-sys-nav-scrim\s*\{[^}]*background:\s*rgba\(0, 0, 0, 0\.10\);[^}]*backdrop-filter:\s*none;/s',
            $sharedCss
        );
        $this->assertStringContainsString('.oc-sys-nav-ripple', $sharedCss);
        $this->assertStringContainsString('.oc-sys-status-scrim', $sharedCss);
        $this->assertStringContainsString('.oc-transient-bars', $sharedCss);
        $this->assertStringContainsString('prefers-reduced-motion', $sharedCss);

        $loginCss = file_get_contents(public_path('css/auth-login.css'));
        $this->assertIsString($loginCss);
        $this->assertStringContainsString('position: fixed;', $loginCss);
        $this->assertStringContainsString('inset: 0;', $loginCss);
        $this->assertStringContainsString('var(--oc-bg-h, 100lvh)', $loginCss);
        $this->assertStringContainsString('var(--oc-stable-h)', $loginCss);
        $this->assertStringContainsString('@container login', $loginCss);
        $this->assertStringContainsString('html.oc-short-vh .glass-card-inner', $loginCss);
        $this->assertStringNotContainsString('@media (max-height: 760px) and (max-width: 600px)', $loginCss);
        $this->assertStringNotContainsString('background: #10090C;', $loginCss);
        $this->assertMatchesRegularExpression('/\.login-footer\s*\{[^}]*background:\s*transparent;/s', $loginCss);

        $sidebarCss = file_get_contents(public_path('css/portal-sidebar.css'));
        $this->assertIsString($sidebarCss);
        $this->assertStringContainsString('html:is(.oc-native-app, .oc-edge-to-edge)', $sidebarCss);

        // Mobile login scrolls with the keyboard. Other shells retain stable heights.
        foreach (glob(public_path('css/*.css')) ?: [] as $stylesheetPath) {
            $cssContent = file_get_contents($stylesheetPath);
            $this->assertIsString($cssContent);
            if (basename($stylesheetPath) === 'auth-login.css') {
                $this->assertMatchesRegularExpression(
                    '/html\.login-page[^{}]*\{[^}]*height:\s*auto;[^}]*min-height:\s*var\(--oc-stable-h,\s*100svh\);[^}]*overflow-y:\s*auto;/s',
                    $cssContent
                );
                $this->assertMatchesRegularExpression('/html\.login-page \.login-footer\s*\{[^}]*position:\s*static;/s', $cssContent);
                continue;
            }
            $this->assertStringNotContainsString('100dvh', $cssContent, basename($stylesheetPath) . ' must not use dynamic 100dvh');
        }

        foreach ([
            'css/student-frontend.css',
            'css/teacher-frontend.css',
            'css/admin-frontend.css',
            'css/parent-frontend.css',
            'css/auth-register.css',
            'css/biometric-flow.css',
        ] as $cssFile) {
            $css = file_get_contents(public_path($cssFile));
            $this->assertIsString($css, "Missing stylesheet {$cssFile}");
            $this->assertStringContainsString('var(--oc-stable-h, 100lvh)', $css, "{$cssFile} must preserve stable viewport fallback");
        }
        $recoveryCss = file_get_contents(public_path('css/auth-recovery.css'));
        $this->assertIsString($recoveryCss);
        $this->assertStringContainsString('var(--oc-bg-h, 100lvh)', $recoveryCss);

        // All 4 portals must use the 3-zone fixed mobile shell (header + scrollable main + bottom nav)
        // and must NEVER push bottom nav off-screen via `top: calc(var(--oc-stable-h, 100lvh) - ...)`.
        foreach ([
            'css/student-frontend.css' => ['.sf-bottom-nav', 'body.sf-body:not(.sf-scanner-mode)'],
            'css/teacher-frontend.css' => ['.tf-bottom-nav', 'body.tf-body'],
            'css/admin-frontend.css' => ['.af-bottom-nav', 'body.af-body'],
            'css/parent-frontend.css' => ['.pf-bottom-nav', 'body.pf-body'],
        ] as $cssFile => [$bottomNavSelector, $bodySelector]) {
            $css = file_get_contents(public_path($cssFile));
            $this->assertIsString($css);
            $this->assertStringContainsString('3-Zone Native-Style Mobile Application Shell', $css, "{$cssFile} missing 3-zone mobile shell");
            $this->assertStringContainsString('overscroll-behavior-y: contain;', $css, "{$cssFile} must contain scroll inside main content");
            $this->assertStringContainsString('var(--oc-keyboard-inset, 0px)', $css, "{$cssFile} must reserve keyboard clearance");
            $this->assertStringContainsString($bodySelector, $css);
            $script = file_get_contents(public_path('js/'.basename($cssFile, '.css').'.js'));
            $this->assertStringNotContainsString('visualViewport', $script, "Use the shared keyboard state in {$cssFile}");
            $this->assertStringNotContainsString(
                "html.oc-vh-locked {$bottomNavSelector} {",
                $css,
                "{$cssFile} must not top-offset bottom nav against 100lvh (which pushes it off-screen when system bars show)"
            );
        }

        $teacherCss = file_get_contents(public_path('css/teacher-frontend.css'));
        $parentCss = file_get_contents(public_path('css/parent-frontend.css'));
        $this->assertDoesNotMatchRegularExpression('/\.tf-topbar\s*\{\s*padding:\s*0\s+16px;/', $teacherCss);
        $this->assertDoesNotMatchRegularExpression('/\.pf-topbar\s*\{\s*padding:\s*0\s+14px;/', $parentCss);
        $this->assertStringContainsString(
            '.tf-topbar { padding: var(--sat, env(safe-area-inset-top, 0px)) max(16px, var(--sar, env(safe-area-inset-right, 0px))) 0 max(16px, var(--sal, env(safe-area-inset-left, 0px)));',
            $teacherCss
        );
        $this->assertStringContainsString(
            'padding: var(--sat, env(safe-area-inset-top, 0px)) max(14px, var(--sar, env(safe-area-inset-right, 0px))) 0 max(14px, var(--sal, env(safe-area-inset-left, 0px)));',
            $parentCss
        );
    }
}
