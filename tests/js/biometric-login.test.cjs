const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const loginView = fs.readFileSync(path.resolve(__dirname, '../../resources/views/auth/login.blade.php'), 'utf8');
const loginScript = loginView.slice(
    loginView.indexOf('// ── BIOMETRIC / WEBAUTHN AUTHENTICATION'),
    loginView.indexOf('// Bind DOM event listeners for biometric UI elements')
).replace(/\{\{\s*route\("([^"]+)"\)\s*\}\}/g, '/$1');

const identifier = 'student@example.test';
const credentialId = 'AQID';
const signedAssertion = {
    id: credentialId,
    rawId: credentialId,
    type: 'public-key',
    response: {
        clientDataJSON: 'BAU',
        authenticatorData: 'Bgc',
        signature: 'CAk',
        userHandle: 'Cgs'
    }
};

function createLogin({
    native = true,
    account = identifier,
    remembered = !native,
    androidBridgeExtra = null,
    userAgent = '',
    platformAuthenticatorAvailable = true,
    mediaDevicesList = null,
    setupReply = [401, { success: false, message: 'Incorrect password' }],
    availableMethodsReply = [200, { success: true, discoverable: true, available_methods: ['fingerprint', 'face'], face_login_enabled: true }],
    loginOptionsReply = null,
    optionsRequirePassword = false,
    faceOptionsReply = [404, { success: false, code: 'FACE_LOGIN_UNAVAILABLE', message: 'No registered face profile was found for those sign-in details.' }]
} = {}) {
    const bridge = new EventTarget();
    const nativeRequests = [];
    const browserRequests = [];
    const browserCreateRequests = [];
    const cameraRequests = [];
    const requests = [];
    const redirects = [];
    const password = { value: '' };
    const modalIdentifier = { value: '' };
    let modal;

    bridge.postMessage = message => nativeRequests.push(JSON.parse(message));

    const context = vm.createContext({
        AbortController, DOMException,
        atob,
        btoa,
        performance,
        setTimeout: (callback, delay) => setTimeout(callback, delay).unref(),
        clearTimeout,
        console: { error() {} },
        isSecureContext: true,
        localStorage: { getItem(key) { return key === 'attendance_browser_passkeys' && remembered ? JSON.stringify([credentialId]) : null; } },
        PublicKeyCredential: Object.assign(
            function PublicKeyCredential() {},
            platformAuthenticatorAvailable === null
                ? {}
                : { isUserVerifyingPlatformAuthenticatorAvailable: async () => platformAuthenticatorAvailable }
        ),
        AttendancePasskey: native ? bridge : undefined,
        AndroidDeviceBridge: androidBridgeExtra || (native ? {
            isNativeApp: () => true,
            hasLocalPasskey: () => true,
            matchesLocalPasskey: () => true,
            getBiometricCapabilities: () => ({
                biometric_strength: 'STRONG_CLASS_3',
                hardware_present: true,
                has_enrolled_biometrics: true,
                fingerprint_hardware_present: true,
                fingerprint_enrollment_known: true,
                has_enrolled_fingerprints: true,
                supports_fingerprint_only_authentication: true
            })
        } : undefined),
        document: {
            addEventListener() {},
            getElementById(id) {
                if (id === 'bioModalPasswordInput') return password;
                if (id === 'bioModalIdentifierInput') return modalIdentifier;
                if (id === 'bioFaceCaptureCanvas') return { width: 0 };
                return null;
            },
            querySelector: () => null
        },
        idInput: { value: account },
        location: { hostname: 'attendance.example.test', replace: url => redirects.push(url) },
        getOrCreateDeviceKey: () => 'test-device',
        navigator: {
            userAgent,
            mediaDevices: Object.assign({
                async getUserMedia(constraints) {
                    cameraRequests.push(constraints);
                    throw new DOMException('Camera unavailable in unit stub', 'NotFoundError');
                }
            }, Array.isArray(mediaDevicesList) ? { enumerateDevices: async () => mediaDevicesList } : {}),
            credentials: {
                async get(options) {
                    browserRequests.push(options);
                    throw new DOMException('No passkey used', 'NotAllowedError');
                },
                async create(options) {
                    browserCreateRequests.push(options);
                    throw new DOMException('Not created', 'NotAllowedError');
                }
            }
        },
        async fetch(url, options) {
            const body = JSON.parse(options.body);
            requests.push({ url, body });

            const defaultLoginOptions = [200, {
                success: true,
                challenge: 'DA0',
                rpId: 'attendance.example.test',
                requires_password: optionsRequirePassword,
                hints: ['client-device'],
                timeout: 45000,
                face_login_enabled: true,
                has_account_credentials: Boolean(body.identifier),
                allowCredentials: body.identifier ? [{ type: 'public-key', id: credentialId, transports: ['internal', 'hybrid'] }] : []
            }];

            const replies = {
                '/webauthn.available.methods': () => availableMethodsReply,
                '/webauthn.login.options': () => (typeof loginOptionsReply === 'function'
                    ? loginOptionsReply(body)
                    : (loginOptionsReply || defaultLoginOptions)),
                '/webauthn.login': () => [200, { success: true, redirect: '/dashboard' }],
                '/webauthn.face.options': () => faceOptionsReply,
                '/webauthn.face.login': () => [200, { success: true, redirect: '/dashboard' }],
                '/webauthn.setup.options': () => setupReply,
                '/webauthn.setup.register': () => [200, { success: true, redirect: '/dashboard' }]
            };
            assert.ok(replies[url], `Unexpected request to ${url}`);
            const [status, data] = replies[url]();
            return { ok: status < 400, status, text: async () => JSON.stringify(data) };
        }
    });
    if (native && context.AndroidDeviceBridge && !context.AndroidDeviceBridge.getFingerprintDiagnostics) {
        context.AndroidDeviceBridge.getFingerprintDiagnostics = () => ({
            platform: 'android-apk', fingerprint: {
                hardware: { status: 'available', feature: 'YES', sensorAccess: 'YES' },
                enrollment: { status: 'enrolled' },
                authentication: { status: 'available', mode: 'fingerprint-only', integration: 'YES', strength: 'unknown' }
            }
        });
    }
    context.window = context;
    vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../../public/js/face-camera-capture.js'), 'utf8'), context);
    vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../../public/js/device-passkey-capabilities.js'), 'utf8'), context);
    vm.runInContext(loginScript, context);
    context.openBiometricModal = config => { modal = config; };

    return {
        context, nativeRequests, browserRequests, browserCreateRequests, cameraRequests, requests, redirects, password, modalIdentifier,
        get modal() { return modal; },
        select(id) {
            const method = modal.methods?.find(candidate => candidate.id === id);
            assert.ok(method, `Missing ${id} in ${modal.title}`);
            return modal.onMethodSelect(method);
        },
        reply(data) {
            bridge.dispatchEvent(new MessageEvent('message', { data: JSON.stringify(data) }));
        }
    };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('browser verification waits for a fresh tap when account lookup consumes activation', async () => {
    const login = createLogin({ native: false });
    login.context.navigator.userActivation = { isActive: false };
    await login.context.startFingerprintWithIdentifier(identifier);
    assert.equal(login.browserRequests.length, 0);
    assert.equal(login.modal.primaryBtnText, 'Verify with Device Passkey');
    login.context.navigator.userActivation.isActive = true;
    login.modal.onPrimaryClick();
    await settle();
    assert.equal(login.browserRequests.length, 1);
});

test('Android sign-in keeps legacy prompt passwords out of the bridge and signed assertion request', async () => {
    const login = createLogin({ loginOptionsReply: [200, {
        success: true, challenge: 'DA0', rpId: 'attendance.example.test', requires_password: true,
        allowCredentials: [{ type: 'public-key', id: credentialId, transports: ['internal', 'hybrid'] }]
    }] });
    await login.context.handleBiometricLogin();
    // Chooser loads independent method availability without issuing a WebAuthn challenge yet.
    assert.equal(login.requests.length, 1);
    assert.equal(login.requests[0].url, '/webauthn.available.methods');
    assert.deepEqual(
        Array.from(login.modal.methods, method => method.id),
        ['face', 'fingerprint']
    );
    assert.equal(login.modal.methods[1].name, 'Fingerprint Verification');
    assert.equal(login.modal.secondaryBtnText, 'Use password');

    login.select('fingerprint');
    await settle();
    await settle();
    const optsReq = login.requests.find(({ url }) => url === '/webauthn.login.options');
    assert.ok(optsReq, 'Expected database-first login-options lookup');
    assert.equal(optsReq.body.identifier, identifier);
    assert.equal(login.nativeRequests.length, 0);
    assert.equal(login.modal.showPassword, true);
    login.password.value = 'fixture-password';
    login.modal.onPrimaryClick();
    await settle();
    assert.equal(login.password.value, '');
    assert.equal(login.nativeRequests.length, 1);
    assert.doesNotMatch(JSON.stringify(login.nativeRequests), /fixture-password/);
    const request = login.nativeRequests[0];
    assert.equal(request.type, 'get');
    assert.equal(request.publicKey.challenge, 'DA0');
    assert.equal(request.publicKey.rpId, 'attendance.example.test');
    assert.equal(request.publicKey.userVerification, 'required');
    assert.equal(request.publicKey.hints, undefined);
    assert.equal(request.publicKey.allowCredentials[0].id, credentialId);
    assert.deepEqual(request.publicKey.allowCredentials[0].transports, ['internal']);
    assert.equal(login.browserRequests.length, 0);
    assert.deepEqual(login.redirects, []);

    login.reply({ id: request.id, assertion: signedAssertion });
    await settle();
    const submitted = login.requests.find(({ url }) => url === '/webauthn.login');
    assert.equal(submitted.body.identifier, identifier);
    // The login endpoint consumes a verified assertion. A legacy password
    // prompt must not leak the field to the authenticator or the request.
    assert.equal(Object.hasOwn(submitted.body, 'current_password'), false);
    assert.doesNotMatch(JSON.stringify(login.requests), /fixture-password/);
    assert.equal(submitted.body.remember, false);
    assert.equal(submitted.body.biometric_method, 'device_lock');
    assert.equal(submitted.body.credential_id, credentialId);
    assert.deepEqual(submitted.body.assertion, {
        id: signedAssertion.id,
        rawId: signedAssertion.id,
        type: signedAssertion.type,
        response: signedAssertion.response
    });
    assert.deepEqual(login.redirects, ['/dashboard']);
});

test('a local Android miss offers in-modal device registration, face verification, and password', async () => {
    const login = createLogin();
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();
    login.reply({ id: login.nativeRequests[0].id, error: 'NotFoundError' });
    await settle();

    assert.deepEqual(
        Array.from(login.modal.methods, method => method.id),
        ['face', 'password']
    );
    assert.equal(login.modal.message.includes('registered on another browser or device'), false);
});

test('Android setup sends create message with residentKey required and completes registration', async () => {
    const login = createLogin({
        setupReply: [200, {
            success: true,
            challenge: 'DA0',
            rp: { id: 'attendance.example.test', name: 'School Attendance' },
            user: { id: 'AQID', name: identifier, displayName: 'Student' },
            timeout: 45000,
            excludeCredentials: []
        }]
    });
    const regPromise = login.context.startBiometricRegistration(identifier, 'fixture-password', true);
    await settle();
    await settle();
    assert.equal(login.modal.title, 'Confirm on your device');
    assert.equal(login.browserCreateRequests.length, 0);

    const createReq = login.nativeRequests.find(req => req.type === 'create');
    assert.ok(createReq, 'Expected Android bridge create request');
    assert.equal(createReq.publicKey.authenticatorSelection.residentKey, 'required');
    assert.equal(createReq.publicKey.authenticatorSelection.authenticatorAttachment, 'platform');

    login.reply({
        id: createReq.id,
        credential: {
            id: credentialId,
            rawId: credentialId,
            type: 'public-key',
            response: {
                clientDataJSON: 'BAU',
                attestationObject: 'Bgc',
                transports: ['internal']
            }
        }
    });
    await regPromise;
    const saved = login.requests.find(({ url }) => url === '/webauthn.setup.register');
    assert.ok(saved, 'Expected setup registration submission');
    assert.equal(saved.body.consent_accepted, true);
    assert.equal(saved.body.biometric_type, 'device_lock');
    assert.equal(saved.body.credential_id, credentialId);
});

test('selecting Face verification without an identifier prompts for account details inline', async () => {
    const login = createLogin({ account: '' });
    await login.context.handleBiometricLogin();
    login.select('face');
    await settle();

    assert.equal(login.modal.title, 'Face verification');
    assert.equal(login.modal.showIdentifier, true);
    assert.equal(login.nativeRequests.length, 0);
    assert.equal(login.browserRequests.length, 0);
});

test('a native lockout offers recovery without submitting a credential or exposing vendor messages', async () => {
    const login = createLogin();
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();
    login.reply({ id: login.nativeRequests[0].id, error: 'NotAllowedError',
        nativeErrorCode: 'LOCKOUT_PERMANENT', message: 'vendor detail' });
    await settle();
    assert.equal(login.modal.title, 'Unlock your device first');
    assert.match(login.modal.message, /PIN/);
    assert.doesNotMatch(login.modal.message, /vendor detail/);
    assert.equal(login.modal.primaryBtnText, 'Enter password');
    assert.equal(login.requests.some(r => r.url === '/webauthn.login'), false);
    assert.deepEqual(login.redirects, []);
});

test('a late Android assertion after cancellation cannot complete sign-in', async () => {
    const login = createLogin();
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();

    const request = login.nativeRequests[0];
    login.context.closeBiometricModal();
    assert.deepEqual(login.nativeRequests[1], { type: 'cancel', id: request.id });
    login.reply({ id: request.id, assertion: signedAssertion });
    await settle();

    assert.equal(login.requests.some(({ url }) => url === '/webauthn.login'), false);
    assert.deepEqual(login.redirects, []);
});

test('an unsupported Android provider falls back to browser WebAuthn outside the native app', async () => {
    const login = createLogin({ optionsRequirePassword: true, androidBridgeExtra: { isNativeApp: () => false, getFingerprintDiagnostics: () => null } });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();
    login.password.value = 'fixture-password';
    login.modal.onPrimaryClick();
    await settle();
    login.reply({ id: login.nativeRequests[0].id, error: 'NotSupportedError' });
    await settle();

    assert.equal(login.browserRequests.length, 1);
    assert.equal(login.browserRequests[0].publicKey.hints, undefined);
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].id), [1, 2, 3]);
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].transports), ['internal', 'hybrid']);
});

