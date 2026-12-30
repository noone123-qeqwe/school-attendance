<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginPageUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_form_labels_fields_and_presents_password_sign_in_before_biometrics(): void
    {
        $response = $this->get(route('login'));
        $response->assertOk();
        $response->assertSee('css/auth-login.css', false);
        $response->assertDontSee('authThemeToggleBtn', false);
        $response->assertDontSee('spotlight-card', false);
        $response->assertDontSee("setProperty('--mx'", false);

        $page = new \DOMDocument();
        $page->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($page);
        $form = $xpath->query('//form[@id="loginForm"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame('Welcome Back', $xpath->evaluate('normalize-space(//h1)'));
        $this->assertSame('ID Number, Email, or Mobile', $xpath->evaluate('normalize-space(.//label[@for="idInput"])', $form));
        $this->assertSame('Password', $xpath->evaluate('normalize-space(.//label[@for="loginPassword"])', $form));
        $this->assertSame(1, $xpath->query('.//label[not(@hidden)]//input[@type="checkbox" and @name="remember" and not(@disabled) and not(@checked)]', $form)->length);
        $this->assertSame(1, $xpath->query('.//*[@id="loginDeviceStatus" and @hidden]', $form)->length);
        $response->assertSee('Remember me')
            ->assertDontSee('Temporary session by default')->assertSee('js/login-device.js');
        $this->assertSame(1, $xpath->query('.//a[@id="forgotPasswordLink"]', $form)->length);
        $this->assertSame('Sign in with Biometrics', $xpath->evaluate('normalize-space(.//*[@id="fpLabel"])', $form));

        $honeypot = $xpath->query('.//input[@name="website_hp"]', $form)->item(0);
        $this->assertNotNull($honeypot);
        $this->assertSame('true', $honeypot->getAttribute('aria-hidden'));
        $this->assertSame('-1', $honeypot->getAttribute('tabindex'));
        $this->assertSame('off', $honeypot->getAttribute('autocomplete'));
        $this->assertSame('true', $honeypot->getAttribute('data-lpignore'));

        $controls = $xpath->query('.//*[
            self::input[@id="idInput" or @id="loginPassword"]
            or self::a[@id="forgotPasswordLink"]
            or self::button[@id="loginSubmitBtn" and @type="submit"]
            or self::button[@id="fpRowBtn" and @type="button"]
            or text()[translate(normalize-space(.), "or", "OR") = "OR"]
        ]', $form);

        $order = [];
        foreach ($controls as $control) {
            $order[] = strcasecmp(trim($control->textContent), 'OR') === 0 ? 'OR' : $control->getAttribute('id');
        }
        $this->assertSame(['idInput', 'loginPassword', 'forgotPasswordLink', 'loginSubmitBtn', 'OR', 'fpRowBtn'], $order);
    }

    public function test_recovery_form_labels_both_fields_and_keeps_back_separate_from_submit(): void
    {
        $page = new \DOMDocument();
        $page->loadHTML($this->get(route('login'))->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($page);
        $form = $xpath->query('//form[@id="recoveryForm"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame(route('recovery.login'), $form->getAttribute('action'));

        foreach (['identifier' => 'ID Number, Email, or Mobile', 'recovery_code' => 'Recovery code'] as $name => $label) {
            $input = $xpath->query(".//input[@name='$name' and @required]", $form)->item(0);
            $this->assertNotNull($input);
            $id = $input->getAttribute('id');
            $this->assertNotEmpty($id);
            $this->assertSame($label, $xpath->evaluate("normalize-space(.//label[@for='$id'])", $form));
        }

        $this->assertSame(1, $xpath->query('.//button[@type="submit" and @id="recoverySubmitBtn"]', $form)->length);
        $this->assertSame(1, $xpath->query('.//button[@type="button" and @id="backToLoginBtn"]', $form)->length);
    }

    public function test_biometric_choices_keep_face_and_fingerprint_separate_and_use_native_fingerprint_capabilities(): void
    {
        $response = $this->get(route('login'))->assertOk();
        $response->assertSee('id="bioModalMethodsWrap"', false);
        $response->assertSee('id="bioModalMethodsList"', false);
        $response->assertSee('id="bioModalFaceWrap"', false);
        $response->assertSee('id="bioFaceCameraVideo"', false);
        $response->assertSee("faceOption.name = 'Face Verification'", false);
        $response->assertSee("name: 'Fingerprint Verification'", false);
        $response->assertSee('DevicePasskeys.authModality(capability)', false);
        $response->assertSee('DevicePasskeys.verificationMethod(capability)', false);
        $response->assertSee('startFingerprintWithIdentifier(identifier, method.verificationMethod)', false);
        $response->assertDontSee('Your device may also accept its own face unlock or screen lock.', false);
        $response->assertDontSee('Device Passkey', false);
        $response->assertDontSee('This browser cannot inspect fingerprint hardware', false);
        $response->assertSee('verifyFingerprint(opts, attemptObj.signal, authenticationMethod)', false);
        $this->assertStringNotContainsString('this platform does not identify fingerprint-only sign-in', $response->getContent());
        $response->assertSee('if (method.disabled) return;', false);
        $response->assertSee("showChoices('Choose a verification method to securely sign in", false);
        $response->assertSee("secondaryBtnText: 'Use password'", false);
        $response->assertSee("id: 'face'", false);
        $response->assertSee("id: 'fingerprint'", false);
        $this->assertStringNotContainsString('methods: methods.concat(password)', $response->getContent());
        $this->assertStringNotContainsString("id: 'fingerprint',\n            name: copy.passkeyName", $response->getContent());
        $response->assertSee('data-face-login-enabled=', false);
        $response->assertDontSee('Checking biometric options', false);
        $response->assertDontSee('Use passkey from another device', false);
        $response->assertDontSee('Set up fingerprint on this device', false);
        $response->assertSee("name: 'Enter password'", false);

        $csp = (string) $response->headers->get('Content-Security-Policy', '');
        $this->assertStringContainsString("'wasm-unsafe-eval'", $csp);
    }

    public function test_login_styles_include_a_static_seal_glass_surface_and_biometric_methods(): void
    {
        $css = file_get_contents(public_path('css/auth-login.css'));
        $this->assertNotFalse($css);

        $this->assertStringNotContainsString('floatLogo', $css);
        $this->assertStringNotContainsString('.spotlight-card', $css);
        $this->assertStringNotContainsString('var(--mx', $css);
        $this->assertStringContainsString('.glass-logo', $css);
        $this->assertStringContainsString('backdrop-filter:', $css);
        $this->assertStringContainsString('.bio-method-icon-box--fingerprint', $css);
        $this->assertStringContainsString('.bio-method-icon-box--face', $css);
        $this->assertStringContainsString('.bio-method-icon-box--password', $css);
        $bioCss = file_get_contents(public_path('css/biometric-flow.css'));
        $this->assertStringContainsString('.bio-method-card.is-unavailable', $bioCss);
        $this->assertStringContainsString('.bio-method-availability', $bioCss);
        $this->assertMatchesRegularExpression('/\.login-forgot-row\s*\{[^}]*justify-content:\s*space-between;/s', $css);
        $this->assertStringContainsString(':focus-visible', $css);

        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), 'auth-login.css must keep balanced braces.');
    }

    public function test_password_visibility_toggles_render_visible_eye_off_icon_by_default_and_match_css_states(): void
    {
        $response = $this->get(route('login'))->assertOk();

        $page = new \DOMDocument();
        $page->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($page);

        foreach (['loginPassword', 'bioModalPasswordInput'] as $inputId) {
            $button = $xpath->query("//button[contains(concat(' ', normalize-space(@class), ' '), ' eye-toggle ') and @data-toggle-password='{$inputId}']")->item(0);
            $this->assertNotNull($button, "Expected password visibility toggle for #{$inputId}.");
            $this->assertSame('false', $button->getAttribute('aria-pressed'));
            $this->assertSame('Show password', $button->getAttribute('aria-label'));

            $hideSvg = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' eye-svg--hide ')]", $button)->item(0);
            $showSvg = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' eye-svg--show ')]", $button)->item(0);
            $this->assertNotNull($hideSvg, "Expected eye-off SVG inside #{$inputId} toggle.");
            $this->assertNotNull($showSvg, "Expected open-eye SVG inside #{$inputId} toggle.");
            $this->assertFalse($hideSvg->hasAttribute('hidden'), "Default eye-off SVG for #{$inputId} must not be hidden.");
            $this->assertTrue($showSvg->hasAttribute('hidden'), "Default open-eye SVG for #{$inputId} must start hidden.");
        }

        $css = file_get_contents(public_path('css/auth-login.css'));
        $this->assertNotFalse($css);

        $this->assertDoesNotMatchRegularExpression('/\.eye-toggle\s+\.eye-svg--hide\s*\{\s*display\s*:\s*none/i', $css);
        $this->assertDoesNotMatchRegularExpression('/\.eye-toggle\[aria-pressed="true"\]\s+\.eye-svg--show\s*\{\s*display\s*:\s*none/i', $css);
        $this->assertStringContainsString('.eye-toggle[aria-pressed="true"] .eye-svg--show:not([hidden])', $css);
        $this->assertStringContainsString('.eye-toggle .eye-svg--hide:not([hidden])', $css);
        $this->assertStringContainsString('.eye-toggle .eye-svg[hidden]', $css);
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'));
    }

    public function test_a_failed_sign_in_shows_one_message_outside_the_form(): void
    {
        $html = $this->followingRedirects()->from('/login')
            ->post(route('login.submit'), ['identifier' => 'nobody@gmail.com', 'password' => 'wrong-password'])
            ->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'class="glass-alert"'));
        $this->assertLessThan(strpos($html, '<div class="login-layout">'), strpos($html, 'id="loginErrorAlert"'));
        $this->assertStringContainsString('aria-describedby="loginErrorAlert"', $html);
        $this->assertStringContainsString('id="rememberDevice"', $html);
    }

    public function test_every_page_before_sign_in_uses_one_name_and_one_label_for_the_terms(): void
    {
        foreach (['login', 'register', 'otp.forgot.form'] as $page) {
            $html = html_entity_decode((string) $this->get(route($page))->assertOk()->getContent());
            $this->assertStringContainsString('Smart Classroom Attendance System', $html, $page);
            $this->assertStringNotContainsString('Colleges Mobo', $html, $page);
            $this->assertStringNotContainsString('Terms of Service', $html, $page);
            $this->assertStringNotContainsString('Privacy Policy</a>', $html, $page);
            $this->assertStringContainsString('Terms & Conditions</a>', $html, $page);
        }
        $this->get(route('login'))->assertSee('Use your fingerprint or face');
    }

    public function test_the_welcome_screen_button_says_where_it_goes(): void
    {
        $this->get(route('intro'))->assertOk()
            ->assertSee('<span id="skipBtnLabel">Sign in</span>', false)->assertDontSee('Intelligent Attendance');
    }
}
