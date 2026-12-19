const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.resolve(__dirname, '../../public/js/device-passkey-capabilities.js'), 'utf8');

function loadPasskeys(PublicKeyCredential, {
    secure = true,
    credentials = { get() {}, create() {} },
    native,
    androidPasskeyBridge,
    userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/128.0.0.0 Safari/537.36',
    storage = null
} = {}) {
    const store = storage || new Map();
    const localStorage = {
        getItem: key => (store.has(key) ? store.get(key) : null),
        setItem: (key, val) => store.set(key, String(val)),
        removeItem: key => store.delete(key)
    };
    const window = { isSecureContext: secure, PublicKeyCredential, AndroidDeviceBridge: native, localStorage };
    if (native && androidPasskeyBridge !== null) {
        window.AttendancePasskey = androidPasskeyBridge || { postMessage() {}, addEventListener() {} };
    }
    vm.runInNewContext(script, {
        window,
        navigator: {
            credentials,
            userAgent,
            onLine: true,
            mediaDevices: arguments[1]?.mediaDevices,
            userActivation: arguments[1]?.userActivation
        },
        DOMException,
        atob,
        btoa,
        setTimeout,
        clearTimeout
    });
    return window.DevicePasskeys;
}

const platform = value => ({ isUserVerifyingPlatformAuthenticatorAvailable: async () => value });
const browserCapabilities = values => ({ getClientCapabilities: async () => values });


test('uses WebAuthn when the native biometric provider is unavailable and the platform is ready', async () => {
    const native = {
        isNativeApp: () => true,
        getBiometricCapabilities: () => JSON.stringify({ hardware_present: false, has_enrolled_biometrics: false })
    };
    const calls = [];
    const bytes = new Uint8Array([1, 2]);
    const credentials = {
        async create() {
            calls.push('create');
            return { rawId: bytes, response: { clientDataJSON: bytes, attestationObject: bytes } };
        },
        async get() {
            calls.push('get');
            return { rawId: bytes, response: { clientDataJSON: bytes, authenticatorData: bytes, signature: bytes } };
        }
    };
    const passkeys = loadPasskeys(platform(true), { native, credentials });
    for (const operation of ['create', 'get']) {
        const capability = await passkeys.check(operation);
        assert.equal(capability.available, true);
        assert.equal(capability.androidBridge, false);
        assert.equal(passkeys.verificationMethod(capability), 'device-biometric');
    }
    await passkeys.registerCredential({ challenge: 'AQI', rp: { id: 'example.test' }, user: { id: 'AwQ' } });
    await passkeys.verifyCredential({ rpId: 'example.test', challenge: 'AQI', allowCredentials: [{ id: 'AQI' }] });
    assert.deepEqual(calls, ['create', 'get']);
});

test('routes a remembered browser credential in the app to its original provider', async () => {
    const native = {
        isNativeApp: () => true,
        matchesLocalPasskey: () => false
    };
    let browserCalls = 0;
    const bytes = new Uint8Array([1, 2]);
    const passkeys = loadPasskeys(platform(true), {
        native,
        credentials: { async get() {
            browserCalls++;
            return { rawId: bytes, response: { clientDataJSON: bytes, authenticatorData: bytes, signature: bytes } };
        } }
    });
    passkeys.rememberBrowserPasskey('AQI');
    const result = await passkeys.verifyCredential({ rpId: 'example.test', challenge: 'AwQ', allowCredentials: [{ id: 'AQI' }] });
    assert.equal(result.id, 'AQI');
    assert.equal(browserCalls, 1);
    assert.equal(passkeys.resolveVerificationMethod('fingerprint', { allowCredentials: [{ id: 'AQI' }] }), 'fingerprint');
    await assert.rejects(passkeys.verifyCredential({ rpId: 'example.test', challenge: 'AwQ', allowCredentials: [{ id: 'AQI' }] }, undefined, 'fingerprint'), { name: 'NotSupportedError' });
});

test('falls back to WebAuthn enrollment when the native key lacks hardware enforcement', async () => {
    const bridge = new EventTarget();
    bridge.postMessage = message => {
        const { id } = JSON.parse(message);
        bridge.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({
            id, error: 'NotSupportedError', nativeErrorCode: 'STRONG_BIOMETRIC_REQUIRED'
        }) }));
    };
    const native = { isNativeApp: () => true, matchesLocalPasskey: () => false };
    const bytes = new Uint8Array([1, 2]);
    let created = 0;
    const passkeys = loadPasskeys(platform(true), { native, androidPasskeyBridge: bridge, credentials: {
        async get() {},
        async create(options) {
            created++;
            assert.equal(options.publicKey.authenticatorSelection.authenticatorAttachment, 'platform');
            assert.equal(options.publicKey.authenticatorSelection.userVerification, 'required');
            return { rawId: bytes, response: { clientDataJSON: bytes, attestationObject: bytes } };
        }
    } });
    const registration = await passkeys.registerCredential({ challenge: 'AwQ', rp: { id: 'example.test' }, user: { id: 'BQY' } });
    assert.equal(created, 1);
    passkeys.confirmRegistration(registration);
    assert.equal((await passkeys.check('create')).androidBridge, false);
    assert.equal(passkeys.needsRegistrationChoice({ allowCredentials: [{ id: registration.credential_id }] }), false);
});