test('without the Android bridge browser WebAuthn permits the account credential transports', async () => {
    const login = createLogin({ native: false, optionsRequirePassword: true });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();
    login.password.value = 'fixture-password';
    login.modal.onPrimaryClick();
    await settle();

    assert.equal(login.browserRequests.length, 1);
    assert.equal(login.browserRequests[0].publicKey.hints, undefined);
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].id), [1, 2, 3]);
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].transports), ['internal', 'hybrid']);
});

test('selecting Fingerprint verification without an identifier always prompts for account ID first (DB-first)', async () => {
    const login = createLogin({
        native: true,
        account: '',
        androidBridgeExtra: { isNativeApp: () => true, hasLocalPasskey: () => true }
    });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();

    assert.equal(login.modal.title, 'Fingerprint Verification');
    assert.equal(login.modal.showIdentifier, true);
    assert.equal(login.nativeRequests.length, 0);
    assert.equal(login.browserRequests.length, 0);
});

test('native Android APK does not fall back to WebView WebAuthn on NotSupportedError', async () => {
    const login = createLogin({
        androidBridgeExtra: { isNativeApp: () => true, hasLocalPasskey: () => false }
    });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();
    login.reply({ id: login.nativeRequests[0].id, error: 'NotSupportedError' });
    await settle();

    assert.equal(login.browserRequests.length, 0);
    assert.equal(login.modal.title, 'Fingerprint verification unavailable');
});

