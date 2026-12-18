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
        $this->assertSame('Welcome back', $xpath->evaluate('normalize-space(//h1)'));
        $this->assertSame('ID Number, Email, or Mobile', $xpath->evaluate('normalize-space(.//label[@for="idInput"])', $form));
        $this->assertSame('Password', $xpath->evaluate('normalize-space(.//label[@for="loginPassword"])', $form));
        $this->assertSame('Remember me', $xpath->evaluate('normalize-space(.//label[@for="rememberMe" or .//input[@id="rememberMe"]])', $form));
        $response->assertDontSee('Keep me signed in on this device', false);
        $this->assertSame(
            1,
            $xpath->query('.//div[contains(@class, "login-field-group--password")]//div[contains(@class, "login-forgot-row")][.//a[@id="forgotPasswordLink"] and .//label[@for="rememberMe"]]', $form)->length,
            'Remember me should be positioned inside the row directly below the password input alongside Forgot password.'
        );
        $this->assertSame('Sign in with Passkey / Biometrics', $xpath->evaluate('normalize-space(.//*[@id="fpLabel"])', $form));
        $this->assertSame('Trouble signing in?', $xpath->evaluate('normalize-space(.//details[@id="loginRecoveryHelp"]/summary)', $form));
        $this->assertSame(1, $xpath->query('.//details[@id="loginRecoveryHelp"]//button[@id="useRecoveryCodeLink"]', $form)->length);
        $response->assertSee('aria-busy="false"', false);
        $response->assertSee('Signing in...', false);

        $honeypot = $xpath->query('.//input[@name="website_hp"]', $form)->item(0);
        $this->assertNotNull($honeypot);
        $this->assertSame('true', $honeypot->getAttribute('aria-hidden'));
        $this->assertSame('-1', $honeypot->getAttribute('tabindex'));
        $this->assertSame('off', $honeypot->getAttribute('autocomplete'));
        $this->assertSame('true', $honeypot->getAttribute('data-lpignore'));

        $controls = $xpath->query('.//*[
            self::input[@id="idInput" or @id="loginPassword" or @id="rememberMe"]
            or self::a[@id="forgotPasswordLink"]
            or self::button[@id="loginSubmitBtn" and @type="submit"]
            or self::button[@id="fpRowBtn" and @type="button"]
            or text()[translate(normalize-space(.), "or", "OR") = "OR"]
        ]', $form);

        $order = [];
        foreach ($controls as $control) {
            $order[] = strcasecmp(trim($control->textContent), 'OR') === 0 ? 'OR' : $control->getAttribute('id');
        }
        $this->assertSame(['idInput', 'loginPassword', 'rememberMe', 'forgotPasswordLink', 'loginSubmitBtn', 'OR', 'fpRowBtn'], $order);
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
        $response->assertSee('supportsFingerprintOnlyAuthentication', false);
        $response->assertSee('isUserVerifyingPlatformAuthenticatorAvailable', false);
        $response->assertSee('fingerprintEnrollmentKnown', false);
        $response->assertSee('enroll biometrics in Account Settings', false);
        $response->assertSee('Android reports fingerprint hardware', false);
        $response->assertSee('capability?.platform?.nativeApp === true', false);
        $response->assertSee('this installed APK does not include the native fingerprint sign-in bridge', false);
        $response->assertSee('This browser cannot inspect fingerprint hardware', false);
        $response->assertSee("startFingerprintWithIdentifier(identifier, 'fingerprint')", false);
        $response->assertSee('verifyFingerprint(opts, attemptObj.signal, authenticationMethod)', false);
        $this->assertStringNotContainsString('this platform does not identify fingerprint-only sign-in', $response->getContent());
        $response->assertSee('if (method.disabled) return;', false);
        $response->assertSee('showChoices(choiceMessage, [faceOption, fingerprintOption])', false);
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
        $this->assertMatchesRegularExpression('/\.glass-remember-label\s*\{[^}]*margin:\s*0 auto 0 0;/s', $css);
        $this->assertStringContainsString('max-width: 768px', $css);
        $this->assertStringContainsString('.campus-photo,', $css);
        $this->assertStringContainsString(':focus-visible', $css);

        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), 'auth-login.css must keep balanced braces.');
    }
}