test('reports a credential manager failure accurately inside the Android app', () => {
    const passkeys = loadPasskeys(platform(true), { native: { isNativeApp: () => true } });
    const result = passkeys.classifyError(new DOMException('An unknown error occurred while talking to the credential manager.', 'NotReadableError'), 'register');
    assert.match(result.message, /passkey service/i);
    assert.match(result.message, /password/i);
    assert.equal(result.retryable, true);
});

test('requires a secure context and WebAuthn API for the requested operation', async () => {
    assert.equal((await loadPasskeys(platform(true), { secure: false }).check('get')).reason, 'insecure');
    assert.equal((await loadPasskeys(null).check('get')).reason, 'unsupported');
    const signInOnly = loadPasskeys(platform(true), { credentials: { get() {} } });
    assert.equal((await signInOnly.check('get')).available, true);
    assert.equal((await signInOnly.check('create')).reason, 'unsupported');
});

test('supports confirmed platform authenticator on desktop browsers without misleadingly claiming fingerprint-only UI', async () => {
    const passkeys = loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0'
    });
    for (const operation of ['get', 'create']) {
        const result = await passkeys.check(operation);
        assert.equal(result.available, true);
        assert.equal(result.platformAvailable, true);
        assert.equal(result.reason, null);
        assert.equal(result.supportsFingerprintSpecificUi, false);
        assert.equal(result.biometricType, 'device_lock');
        assert.equal(result.platform.os, 'windows');
        assert.equal(result.platform.browser, 'chrome');
        assert.equal(result.defaultDeviceName, 'Chrome on Windows PC');
        assert.match(result.disclaimer, /supported unlock method/i);
    }
});

test('supports iOS Safari and macOS Safari with accurate platform metadata and non-fingerprint-only labeling', async () => {
    const ios = loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1'
    });
    const iosCap = await ios.check('create');
    assert.equal(iosCap.available, true);
    assert.equal(iosCap.supportsFingerprintSpecificUi, false);
    assert.equal(iosCap.platform.os, 'ios');
    assert.equal(iosCap.defaultDeviceName, 'Safari on iPhone');

    const mac = loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 Version/17.5 Safari/605.1.15'
    });
    const macCap = await mac.check('create');
    assert.equal(macCap.available, true);
    assert.equal(macCap.supportsFingerprintSpecificUi, false);
    assert.equal(macCap.platform.os, 'macos');
    assert.equal(macCap.defaultDeviceName, 'Safari on Mac');
});

test('does not offer a passkey when the browser reports no platform authenticator', async () => {
    const passkeys = loadPasskeys(platform(false));
    for (const operation of ['get', 'create']) {
        const result = await passkeys.check(operation);
        assert.equal(result.available, false);
        assert.equal(result.reason, 'unavailable');
    }
    assert.match(passkeys.message(await passkeys.check('get'), 'get'), /sign in with your password/i);
});

for (const key of ['passkeyPlatformAuthenticator', 'hybridTransport']) {
    test(`does not offer passkey when browser reports ${key} without a local authenticator`, async () => {
        const passkeys = loadPasskeys({ ...platform(false), ...browserCapabilities({ [key]: true }) });
        const signIn = await passkeys.check('get');
        assert.equal(signIn.available, false);
        assert.equal(signIn.platformAvailable, false);
        assert.equal((await passkeys.check('create')).available, false);
    });
}

test('checks client capabilities when platform probe is missing or rejects', async () => {
    const capabilities = browserCapabilities({ userVerifyingPlatformAuthenticator: true });
    const failingProbe = { isUserVerifyingPlatformAuthenticatorAvailable: async () => { throw new Error(); } };
    for (const credential of [capabilities, { ...failingProbe, ...capabilities }]) {
        const passkeys = loadPasskeys(credential);
        assert.equal((await passkeys.check('get')).platformAvailable, true);
        assert.equal((await passkeys.check('create')).available, true);
    }
});

test('an inconclusive browser probe permits registration through platform creation request', async () => {
    const passkeys = loadPasskeys({ getClientCapabilities: async () => { throw new Error(); } });
    const res = await passkeys.check('get');
    assert.equal(res.available, true);
    assert.equal(res.platformAvailable, null);
    assert.equal(res.reason, null);
    assert.equal((await passkeys.check('create')).available, true);
});