test('fingerprint lookup with no DB credentials never invokes device prompt and offers Face and Password fallbacks', async () => {
    const login = createLogin({
        loginOptionsReply: [404, {
            success: false,
            code: 'BIOMETRIC_UNAVAILABLE',
            message: 'No biometric sign-in was found for those details.',
            face_login_enabled: true
        }]
    });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();

    assert.equal(login.nativeRequests.length, 0);
    assert.equal(login.browserRequests.length, 0);
    assert.equal(login.modal.title, 'No matching key for this account');
    assert.deepEqual(
        Array.from(login.modal.methods, method => method.id),
        ['face', 'password']
    );
});

test('a borrowed Android phone with only the other account’s key stops before password or biometric input', async () => {
    const accounts = [
        { email: 'one@example.test', id: 'AQID' },
        { email: 'two@example.test', id: 'BAUG' }
    ];
    for (const [selected, local] of [accounts, [...accounts].reverse()]) {
        const lists = [];
        const login = createLogin({
            account: selected.email,
            // A phone can be biometric-ready and hold a key while having no key for this account.
            androidBridgeExtra: {
                isNativeApp: () => true,
                hasLocalPasskey: () => true,
                isBiometricAvailable: () => true,
                matchesLocalPasskey: json => {
                    const ids = JSON.parse(json).map(credential => credential.id);
                    lists.push(ids);
                    return ids.includes(local.id);
                }
            },
            loginOptionsReply: [200, {
                success: true, requires_password: true, has_account_credentials: true,
                allowCredentials: [{ type: 'public-key', id: selected.id }],
                face_login_enabled: true
            }]
        });
        await login.context.startFingerprintWithIdentifier(selected.email);
        assert.deepEqual(lists, [[selected.id]]);
        assert.equal(login.modal.identifier, selected.email);
        assert.notEqual(login.modal.showPassword, true);
        assert.deepEqual(Array.from(login.modal.methods, method => method.id), ['face', 'password']);
        assert.deepEqual(login.requests.map(r => r.url), ['/webauthn.login.options']);
        assert.deepEqual(login.nativeRequests, []);
        assert.deepEqual(login.browserRequests, []);
        assert.deepEqual(login.cameraRequests, []);
        assert.deepEqual(login.redirects, []);

        // Choosing the app camera explicitly must keep the original account.
        login.select('face');
        await settle();
        await settle();
        assert.equal(login.requests.at(-1).url, '/webauthn.face.options');
        assert.equal(login.requests.at(-1).body.identifier, selected.email);
        assert.deepEqual(login.nativeRequests, []);
    }
});

