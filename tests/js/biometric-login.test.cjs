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
        AndroidDeviceBridge: androidBridgeExtra || undefined,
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
                '/webauthn.setup.options': () => setupReply,
                '/webauthn.setup.register': () => [200, { success: true, redirect: '/dashboard' }]
            };
            assert.ok(replies[url], `Unexpected request to ${url}`);
            const [status, data] = replies[url]();
            return { ok: status < 400, status, text: async () => JSON.stringify(data) };
        }
    });
    context.window = context;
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
    assert.equal(login.modal.primaryBtnText, 'Verify with biometrics');
    login.context.navigator.userActivation.isActive = true;
    login.modal.onPrimaryClick();
    await settle();
    assert.equal(login.browserRequests.length, 1);
});

test('Android sign-in sends the password only to the account endpoint alongside the device assertion', async () => {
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
        ['fingerprint', 'face', 'password']
    );
    assert.equal(login.modal.methods[0].name, 'Device biometrics');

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
    assert.deepEqual(request.publicKey.hints, ['client-device']);
    assert.equal(request.publicKey.allowCredentials[0].id, credentialId);
    assert.deepEqual(request.publicKey.allowCredentials[0].transports, ['internal']);
    assert.equal(login.browserRequests.length, 0);
    assert.deepEqual(login.redirects, []);

    login.reply({ id: request.id, assertion: signedAssertion });
    await settle();
    const submitted = login.requests.find(({ url }) => url === '/webauthn.login');
    assert.equal(submitted.body.identifier, identifier);
    assert.equal(submitted.body.current_password, 'fixture-password');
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
        ['face', 'password', 'setup_device']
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

test('an unsupported Android provider falls back to browser WebAuthn targeting internal authenticator', async () => {
    const login = createLogin();
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();
    login.reply({ id: login.nativeRequests[0].id, error: 'NotSupportedError' });
    await settle();

    assert.equal(login.browserRequests.length, 1);
    assert.equal(login.browserRequests[0].publicKey.hints[0], 'client-device');
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].id), [1, 2, 3]);
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].transports), ['internal']);
});

test('without the Android bridge browser WebAuthn targets internal platform authenticator to avoid NFC/USB chooser', async () => {
    const login = createLogin({ native: false });
    await login.context.handleBiometricLogin();
    login.select('fingerprint');
    await settle();
    await settle();

    assert.equal(login.browserRequests.length, 1);
    assert.equal(login.browserRequests[0].publicKey.hints[0], 'client-device');
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].id), [1, 2, 3]);
    assert.deepEqual(Array.from(login.browserRequests[0].publicKey.allowCredentials[0].transports), ['internal']);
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

    assert.equal(login.modal.title, 'Device biometric sign-in');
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
    assert.equal(login.modal.title, 'Device verification unavailable');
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
        ['face', 'password', 'setup_device']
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
        assert.deepEqual(Array.from(login.modal.methods, method => method.id), ['face', 'password', 'setup_device']);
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
        ['face', 'password', 'setup_device']);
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
    assert.equal(login.modal.primaryBtnText, 'Use device biometrics');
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
    assert.equal(login.modal.methods.some(m => m.id === 'setup_device'), true);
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
        ['fingerprint', 'face', 'password']
    );
});

test('sign-in choices adapt to user device hardware (Windows PC with/without camera, no-passkey PC, iPhone, Mac, Android browser)', async () => {
    // 1. Windows PC with Windows Hello and a webcam
    const winWithCam = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0',
        platformAuthenticatorAvailable: true,
        mediaDevicesList: [{ kind: 'videoinput' }]
    });
    await winWithCam.context.handleBiometricLogin();
    assert.deepEqual(Array.from(winWithCam.modal.methods, m => m.id), ['fingerprint', 'face', 'password']);
    assert.equal(winWithCam.modal.methods[0].name, 'Fingerprint or face sign-in');
    assert.match(winWithCam.modal.methods[1].desc, /webcam/i);
    assert.match(winWithCam.modal.message, /Windows PC/);

    // 2. Windows PC with Windows Hello and NO webcam -> hides Face verification
    const winNoCam = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0',
        platformAuthenticatorAvailable: true,
        mediaDevicesList: [{ kind: 'audioinput' }]
    });
    await winNoCam.context.handleBiometricLogin();
    assert.deepEqual(Array.from(winNoCam.modal.methods, m => m.id), ['fingerprint', 'password']);
    assert.equal(winNoCam.modal.methods[0].name, 'Fingerprint or face sign-in');
    assert.match(winNoCam.modal.message, /no camera detected/i);

    // 3. Desktop PC with webcam but NO Windows Hello / platform authenticator -> hides passkey option
    const pcFaceOnly = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0',
        platformAuthenticatorAvailable: false,
        mediaDevicesList: [{ kind: 'videoinput' }]
    });
    await pcFaceOnly.context.handleBiometricLogin();
    assert.deepEqual(Array.from(pcFaceOnly.modal.methods, m => m.id), ['face', 'password']);

    // 4. Desktop PC with NO platform authenticator AND NO camera -> password only
    const pcPasswordOnly = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0',
        platformAuthenticatorAvailable: false,
        mediaDevicesList: []
    });
    await pcPasswordOnly.context.handleBiometricLogin();
    assert.deepEqual(Array.from(pcPasswordOnly.modal.methods, m => m.id), ['password']);
    assert.match(pcPasswordOnly.modal.message, /no built-in biometric sensor or camera/i);

    // 5. iPhone Safari with Face ID / Touch ID + camera
    const iphone = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1',
        platformAuthenticatorAvailable: true,
        mediaDevicesList: [{ kind: 'videoinput' }]
    });
    await iphone.context.handleBiometricLogin();
    assert.deepEqual(Array.from(iphone.modal.methods, m => m.id), ['fingerprint', 'face', 'password']);
    assert.equal(iphone.modal.methods[0].name, 'Face ID / Touch ID');
    assert.match(iphone.modal.methods[1].desc, /iPhone front camera/i);

    // 6. Mac Safari with Touch ID + camera
    const mac = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) Safari/605.1.15',
        platformAuthenticatorAvailable: true,
        mediaDevicesList: [{ kind: 'videoinput' }]
    });
    await mac.context.handleBiometricLogin();
    assert.equal(mac.modal.methods[0].name, 'Touch ID / Mac sign-in');

    // 7. Android mobile browser with fingerprint/screen lock + camera
    const androidWeb = createLogin({
        native: false,
        userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/128.0.0.0 Mobile Safari/537.36',
        platformAuthenticatorAvailable: true,
        mediaDevicesList: [{ kind: 'videoinput' }]
    });
    await androidWeb.context.handleBiometricLogin();
    assert.equal(androidWeb.modal.methods[0].name, 'Android biometrics');
});