test('Android native bridge reports platform-managed biometrics without guessing the fingerprint sensor technology', async () => {
    const native = {
        isNativeApp: () => true,
        isBiometricAvailable: () => true,
        getBiometricCapabilities: () => JSON.stringify({
            technology: 'UNKNOWN_OR_UNDISCLOSED',
            hardware_present: true,
            fingerprint_feature_reported: true,
            fingerprint_hardware_known: true,
            fingerprint_hardware_present: true,
            fingerprint_enrollment_known: true,
            has_enrolled_fingerprints: true,
            supports_fingerprint_only_authentication: true,
            has_enrolled_biometrics: true,
            disclosed_by_platform: false,
            exposes_raw_acquisition: false,
            exposes_quality_feedback: false,
            exposes_multi_sample_enrollment: false
        }),
    };
    const passkeys = loadPasskeys(null, { native, credentials: {} });
    assert.equal((await passkeys.check('create')).available, true);

    native.hasLocalPasskey = () => false;
    const ready = await passkeys.check('create');
    assert.equal(ready.available, true);
    assert.equal(ready.androidBridge, true);
    assert.equal(ready.supportsFingerprintSpecificUi, false);
    assert.equal(ready.usesNativeAndroidPrompt, true);
    assert.equal(ready.biometricType, 'device_lock');
    assert.equal(ready.sensorTechnology, 'UNKNOWN_OR_UNDISCLOSED');
    assert.equal(ready.nativeBiometricCapabilities.fingerprintFeatureReported, true);
    assert.equal(ready.nativeBiometricCapabilities.fingerprintHardwarePresent, true);
    assert.equal(ready.nativeBiometricCapabilities.fingerprintEnrollmentKnown, true);
    assert.equal(ready.nativeBiometricCapabilities.hasEnrolledFingerprints, true);
    assert.equal(ready.nativeBiometricCapabilities.supportsFingerprintOnlyAuthentication, true);
    assert.equal(ready.nativeBiometricCapabilities.exposesRawAcquisition, false);
    assert.match(ready.disclaimer, /biometric data stays on your device/i);

    native.isBiometricAvailable = () => false;
    native.getBiometricCapabilities = () => JSON.stringify({
        technology: 'UNKNOWN_OR_UNDISCLOSED',
        hardware_present: true,
        fingerprint_feature_reported: true,
        has_enrolled_biometrics: false,
        availability_error: 'BIOMETRICS_NOT_ENROLLED',
        disclosed_by_platform: false
    });
    const needsEnrollment = await passkeys.check('create');
    assert.equal(needsEnrollment.available, false);
    assert.equal(needsEnrollment.reason, 'enrollment-required');
    assert.match(passkeys.message(needsEnrollment, 'create'), /Android Settings/);
    assert.equal(needsEnrollment.canOpenEnrollment, true);

    native.getBiometricCapabilities = () => JSON.stringify({ hardware_present: false, has_enrolled_biometrics: false });
    const noHardware = await passkeys.check('create');
    assert.equal(noHardware.available, false);
    assert.equal(noHardware.reason, 'sensor-unavailable');
});

test('only an explicit Settings request opens enrollment and a return is never proof of registration', async () => {
    const bridge = new EventTarget();
    const native = { isNativeApp: () => true, hasLocalPasskey: () => false,
        getBiometricCapabilities: () => JSON.stringify({hardware_present: true, has_enrolled_biometrics: false,
            availability_error: 'BIOMETRICS_NOT_ENROLLED'}) };
    const passkeys = loadPasskeys(null, { native, androidPasskeyBridge: bridge });
    const calls = [];
    bridge.postMessage = message => {
        const {id, type} = JSON.parse(message);
        calls.push(type);
        bridge.dispatchEvent(new MessageEvent('message', {data: JSON.stringify({id, opened: true})}));
    };
    assert.equal((await passkeys.check('create')).canOpenEnrollment, true);
    assert.deepEqual(calls, []);
    assert.equal(await passkeys.openNativeBiometricEnrollmentSettings(), true);
    assert.equal((await passkeys.check('create')).available, false);
    native.getBiometricCapabilities = () => JSON.stringify({hardware_present: true,
        has_enrolled_biometrics: true, biometric_strength: 'STRONG_CLASS_3'});
    assert.equal((await passkeys.check('create')).available, true);
    assert.deepEqual(calls, ['enroll']);
});