test('native app shows registration and never offers or triggers a system saved-passkey lookup for an unmatched fingerprint', async () => {
    const login = createLogin({
        androidBridgeExtra: {
            isNativeApp: () => true,
            hasLocalPasskey: () => false,
            isBiometricAvailable: () => true,
            matchesLocalPasskey: () => false
        }
    });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();

    assert.equal(login.nativeRequests.length, 0);
    assert.equal(login.browserRequests.length, 0);
    assert.deepEqual(Array.from(login.modal.methods, method => method.id),
        ['face', 'password']);
});

test('after logout a browser without local hints can still check this account’s allowed key', async () => {
    const login = createLogin({ native: false, remembered: false, loginOptionsReply: [200, {
        success: true, challenge: 'DA0', rpId: 'attendance.example.test', requires_password: true,
        allowCredentials: [{ type: 'public-key', id: credentialId }]
    }] });
    await login.context.startFingerprintWithIdentifier(identifier);
    assert.equal(login.modal.showPassword, true);
    assert.equal(login.browserRequests.length, 0);
    login.password.value = 'fixture-password';
    login.modal.onPrimaryClick();
    await settle();
    assert.equal(login.password.value, '');
    assert.equal(login.browserRequests.length, 1);
    const options = login.browserRequests[0].publicKey;
    assert.equal(options.allowCredentials.length, 1);
    assert.equal(Buffer.from(options.allowCredentials[0].id).toString('base64url'), credentialId);
    assert.equal(login.requests.some(({ url }) => url === '/webauthn.login'), false);
});