test('readiness distinguishes weak, restricted and unavailable hardware for create and get', async () => {
    const native = {isNativeApp: () => true, hasLocalPasskey: () => true, isBiometricAvailable: () => true};
    const passkeys = loadPasskeys(null, {native});
    for (const [code, reason] of [
        ['HARDWARE_UNAVAILABLE', 'hardware-unavailable'],
        ['SECURITY_UPDATE_REQUIRED', 'security-update-required'],
        ['STRONG_BIOMETRIC_REQUIRED', 'strong-biometric-required'],
        [null, 'strong-biometric-required']
    ]) {
        native.getBiometricCapabilities = () => JSON.stringify({ hardware_present: true,
            has_enrolled_biometrics: true, availability_error: code, biometric_strength: 'WEAK_CLASS_2',
            technology: 'CAPACITIVE', disclosed_by_platform: false });
        for (const operation of ['create', 'get']) {
            const result = await passkeys.check(operation);
            assert.equal(result.sensorTechnology, 'UNKNOWN_OR_UNDISCLOSED');
            assert.equal(result.reason, reason);
            assert.equal(result.available, false);
            assert.equal(result.canOpenEnrollment, false);
        }
    }
    native.getBiometricCapabilities = () => '{';
    native.isStrongBiometricAvailable = () => false;
    assert.equal((await passkeys.check('get')).available, false);
});

test('enrollment sends platform-only WebAuthn request, preserves signed response, and remembers/forgets credential', async () => {
    const calls = [];
    const store = new Map();
    const rawId = Uint8Array.of(1, 2);
    const passkeys = loadPasskeys(platform(true), {
        storage: store,
        credentials: {
            async create(options) {
                calls.push(options);
                return {
                    rawId,
                    authenticatorAttachment: 'platform',
                    response: { clientDataJSON: rawId, attestationObject: rawId, getTransports: () => ['internal'] }
                };
            }
        }
    });
    const result = await passkeys.registerFingerprint({
        challenge: 'AQI', rp: { id: 'example.test', name: 'Attendance' }, user: { id: 'AQI' }
    });
    assert.equal(calls[0].publicKey.authenticatorSelection.authenticatorAttachment, 'platform');
    assert.equal(calls[0].publicKey.authenticatorSelection.userVerification, 'required');
    assert.equal(calls[0].publicKey.authenticatorSelection.residentKey, 'preferred');
    assert.equal(result.credential_id, 'AQI');
    assert.equal(result.credential.rawId, 'AQI');
    assert.equal(result.credential.response.attestationObject, 'AQI');
    assert.equal(store.has('attendance_browser_passkeys'), false, 'unsaved credentials must not be remembered');
    passkeys.confirmRegistration(result);
    assert.match(store.get('attendance_browser_passkeys'), /AQI/);

    passkeys.forgetBrowserPasskey('AQI');
    assert.equal(store.get('attendance_browser_passkeys'), '[]');
});

test('Android account lookup never expands an empty list to every local key', () => {
    const lists = [];
    const passkeys = loadPasskeys(null, {
        native: {
            isNativeApp: () => true,
            hasLocalPasskey: () => true,
            matchesLocalPasskey: raw => {
                const list = JSON.parse(raw);
                lists.push(list);
                return list.some(item => item.id === 'BAUG');
            }
        }
    });

    for (const allowed of [undefined, null, [], 'bad-list']) {
        assert.equal(passkeys.needsRegistrationChoice({ allowCredentials: allowed }), true);
    }
    assert.deepEqual(lists, []);
    const first = [{ id: 'AQID', type: 'public-key' }];
    const second = [{ id: 'BAUG', type: 'public-key' }];
    assert.equal(passkeys.needsRegistrationChoice({ allowCredentials: first }), true);
    assert.equal(passkeys.needsRegistrationChoice({ allowCredentials: second }), false);
    assert.equal(passkeys.needsRegistrationChoice({ allowCredentials: first }), true);
    assert.deepEqual(lists, [first, second, first]);
});

test('an empty account credential list never opens cross-device discovery', async () => {
    const passkeys = loadPasskeys(platform(true), { credentials: { get() { assert.fail('unexpected prompt'); } } });
    await assert.rejects(passkeys.verifyFingerprint({ allowCredentials: [] }), { name: 'NotFoundError' });
    await assert.rejects(passkeys.verifyFingerprint({ rpId: 'school.example', challenge: 'Bwg' }), { name: 'NotFoundError' });
    const mainActivity = fs.readFileSync(path.resolve(__dirname, '../../apps/android_app/app/src/main/java/com/school/attendance/MainActivity.java'), 'utf8');
    assert.match(mainActivity, /WebViewFeature\.isFeatureSupported\(WebViewFeature\.WEB_AUTHENTICATION\)/);
    assert.match(mainActivity, /WebSettingsCompat\.WEB_AUTHENTICATION_SUPPORT_FOR_APP/);
    assert.doesNotMatch(mainActivity, /import androidx\.credentials\.|\bCredentialManager\.|GetPublicKeyCredentialOption|CreatePublicKeyCredentialRequest|WEB_AUTHENTICATION_SUPPORT_FOR_BROWSER/);
});

test('classifyError maps all biometric states consistently (cancelled, duplicate, expired, revoked, unsupported, network, consent)', () => {
    const passkeys = loadPasskeys(platform(true));

    assert.equal(passkeys.classifyError(new DOMException('cancelled', 'AbortError'), 'verify').state, passkeys.STATES.CANCELLED);
    assert.equal(passkeys.classifyError(new DOMException('closed', 'NotAllowedError'), 'register').state, passkeys.STATES.CANCELLED);
    assert.equal(passkeys.classifyError(new DOMException('dup', 'InvalidStateError'), 'register').state, passkeys.STATES.DUPLICATE);
    assert.equal(passkeys.classifyError({ status: 409, code: 'CREDENTIAL_ALREADY_REGISTERED' }, 'register').state, passkeys.STATES.DUPLICATE);
    assert.equal(passkeys.classifyError({ code: 'PASSKEY_CHALLENGE_EXPIRED' }, 'verify').state, passkeys.STATES.EXPIRED);
    assert.equal(passkeys.classifyError({ code: 'CREDENTIAL_REVOKED' }, 'verify').state, passkeys.STATES.NO_CREDENTIAL);
    assert.equal(passkeys.classifyError(new DOMException('no hw', 'NotSupportedError'), 'register').state, passkeys.STATES.UNSUPPORTED);
    assert.equal(passkeys.classifyError(new TypeError('Failed to fetch'), 'verify').state, passkeys.STATES.NETWORK_ERROR);
    assert.equal(passkeys.classifyError({ status: 500 }, 'verify').state, passkeys.STATES.NETWORK_ERROR);
    assert.equal(passkeys.classifyError({ status: 422, code: 'CONSENT_REQUIRED' }, 'register').state, passkeys.STATES.FAILED);

    const timeout = new DOMException('The biometric prompt timed out. Start verification again.', 'TimeoutError');
    timeout.nativeBiometricCode = 'TIMEOUT';
    assert.equal(passkeys.classifyError(timeout, 'verify').title, 'Device prompt timed out');

    const lockout = new DOMException('Too many unsuccessful attempts. Wait before trying biometric verification again.', 'NotAllowedError');
    lockout.nativeBiometricCode = 'LOCKOUT';
    assert.equal(passkeys.classifyError(lockout, 'verify').title, 'Device biometrics temporarily locked');
    assert.match(passkeys.classifyError(lockout, 'verify').message, /wait before trying/i);
});

test('Android prompt errors retain safe OS recovery messages through the WebView bridge', async () => {
    const bridge = new EventTarget();
    bridge.postMessage = message => {
        const { id } = JSON.parse(message);
        setTimeout(() => bridge.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({
            id,
            error: 'TimeoutError',
            nativeErrorCode: 'TIMEOUT',
            message: 'The biometric prompt timed out. Start verification again.'
        }) })), 0);
    };
    const native = {
        isNativeApp: () => true,
        isBiometricAvailable: () => true,
        hasLocalPasskey: () => true,
        matchesLocalPasskey: () => true
    };
    const passkeys = loadPasskeys(null, { native, androidPasskeyBridge: bridge });
    await assert.rejects(
        passkeys.verifyFingerprint({ rpId: 'school.example', challenge: 'AQI', allowCredentials: [{ id: 'AwQ' }] }),
        error => {
            const classified = passkeys.classifyError(error, 'verify');
            assert.equal(error.nativeBiometricCode, 'TIMEOUT');
            assert.equal(classified.title, 'Device prompt timed out');
            assert.match(classified.message, /timed out/i);
            return true;
        }
    );
});

test('explicit fingerprint sign-in requests the fingerprint-only Android path and keeps account credentials scoped', async () => {
    const bridge = new EventTarget();
    let request;
    bridge.postMessage = message => {
        request = JSON.parse(message);
        bridge.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({
            id: request.id,
            assertion: { rawId: 'AQI', response: {
                clientDataJSON: 'AwQ', authenticatorData: 'BQY', signature: 'CQo'
            } }
        }) }));
    };
    const native = { isNativeApp: () => true, matchesLocalPasskey: () => true,
        getFingerprintDiagnostics: () => ({ fingerprint: { hardware: {}, enrollment: {}, authentication: { status: 'available', mode: 'fingerprint-only' } } }) };
    const passkeys = loadPasskeys(null, { native, androidPasskeyBridge: bridge });
    const signed = await passkeys.verifyFingerprint({
        rpId: 'school.example', challenge: 'Bwg', allowCredentials: [{ id: 'AQI' }]
    }, undefined, 'fingerprint');

    assert.equal(request.type, 'get');
    assert.equal(request.authenticationMethod, 'fingerprint');
    assert.deepEqual(request.publicKey.allowCredentials, [{ id: 'AQI', type: 'public-key', transports: ['internal'] }]);
    assert.equal(request.publicKey.userVerification, 'required');
    assert.equal(signed.id, 'AQI');
});