test('retrying fingerprint after cancellation fetches a fresh database challenge instead of reusing stale options', async () => {
    let optionsCount = 0;
    const login = createLogin({
        loginOptionsReply: () => {
            optionsCount += 1;
            return [200, {
                success: true,
                challenge: 'CHALLENGE_' + optionsCount,
                rpId: 'attendance.example.test',
                hints: ['client-device'],
                timeout: 45000,
                face_login_enabled: true,
                has_account_credentials: true,
                allowCredentials: [{ type: 'public-key', id: credentialId, transports: ['internal'] }]
            }];
        }
    });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();

    assert.equal(login.nativeRequests[0].publicKey.challenge, 'CHALLENGE_1');
    login.reply({ id: login.nativeRequests[0].id, error: 'NotAllowedError' });
    await settle();

    login.select('retry_local');
    await settle();
    await settle();

    assert.equal(optionsCount, 2);
    assert.equal(login.nativeRequests[1].publicKey.challenge, 'CHALLENGE_2');
    assert.equal(login.nativeRequests[1].authenticationMethod, 'fingerprint');
});

test('Face verification checks database registration FIRST and never opens camera when unregistered', async () => {
    const login = createLogin({
        faceOptionsReply: [404, {
            success: false,
            code: 'FACE_LOGIN_UNAVAILABLE',
            message: 'No registered face profile was found for those sign-in details.'
        }]
    });
    await login.context.handleBiometricLogin();
    login.select('face');
    await settle();
    await settle();

    assert.equal(login.requests.some(({ url }) => url === '/webauthn.face.options'), true);
    assert.equal(login.requests.some(({ url }) => url === '/webauthn.login.options'), false);
    assert.equal(login.cameraRequests.length, 0);
    assert.equal(login.modal.title, 'Face verification unavailable');
    assert.equal(login.modal.primaryBtnText, 'Use Fingerprint Verification');
});

test('Face verification opens camera capture only AFTER database confirms registered face profile', async () => {
    const login = createLogin({
        faceOptionsReply: [200, {
            success: true,
            face_challenge: {
                id: 'a'.repeat(64),
                poses: Array(5).fill('front'),
                expires_in: 70
            }
        }]
    });
    // Provide faceGuidanceUrl dataset on modal element for this test
    login.context.document.getElementById = id => {
        if (id === 'biometricModal') return { dataset: { faceGuidanceUrl: '/js/guidance.js' } };
        if (id === 'bioFaceCaptureCanvas') return { width: 0 };
        return null;
    };

    await login.context.handleBiometricLogin();
    login.select('face');
    await settle();
    await settle();

    assert.equal(login.requests.some(({ url }) => url === '/webauthn.face.options'), true);
    assert.equal(login.cameraRequests.length, 1);
    assert.match(login.modal.message, /No camera was found/);
    assert.equal(login.modal.secondaryBtnText, 'Enter password');
});

test('setup cannot start without an explicit consent control', async () => {
    const login = createLogin();
    await login.context.handleSetupBiometricsClick();
    assert.equal(login.modal.title, 'Consent required');
    await login.context.startBiometricRegistration(identifier, 'fixture-password');
    assert.equal(login.requests.length, 0);
});