test('QR verification requires explicit user click (never auto-invokes biometric prompt) and supports Android bridge', async () => {
    const view = fs.readFileSync(path.resolve(__dirname, '../../public/js/qr-verify.js'), 'utf8');
    assert.match(view, /DevicePasskeys\.verifyFingerprint\(opts, signal\)/);
    assert.doesNotMatch(view, /canCheckSavedPasskey|Use a previously saved passkey|allowSavedPasskey/);
    assert.match(view, /showFingerprintReady\(\)/);
    assert.doesNotMatch(view, /else if \(HAS_FINGERPRINT\) \{\s*doFingerprint\(\);/);

    const bridge = new EventTarget();
    const window = {
        isSecureContext: true, AttendancePasskey: bridge,
        AndroidDeviceBridge: { matchesLocalPasskey: list => JSON.parse(list)[0].id === 'AQI' }
    };
    bridge.postMessage = message => {
        const { id, type, publicKey } = JSON.parse(message);
        assert.equal(type, 'get');
        assert.equal(publicKey.challenge, 'Bwg');
        assert.deepEqual(publicKey.allowCredentials[0].transports, ['internal']);
        assert.equal(publicKey.userVerification, 'required');
        bridge.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({
            id, assertion: { rawId: 'AQI', response: { clientDataJSON: 'AwQ', authenticatorData: 'BQY', signature: 'CQo' } }
        }) }));
    };
    vm.runInNewContext(script, { window, navigator: {}, setTimeout, clearTimeout, DOMException, atob, btoa });
    const signed = await window.DevicePasskeys.verifyFingerprint({
        rpId: 'school.example', challenge: 'Bwg', allowCredentials: [{ id: 'AQI' }]
    });
    assert.equal(signed.id, 'AQI');
    assert.equal(signed.rawId, 'AQI');
    assert.equal(signed.response.signature, 'CQo');
});

test('checkCamera detects hardware camera presence, no-camera desktops, Android bridge, and probe fallback', async () => {
    const withCam = loadPasskeys(platform(true), {
        mediaDevices: {
            getUserMedia: async () => {},
            enumerateDevices: async () => [{ kind: 'audioinput' }, { kind: 'videoinput' }]
        }
    });
    assert.deepEqual({ ...(await withCam.checkCamera()) }, { available: true, verified: true, cameraCount: 1, reason: null });

    const noCam = loadPasskeys(platform(true), {
        mediaDevices: {
            getUserMedia: async () => {},
            enumerateDevices: async () => [{ kind: 'audioinput' }, { kind: 'audiooutput' }]
        }
    });
    assert.deepEqual({ ...(await noCam.checkCamera()) }, { available: false, verified: true, cameraCount: 0, reason: 'no-camera' });

    const probeError = loadPasskeys(platform(true), {
        mediaDevices: {
            getUserMedia: async () => {},
            enumerateDevices: async () => { throw new Error('blocked'); }
        }
    });
    assert.equal((await probeError.checkCamera()).available, true);

    const insecure = loadPasskeys(platform(true), {
        secure: false,
        mediaDevices: { getUserMedia: async () => {}, enumerateDevices: async () => [{ kind: 'videoinput' }] }
    });
    assert.equal((await insecure.checkCamera()).reason, 'insecure');
});

test('getDeviceSignInCopy tailors option labels and icons to Windows, macOS, iOS, and Android devices', async () => {
    const winCap = await loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0'
    }).check('get');
    assert.equal(winCap.signInCopy.passkeyName, 'Fingerprint or face sign-in');
    assert.match(winCap.signInCopy.faceDesc, /webcam/i);

    const iosCap = await loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1'
    }).check('get');
    assert.equal(iosCap.signInCopy.passkeyName, 'Face ID / Touch ID');
    assert.match(iosCap.signInCopy.passkeyDesc, /passcode if needed/i);

    const macCap = await loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) Safari/605.1.15'
    }).check('get');
    assert.equal(macCap.signInCopy.passkeyName, 'Touch ID / Mac sign-in');

    const androidWebCap = await loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/128.0.0.0 Mobile Safari/537.36'
    }).check('get');
    assert.equal(androidWebCap.signInCopy.passkeyName, 'Android biometrics');
});