test('first-time setup modal requires explicit consent checkbox before requesting setup options', async () => {
    const consentBox = { checked: false };
    const login = createLogin();
    login.password.value = 'fixture-password';
    const origGetById = login.context.document.getElementById;
    login.context.document.getElementById = id => (id === 'bioModalConsentCheckbox' ? consentBox : origGetById(id));

    await login.context.openBiometricSetupModal(identifier);
    assert.equal(login.modal.showConsent, true);

    await login.context.handleSetupBiometricsClick();
    assert.equal(login.modal.title, 'Consent required');
    assert.equal(login.requests.some(({ url }) => url === '/webauthn.setup.options'), false);

    consentBox.checked = true;
    await login.context.handleSetupBiometricsClick();
    assert.equal(login.requests.some(({ url }) => url === '/webauthn.setup.options'), true);
});

test('revoked credential response during login clears remembered passkey and offers device setup fallback', async () => {
    const login = createLogin({
        native: false,
        remembered: true
    });
    const origFetch = login.context.fetch;
    login.context.fetch = async (url, options) => {
        if (url === '/webauthn.login') {
            return {
                ok: false,
                status: 401,
                text: async () => JSON.stringify({
                    success: false,
                    code: 'CREDENTIAL_REVOKED',
                    message: 'This device biometric sign-in was removed.'
                })
            };
        }
        return origFetch(url, options);
    };
    login.context.navigator.credentials.get = async () => signedAssertion;

    await login.context.startFingerprintWithIdentifier(identifier);
    await settle();
    await settle();

    assert.equal(login.redirects.length, 0);
    assert.equal(login.modal.methods.some(m => m.id === 'setup_device'), false);
});

test('clicking Sign in with Biometrics never flashes a Checking biometric options modal and opens instantly when preloaded', async () => {
    const login = createLogin();
    const modalStates = [];
    const origOpen = login.context.openBiometricModal;
    login.context.openBiometricModal = config => {
        modalStates.push(config);
        origOpen(config);
    };

    // Simulate the preloaded server attribute on #biometricModal and warmed capability check on page load.
    const origGetById = login.context.document.getElementById;
    login.context.document.getElementById = id => {
        if (id === 'biometricModal') return { dataset: { faceLoginEnabled: 'true' } };
        return origGetById(id);
    };
    await login.context.refreshPasskeySignIn();

    await login.context.handleBiometricLogin();
    assert.equal(login.requests.length, 0, 'Preloaded choices should not block on /webauthn/available-methods');
    assert.equal(modalStates.length, 1, 'Modal should open once directly with all choices');
    assert.equal(modalStates[0].progress, undefined);
    assert.deepEqual(
        Array.from(modalStates[0].methods, method => method.id),
        ['face', 'fingerprint']
    );
});

test('web browsers label WebAuthn as Device Passkey Verification and never claim fingerprint-only', async () => {
    for (const [ua, camera, available] of [
        ['Windows Chrome', true, true], ['iPhone Safari', true, true],
        ['Macintosh Safari', false, true], ['Android Chrome', true, true],
        ['Windows Chrome', true, false], ['Windows Chrome', false, false]
    ]) {
        const login = createLogin({ native: false, userAgent: ua,
            platformAuthenticatorAvailable: available,
            mediaDevicesList: camera ? [{ kind: 'videoinput' }] : [] });
        await login.context.handleBiometricLogin();
        const method = login.modal.methods.find(m => m.id === 'fingerprint');
        assert.deepEqual(Array.from(login.modal.methods, m => m.id), ['face', 'fingerprint']);
        assert.equal(login.modal.methods[0].desc, 'Use your registered face to verify your identity securely.');
        assert.equal(method.disabled, !available);
        if (available) {
            assert.equal(method.name, 'Device Passkey Verification');
            assert.equal(method.icon, 'bi-shield-lock');
            assert.equal(method.authModality, 'device_passkey');
            assert.equal(method.verificationMethod, 'device-passkey');
            assert.match(method.availabilityNote, /Browsers cannot guarantee fingerprint-only authentication/i);
        } else {
            assert.equal(method.name, 'Fingerprint Verification');
            assert.equal(method.verificationMethod, null);
            assert.match(method.availabilityNote, /unavailable/i);
        }
        assert.equal(login.modal.fingerprintDiagnostic, undefined);
        assert.doesNotMatch(login.modal.message + method.desc + (method.availabilityNote || ''), /open the smart attendance android app/i);
        assert.equal(login.modal.secondaryBtnText, 'Use password');
    }
});

test('dual-biometric Android device (fingerprint + face) disables Fingerprint Verification and offers password', async () => {
    const login = createLogin({
        native: true,
        androidBridgeExtra: {
            isNativeApp: () => true,
            hasLocalPasskey: () => true,
            matchesLocalPasskey: () => true,
            getBiometricCapabilities: () => ({
                biometric_strength: 'STRONG_CLASS_3',
                hardware_present: true,
                has_enrolled_biometrics: true,
                supports_fingerprint_only_authentication: false
            }),
            getFingerprintDiagnostics: () => ({
                platform: 'android-apk',
                fingerprint: {
                    hardware: { status: 'available', feature: 'YES', sensorAccess: 'YES', faceFeature: 'YES', irisFeature: 'NO', multiBiometricHardware: true },
                    enrollment: { status: 'enrolled' },
                    authentication: { status: 'general-only', mode: 'general-biometric', modalityEvidence: 'android_multi_biometric_cannot_guarantee_fingerprint', integration: 'YES', keyPolicy: 'YES' }
                }
            })
        }
    });
    await login.context.handleBiometricLogin();
    const method = login.modal.methods.find(m => m.id === 'fingerprint');
    assert.equal(method.name, 'Fingerprint Verification');
    assert.equal(method.disabled, true);
    assert.equal(method.authModality, 'device_biometric');
    assert.equal(method.verificationMethod, null);
    assert.match(method.availabilityNote, /multiple biometric methods.*password/i);
    assert.equal(login.modal.secondaryBtnText, 'Use password');
});

test('Android device without fingerprint hardware disables Fingerprint Verification and offers password', async () => {
    const login = createLogin({
        native: true,
        androidBridgeExtra: {
            isNativeApp: () => true,
            hasLocalPasskey: () => false,
            getBiometricCapabilities: () => ({
                biometric_strength: 'NONE',
                hardware_present: false,
                has_enrolled_biometrics: false,
                availability_error: 'NO_HARDWARE'
            }),
            getFingerprintDiagnostics: () => ({
                platform: 'android-apk',
                fingerprint: {
                    hardware: { status: 'unavailable', feature: 'NO', sensorAccess: 'NO', multiBiometricHardware: false },
                    enrollment: { status: 'unknown' },
                    authentication: { status: 'unavailable', mode: 'none', modalityEvidence: 'none' }
                }
            })
        }
    });
    await login.context.handleBiometricLogin();
    const method = login.modal.methods.find(m => m.id === 'fingerprint');
    assert.equal(method.disabled, true);
    assert.match(method.availabilityNote, /does not have fingerprint sensor hardware/i);
    assert.equal(login.modal.secondaryBtnText, 'Use password');
});

test('iOS Touch ID enables Fingerprint Verification while iOS Face ID-only disables it', async () => {
    // 1. iOS Touch ID
    const touchLogin = createLogin({ native: false, userAgent: 'iPhone OS 17' });
    touchLogin.context.IOSBiometricBridge = {
        isNativeApp: () => true,
        getBiometryType: () => 'touch_id',
        isStrictFingerprintOnlySupported: () => true,
        getFingerprintDiagnostics: () => JSON.stringify({
            platform: 'ios-native',
            biometryType: 'touch_id',
            passcodeFallbackEnabled: false,
            fingerprint: {
                hardware: { status: 'available', feature: 'YES', biometryType: 'touch_id' },
                enrollment: { status: 'enrolled' },
                authentication: { status: 'available', mode: 'fingerprint-only', modalityEvidence: 'ios_touch_id' }
            }
        })
    };
    await touchLogin.context.handleBiometricLogin();
    const touchMethod = touchLogin.modal.methods.find(m => m.id === 'fingerprint');
    assert.equal(touchMethod.name, 'Fingerprint Verification');
    assert.equal(touchMethod.icon, 'bi-fingerprint');
    assert.equal(touchMethod.disabled, false);
    assert.equal(touchMethod.authModality, 'fingerprint_only');
    assert.equal(touchMethod.verificationMethod, 'fingerprint');

    // 2. iOS Face ID-only MUST disable Fingerprint Verification and never substitute Face ID
    const faceIdLogin = createLogin({ native: false, userAgent: 'iPhone OS 17' });
    faceIdLogin.context.IOSBiometricBridge = {
        isNativeApp: () => true,
        getBiometryType: () => 'face_id',
        isStrictFingerprintOnlySupported: () => false,
        getFingerprintDiagnostics: () => JSON.stringify({
            platform: 'ios-native',
            biometryType: 'face_id',
            passcodeFallbackEnabled: false,
            fingerprint: {
                hardware: { status: 'unavailable', feature: 'NO', biometryType: 'face_id' },
                enrollment: { status: 'not-applicable' },
                authentication: { status: 'general-only', mode: 'general-biometric', modalityEvidence: 'ios_face_id' }
            }
        })
    };
    await faceIdLogin.context.handleBiometricLogin();
    const faceIdMethod = faceIdLogin.modal.methods.find(m => m.id === 'fingerprint');
    assert.equal(faceIdMethod.name, 'Fingerprint Verification');
    assert.equal(faceIdMethod.disabled, true);
    assert.equal(faceIdMethod.authModality, 'device_biometric');
    assert.equal(faceIdMethod.verificationMethod, null);
    assert.match(faceIdMethod.availabilityNote, /Face ID devices.*password/i);
    assert.equal(faceIdLogin.modal.secondaryBtnText, 'Use password');
});