test('registerFingerprint falls back to non-discoverable platform credential on NotReadableError', async () => {
    const calls = [];
    const rawId = Uint8Array.of(3, 4);
    const passkeys = loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Linux; Android 14; 23127PN0CG) Chrome/128.0.0.0 Mobile Safari/537.36',
        credentials: {
            async create(options) {
                calls.push(options);
                if (calls.length === 1) {
                    throw new DOMException('An unknown error occurred while talking to the credential manager.', 'NotReadableError');
                }
                return {
                    rawId,
                    authenticatorAttachment: 'platform',
                    response: { clientDataJSON: rawId, attestationObject: rawId, getTransports: () => ['internal'] }
                };
            }
        }
    });

    const result = await passkeys.registerFingerprint({
        challenge: 'AQI',
        rp: { id: 'example.test', name: 'Attendance' },
        user: { id: 'AQI', name: 'student', displayName: 'Student' },
        excludeCredentials: []
    });

    assert.equal(calls.length, 2);
    assert.equal(calls[0].publicKey.authenticatorSelection.residentKey, 'preferred');
    assert.deepEqual(Array.from(calls[0].publicKey.hints), ['client-device']);
    assert.equal(calls[1].publicKey.authenticatorSelection.authenticatorAttachment, 'platform');
    assert.equal(calls[1].publicKey.authenticatorSelection.userVerification, 'required');
    assert.equal(calls[1].publicKey.authenticatorSelection.residentKey, 'discouraged');
    assert.equal(calls[1].publicKey.authenticatorSelection.requireResidentKey, false);
    assert.equal('hints' in calls[1].publicKey, false);
    assert.equal('excludeCredentials' in calls[1].publicKey, false);
    assert.equal(result.credential_id, 'AwQ');
});

test('registerFingerprint preserves NotReadableError when fallback loses user activation, and keeps user cancellation', async () => {
    let attempts = 0;
    const lostActivation = loadPasskeys(platform(true), {
        userActivation: { isActive: false },
        credentials: {
            async create() {
                attempts += 1;
                if (attempts === 1) {
                    throw new DOMException('An unknown error occurred while talking to the credential manager.', 'NotReadableError');
                }
                throw new DOMException('User gesture is required.', 'NotAllowedError');
            }
        }
    });
    await assert.rejects(
        lostActivation.registerFingerprint({ challenge: 'AQI', rp: { id: 'example.test', name: 'Attendance' }, user: { id: 'AQI' } }),
        { name: 'NotReadableError' }
    );

    let cancelAttempts = 0;
    const userCancelled = loadPasskeys(platform(true), {
        credentials: {
            async create() {
                cancelAttempts += 1;
                if (cancelAttempts === 1) {
                    throw new DOMException('An unknown error occurred while talking to the credential manager.', 'NotReadableError');
                }
                throw new DOMException('The operation was cancelled.', 'NotAllowedError');
            }
        }
    });
    await assert.rejects(
        userCancelled.registerFingerprint({ challenge: 'AQI', rp: { id: 'example.test', name: 'Attendance' }, user: { id: 'AQI' } }),
        { name: 'NotAllowedError' }
    );
});

test('verifyFingerprint retries without hints on NotReadableError while keeping allowCredentials and userVerification', async () => {
    const calls = [];
    const store = new Map([['attendance_browser_passkeys', JSON.stringify(['AQI'])]]);
    const passkeys = loadPasskeys(platform(true), {
        storage: store,
        credentials: {
            async get(options) {
                calls.push(options);
                if (calls.length === 1) {
                    throw new DOMException('An unknown error occurred while talking to the credential manager.', 'NotReadableError');
                }
                return {
                    rawId: Uint8Array.of(1, 2),
                    response: {
                        clientDataJSON: Uint8Array.of(3),
                        authenticatorData: Uint8Array.of(4),
                        signature: Uint8Array.of(5)
                    }
                };
            }
        }
    });

    const signed = await passkeys.verifyFingerprint({
        rpId: 'example.test',
        challenge: 'Bwg',
        allowCredentials: [{ id: 'AQI' }]
    });

    assert.equal(calls.length, 2);
    assert.deepEqual(Array.from(calls[0].publicKey.hints), ['client-device']);
    assert.equal('hints' in calls[1].publicKey, false);
    assert.equal(calls[1].publicKey.userVerification, 'required');
    assert.deepEqual(Array.from(calls[1].publicKey.allowCredentials[0].transports), ['internal']);
    assert.equal(signed.id, 'AQI');
});