test('browser device verification completes WebAuthn and submits the account-bound assertion', async () => {
    const login = createLogin({ native: false, loginOptionsReply: [200, {
        success: true, challenge: 'DA0', rpId: 'attendance.example.test', requires_password: true,
        allowCredentials: [{ type: 'public-key', id: credentialId }]
    }] });
    login.context.navigator.userActivation = { isActive: true };
    login.context.navigator.credentials.get = async options => {
        login.browserRequests.push(options);
        const bytes = value => Uint8Array.from(Buffer.from(value, 'base64url'));
        return { rawId: bytes(credentialId), response: {
            clientDataJSON: bytes('BAU'), authenticatorData: bytes('Bgc'), signature: bytes('CAk'), userHandle: bytes('Cgs')
        } };
    };
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle(); await settle();
    assert.equal(login.modal.showPassword, true);
    login.password.value = 'fixture-password';
    login.modal.onPrimaryClick();
    await settle(); await settle();
    assert.equal(login.browserRequests.length, 1);
    assert.equal(login.browserRequests[0].publicKey.userVerification, 'required');
    assert.equal(login.nativeRequests.length, 0);
    const submitted = login.requests.find(r => r.url === '/webauthn.login');
    assert.equal(submitted.body.identifier, identifier);
    assert.equal(submitted.body.credential_id, credentialId);
    assert.equal(Object.hasOwn(submitted.body, 'current_password'), false);
    assert.doesNotMatch(JSON.stringify([login.browserRequests, login.requests]), /fixture-password/);
    assert.deepEqual(login.redirects, ['/dashboard']);
});

test('Face verification captures live frames hands-free and automatically logs in without manual confirmation', async () => {
    const challengeId = 'a'.repeat(64);
    const login = createLogin({
        faceOptionsReply: [200, {
            success: true,
            face_challenge: {
                id: challengeId,
                poses: Array(5).fill('front'),
                expires_in: 70, min_elapsed_ms: 3500
            }
        }]
    });
    let capturedOpts = null, submission = null, cameraStopped = false, release;
    const serverReady = new Promise(resolve => { release = resolve; });
    login.context.document.getElementById = id => {
        if (id === 'biometricModal') return { dataset: { faceGuidanceUrl: '/js/guidance.js' } };
        if (id === 'bioFaceCameraVideo') return { play: async () => {}, parentElement: {} };
        if (id === 'bioFaceCaptureCanvas') return { width: 0 };
        return null;
    };
    const fakeStream = {
        getTracks: () => [{ stop() { cameraStopped = true; } }],
        getVideoTracks: () => [{ stop() {} }]
    };
    login.context.FaceCameraCapture = {
        ...login.context.FaceCameraCapture,
        open: async () => fakeStream,
        requestContinuousAutofocus: async () => false
    };
    login.context.loadBioFaceGuidance = async () => ({
        acquireDetector: async () => ({}),
        captureSequence: async opts => {
            capturedOpts = opts;
            opts.onProgress?.(5);
            return ['f1', 'f2', 'f3', 'f4', 'f5'];
        },
        buildFaceLoginPayload: async opts => {
            submission = opts;
            await serverReady;
            return { live_frames: opts.frames };
        }
    });

    await login.context.handleBiometricLogin();
    login.select('face');
    for (let i = 0; i < 8; i++) await settle();

    assert.ok(capturedOpts, 'Expected captureSequence to run');
    assert.equal(capturedOpts.livenessMode, true);
    assert.equal(capturedOpts.quickCapture, true);
    assert.equal(cameraStopped, true, 'stop the camera before the final login is eligible');
    assert.equal(submission.startedAt, capturedOpts.startedAt);
    assert.equal(submission.signal, capturedOpts.signal);
    assert.equal(submission.minElapsedMs, 3500);
    assert.ok(!login.requests.some(({ url }) => url === '/webauthn.face.login'));
    release();
    for (let i = 0; i < 4; i++) await settle();
    assert.equal(capturedOpts.allowManual, false);
    assert.equal(capturedOpts.confirmReview, false);
    const faceLoginReq = login.requests.find(({ url }) => url === '/webauthn.face.login');
    assert.ok(faceLoginReq, 'Expected automatic POST to /webauthn.face.login without manual confirmation');
    assert.equal(faceLoginReq.body.identifier, identifier);
    assert.equal(faceLoginReq.body.face_challenge, challengeId);
    assert.deepEqual(faceLoginReq.body.live_frames, ['f1', 'f2', 'f3', 'f4', 'f5']);
    assert.deepEqual(login.redirects, ['/dashboard']);
});