test('browser WebAuthn remains usable when the native bridge is absent', async () => {
    const calls = [];
    const credentials = {
        async create(options) {
            calls.push(['create', options]);
            return { rawId: new Uint8Array([1, 2]), authenticatorAttachment: 'platform',
                response: { attestationObject: new Uint8Array([3]), clientDataJSON: new Uint8Array([4]) } };
        },
        async get(options) {
            calls.push(['get', options]);
            return { rawId: new Uint8Array([1, 2]), response: {
                clientDataJSON: new Uint8Array([4]), authenticatorData: new Uint8Array([5]), signature: new Uint8Array([6])
            } };
        }
    };
    const passkeys = loadPasskeys(platform(true), {
        native: { isNativeApp: () => true }, androidPasskeyBridge: null, credentials
    });
    assert.equal((await passkeys.check('create')).available, true);
    assert.equal((await passkeys.check('get')).available, true);
    assert.equal(passkeys.verificationMethod(await passkeys.check('get')), 'device-biometric');
    await passkeys.registerCredential({ challenge: 'AQI', rp: { id: 'example.test', name: 'Attendance' },
        user: { id: 'AQI', name: 'student', displayName: 'Student' } });
    const result = await passkeys.verifyCredential({ rpId: 'example.test', challenge: 'Bwg',
        allowCredentials: [{ id: 'AQI' }] }, undefined, 'device-biometric');
    assert.equal(result.id, 'AQI');
    assert.equal(calls[0][1].publicKey.authenticatorSelection.authenticatorAttachment, 'platform');
    assert.equal(calls[0][1].publicKey.authenticatorSelection.userVerification, 'required');
    assert.equal(calls[1][1].publicKey.userVerification, 'required');
    assert.equal(calls[1][1].publicKey.allowCredentials[0].transports[0], 'internal');
    const unsupported = loadPasskeys(null, { native: { isNativeApp: () => true }, androidPasskeyBridge: null,
        credentials: {} });
    assert.equal((await unsupported.check('get')).reason, 'update-app');
});

test('classifyError makes browser NotReadableError retryable with clear guidance while keeping NotSupportedError non-retryable', () => {
    const androidWeb = loadPasskeys(platform(true), {
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/128.0.0.0 Mobile Safari/537.36'
    });
    const credErr = new DOMException('An unknown error occurred while talking to the credential manager.', 'NotReadableError');
    const classified = androidWeb.classifyError(credErr, 'register');
    assert.equal(classified.state, androidWeb.STATES.FAILED);
    assert.equal(classified.retryable, true);
    assert.doesNotMatch(classified.message, /unknown error occurred while talking to the credential manager/i);
    assert.doesNotMatch(classified.message, /passkey/i);
    assert.match(classified.message, /screen lock/i);

    const nativeApp = loadPasskeys(platform(true), {
        native: { isNativeApp: () => true }
    });
    const nativeClassified = nativeApp.classifyError(credErr, 'register');
    assert.equal(nativeClassified.retryable, true);
    assert.match(nativeClassified.message, /passkey service/i);

    const nativeCoded = new DOMException('raw', 'NotReadableError');
    nativeCoded.nativeBiometricCode = 'SENSOR_COMMUNICATION_FAILED';
    assert.equal(nativeApp.classifyError(nativeCoded, 'register').title, 'Sensor connection interrupted');

    const unsupported = androidWeb.classifyError(new DOMException('no hw', 'NotSupportedError'), 'register');
    assert.equal(unsupported.state, androidWeb.STATES.UNSUPPORTED);
    assert.equal(unsupported.retryable, false);
});


test('fingerprint-only requests never fall back to WebAuthn or generic biometrics', async () => {
    let browserCalls = 0;
    const credentials = { async get() { browserCalls++; }, async create() { browserCalls++; } };
    const native = {
        isNativeApp: () => true,
        getFingerprintDiagnostics: () => ({ fingerprint: { hardware: { status: 'available' },
            enrollment: { status: 'not-enrolled' }, authentication: { status: 'unavailable', mode: 'none' } } })
    };
    const passkeys = loadPasskeys(platform(true), { native, credentials });
    const options = { rpId: 'example.test', challenge: 'AQI', allowCredentials: [{ id: 'AQI' }] };
    assert.equal(passkeys.verificationMethod({ available: true, androidBridge: true }), 'device-biometric');
    await assert.rejects(passkeys.verifyCredential(options, undefined, 'fingerprint'), { name: 'NotSupportedError' });
    await assert.rejects(passkeys.registerCredential({}, undefined, 'fingerprint'), { name: 'NotSupportedError' });
    assert.equal(browserCalls, 0);
});

test('fingerprint enrollment explicitly requests the native fingerprint path', async () => {
    const bridge = new EventTarget();
    let request;
    bridge.postMessage = message => {
        request = JSON.parse(message);
        bridge.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({
            id: request.id, credential: { id: 'AQI', rawId: 'AQI', type: 'public-key',
                response: { clientDataJSON: 'AwQ', attestationObject: 'BQY' } }
        }) }));
    };
    const native = { isNativeApp: () => true, getFingerprintDiagnostics: () => ({
        fingerprint: { hardware: {}, enrollment: {}, authentication: { status: 'available', mode: 'fingerprint-only' } }
    }) };
    const passkeys = loadPasskeys(platform(true), { native, androidPasskeyBridge: bridge });
    await passkeys.registerCredential({ challenge: 'AQI', rp: { id: 'example.test' }, user: { id: 'AwQ' } },
        undefined, 'fingerprint');
    assert.equal(request.type, 'create');
    assert.equal(request.authenticationMethod, 'fingerprint');
});
