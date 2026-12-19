(function () {
    'use strict';

    var BROWSER_PASSKEYS_STORAGE_KEY = 'attendance_browser_passkeys';
    var browserFallback = { create: false, get: false };
    var nativeCreateUnsupported = false;

    var STATES = Object.freeze({
        LOCKED: 'locked',
        CHECKING: 'checking',
        READY: 'ready',
        AWAITING_DEVICE: 'awaiting_device',
        VERIFYING_SERVER: 'verifying_server',
        REGISTRATION_SUCCESS: 'registration_success',
        VERIFICATION_SUCCESS: 'verification_success',
        FAILED: 'failed',
        CANCELLED: 'cancelled',
        UNSUPPORTED: 'unsupported',
        NO_CREDENTIAL: 'no_credential',
        NETWORK_ERROR: 'network_error',
        DUPLICATE: 'duplicate',
        EXPIRED: 'expired'
    });

    function normalizePasskeyId(id) {
        return String(id || '').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function decodeBase64Url(value) {
        var normalized = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
        var pad = normalized.length % 4;
        if (pad) normalized += '='.repeat(4 - pad);
        var binary = atob(normalized);
        return Uint8Array.from(binary, function (char) { return char.charCodeAt(0); });
    }

    function encodeBase64Url(value) {
        if (typeof value === 'string') return normalizePasskeyId(value);
        var bytes = value instanceof Uint8Array ? value : new Uint8Array(value);
        var binary = '';
        for (var i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return normalizePasskeyId(btoa(binary));
    }

    function hasAndroidPasskeyBridge() {
        var bridge = window.AttendancePasskey;
        return Boolean(
            window.isSecureContext
            && bridge
            && typeof bridge.postMessage === 'function'
            && typeof bridge.addEventListener === 'function'
        );
    }

    function detectPlatform() {
        var ua = String((typeof navigator !== 'undefined' && navigator.userAgent) || '');
        var lower = ua.toLowerCase();
        var nativeApp = Boolean(window.AndroidDeviceBridge?.isNativeApp?.());

        var os = 'unknown';
        if (nativeApp || lower.indexOf('android') !== -1) os = 'android';
        else if (lower.indexOf('iphone') !== -1 || lower.indexOf('ipad') !== -1 || lower.indexOf('ipod') !== -1) os = 'ios';
        else if (lower.indexOf('macintosh') !== -1 || lower.indexOf('mac os x') !== -1) os = 'macos';
        else if (lower.indexOf('windows') !== -1) os = 'windows';
        else if (lower.indexOf('cros') !== -1) os = 'chromeos';
        else if (lower.indexOf('linux') !== -1) os = 'linux';

        var browser = 'unknown';
        if (nativeApp) browser = 'android-app';
        else if (lower.indexOf('edg/') !== -1 || lower.indexOf('edga/') !== -1 || lower.indexOf('edgios/') !== -1) browser = 'edge';
        else if (lower.indexOf('firefox') !== -1 || lower.indexOf('fxios') !== -1) browser = 'firefox';
        else if (lower.indexOf('chrome') !== -1 || lower.indexOf('crios') !== -1) browser = 'chrome';
        else if (lower.indexOf('safari') !== -1) browser = 'safari';

        var osLabelMap = {
            android: nativeApp ? 'Android App' : 'Android Device',
            ios: lower.indexOf('ipad') !== -1 ? 'iPad' : 'iPhone',
            macos: 'Mac',
            windows: 'Windows PC',
            chromeos: 'Chromebook',
            linux: 'Linux Device',
            unknown: 'This Device'
        };
        var browserLabelMap = {
            'android-app': 'Smart Attendance App',
            edge: 'Edge',
            firefox: 'Firefox',
            chrome: 'Chrome',
            safari: 'Safari',
            unknown: 'Browser'
        };

        var defaultDeviceName = nativeApp
            ? 'Android App'
            : (browser !== 'unknown' && os !== 'unknown'
                ? browserLabelMap[browser] + ' on ' + osLabelMap[os]
                : osLabelMap[os]);

        return {
            os: os,
            browser: browser,
            nativeApp: nativeApp,
            osLabel: osLabelMap[os],
            browserLabel: browserLabelMap[browser],
            defaultDeviceName: defaultDeviceName
        };
    }

    function requestAndroidPasskey(type, publicKeyOptions, signal, authenticationMethod) {
        if (!hasAndroidPasskeyBridge()) {
            return null;
        }
        var bridge = window.AttendancePasskey;

        return new Promise(function (resolve, reject) {
            if (signal && signal.aborted) {
                reject(new DOMException('Passkey request aborted.', 'AbortError'));
                return;
            }

            var id = 'apk_' + type + '_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10);
            var timeoutMs = type === 'enroll' ? 5000 : Math.min(Math.max(Number(publicKeyOptions && publicKeyOptions.timeout) || 60000, 15000), 120000) + 5000;
            var timer = setTimeout(function () {
                cleanup();
                try { bridge.postMessage(JSON.stringify({ id: id, type: 'cancel' })); } catch (_) {}
                reject(new DOMException('Passkey request timed out.', 'TimeoutError'));
            }, timeoutMs);

            function cleanup() {
                clearTimeout(timer);
                bridge.removeEventListener('message', onMessage);
                if (signal) signal.removeEventListener('abort', onAbort);
            }

            function onAbort() {
                cleanup();
                try {
                    bridge.postMessage(JSON.stringify({ id: id, type: 'cancel' }));
                } catch (_) {
                    // Ignore bridge teardown errors.
                }
                reject(new DOMException('Passkey request aborted.', 'AbortError'));
            }

            function onMessage(event) {
                var payload;
                try {
                    payload = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
                } catch (_) {
                    return;
                }
                if (!payload || payload.id !== id) return;
                cleanup();

                if (type === 'enroll') {
                    resolve(payload.opened === true);
                    return;
                }
                var credential = payload.credential || payload.assertion;
                if (payload.error || !credential) {
                    var errName = payload.error || 'UnknownError';
                    var issue = nativeIssue(payload.nativeErrorCode);
                    var nativeError = new DOMException(issue?.[2] || 'Android device authentication could not be completed.', errName);
                    if (payload.nativeErrorCode) nativeError.nativeBiometricCode = payload.nativeErrorCode;
                    reject(nativeError);
                    return;
                }
                resolve(credential);
            }

            bridge.addEventListener('message', onMessage);
            if (signal) signal.addEventListener('abort', onAbort, { once: true });

            try {
                var request = {
                    id: id,
                    type: type,
                    publicKey: publicKeyOptions
                };
                if (type === 'get' || type === 'create') {
                    request.authenticationMethod = authenticationMethod === 'fingerprint'
                        ? 'fingerprint'
                        : 'device-biometric';
                }
                bridge.postMessage(JSON.stringify(request));
            } catch (err) {
                cleanup();
                reject(err);
            }
        });
    }

    function getRememberedBrowserPasskeys() {
        try {
            var raw = window.localStorage && window.localStorage.getItem(BROWSER_PASSKEYS_STORAGE_KEY);
            if (!raw) return [];
            var parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed.filter(Boolean) : [];
        } catch (_) {
            return [];
        }
    }

    function rememberBrowserPasskey(credentialId) {
        var clean = normalizePasskeyId(credentialId);
        if (!clean) return;
        try {
            if (!window.localStorage) return;
            var current = getRememberedBrowserPasskeys().filter(function (id) {
                return id !== clean;
            });
            current.unshift(clean);
            window.localStorage.setItem(BROWSER_PASSKEYS_STORAGE_KEY, JSON.stringify(current.slice(0, 20)));
        } catch (_) {
            // Ignore private-mode storage restrictions.
        }
    }

    function forgetBrowserPasskey(credentialId) {
        var clean = normalizePasskeyId(credentialId);
        if (!clean) return;
        try {
            if (!window.localStorage) return;
            var remaining = getRememberedBrowserPasskeys().filter(function (id) {
                return id !== clean;
            });
            window.localStorage.setItem(BROWSER_PASSKEYS_STORAGE_KEY, JSON.stringify(remaining));
        } catch (_) {
            // Ignore private-mode storage restrictions.
        }
    }

    function hasRememberedBrowserPasskey(allowCredentials) {
        var stored = getRememberedBrowserPasskeys();
        if (stored.length === 0) return false;
        if (!Array.isArray(allowCredentials) || allowCredentials.length === 0) return true;
        return allowCredentials.some(function (cred) {
            return cred && cred.id && stored.indexOf(normalizePasskeyId(cred.id)) !== -1;
        });
    }

    function usesAndroid(operation, options) {
        options = options || {};
        if (browserFallback[operation] || (operation === 'create' && nativeCreateUnsupported)
            || !hasAndroidPasskeyBridge()) return false;
        var native = window.AndroidDeviceBridge;
        if (operation === 'create') {
            return true;
        }
        if (native?.isNativeApp?.()) {
            // A browser credential may have been enrolled while the native
            // biometric provider was unavailable. Route it to the same provider.
            var allowedInApp = options.allowCredentials || [];
            if (typeof navigator !== 'undefined' && typeof navigator.credentials?.get === 'function'
                && allowedInApp.length && hasRememberedBrowserPasskey(allowedInApp)
                && native.matchesLocalPasskey?.(JSON.stringify(allowedInApp)) === false) {
                return false;
            }
            return true;
        }
        var allowed = options.allowCredentials || [];
        if (typeof navigator !== 'undefined' && typeof navigator.credentials?.get === 'function' && hasRememberedBrowserPasskey(allowed)) {
            return Boolean(native?.matchesLocalPasskey?.(JSON.stringify(allowed)));
        }
        return true;
    }

    // WebAuthn verifies the user with the platform's chosen method. Browsers do
    // not disclose whether that method was a fingerprint, face, or screen lock.
    function fingerprintDiagnostics() {
        try {
            var raw = window.AndroidDeviceBridge?.getFingerprintDiagnostics?.();
            var result = typeof raw === 'string' ? JSON.parse(raw) : raw;
            return result?.fingerprint?.hardware && result.fingerprint.enrollment &&
                result.fingerprint.authentication ? result : null;
        } catch (_) { return null; }
    }

    function fingerprintAvailable() {
        var auth = fingerprintDiagnostics()?.fingerprint?.authentication;
        return auth?.status === 'available' && auth.mode === 'fingerprint-only';
    }

    function verificationMethod(capability) {
        if (!capability?.available) return null;
        var diagnostic = capability.androidBridge ? fingerprintDiagnostics() : null;
        var auth = diagnostic?.fingerprint?.authentication;
        return auth?.status === 'available' && auth.mode === 'fingerprint-only'
            ? 'fingerprint' : 'device-biometric';
    }

    function resolveVerificationMethod(method, options) {
        // An explicit fingerprint request must never be downgraded to a browser prompt.
        return method || 'device-biometric';
    }

    function needsRegistrationChoice(options) {
        // Browser storage is only a routing hint. After logout or on a new
        // browser, let the authenticator check the server's account allow list.
        if (!usesAndroid('get', options)) return false;
        var allowed = options?.allowCredentials;
        if (!Array.isArray(allowed) || !allowed.length) return true;
        return window.AndroidDeviceBridge?.matchesLocalPasskey?.(JSON.stringify(allowed)) === false;
    }

    function needsTap(operation, options) {
        if (operation === 'get' && needsRegistrationChoice(options)) return false;
        return !usesAndroid(operation, options) && typeof navigator !== 'undefined' && navigator.userActivation?.isActive === false;
    }

    function localCredentials(descriptors, forBrowser) {
        return (descriptors || []).map(function (item) {
            return {
                type: 'public-key',
                id: forBrowser ? decodeBase64Url(item.id) : item.id,
                transports: ['internal']
            };
        });
    }

    async function registerCredential(options, signal, authenticationMethod) {
        if (authenticationMethod === 'fingerprint' && (!usesAndroid('create') || !fingerprintAvailable())) {
            throw new DOMException('Fingerprint-only registration is unavailable.', 'NotSupportedError');
        }
        var android = usesAndroid('create');
        var publicKey = {
            rp: options.rp,
            user: Object.assign({}, options.user, {
                id: android ? options.user.id : decodeBase64Url(options.user.id)
            }),
            challenge: android ? options.challenge : decodeBase64Url(options.challenge),
            pubKeyCredParams: options.pubKeyCredParams || [
                { type: 'public-key', alg: -7 },
                { type: 'public-key', alg: -257 }
            ],
            excludeCredentials: localCredentials(options.excludeCredentials, !android),
            attestation: 'none',
            hints: ['client-device'],
            timeout: options.timeout || 60000,
            authenticatorSelection: {
                authenticatorAttachment: 'platform',
                userVerification: 'required',
                residentKey: android ? 'required' : 'preferred',
                requireResidentKey: android
            }
        };

        var credential;
        if (android) {
            if (publicKey.excludeCredentials.length
                && window.AndroidDeviceBridge?.matchesLocalPasskey?.(JSON.stringify(publicKey.excludeCredentials))) {
                throw new DOMException('This device is already registered.', 'InvalidStateError');
            }
            try {
                credential = await requestAndroidPasskey('create', publicKey, signal, authenticationMethod);
            } catch (error) {
                // Some devices can verify with their platform authenticator but
                // cannot protect an app-managed key in secure hardware.
                if (authenticationMethod === 'fingerprint' || signal?.aborted || error.nativeBiometricCode !== 'STRONG_BIOMETRIC_REQUIRED') throw error;
                nativeCreateUnsupported = true;
                var browser = await checkBrowser('create');
                if (!browser.available || browser.platformAvailable !== true) throw error;
                browserFallback.create = true;
                return registerCredential(options, signal);
            }
        } else {
            if (typeof navigator === 'undefined' || typeof navigator.credentials?.create !== 'function') {
                throw new DOMException('WebAuthn registration is not supported in this browser.', 'NotSupportedError');
            }
            try {
                credential = await navigator.credentials.create({ publicKey: publicKey, signal: signal });
            } catch (error) {
                if (signal?.aborted || !['NotSupportedError', 'ConstraintError', 'NotReadableError', 'UnknownError'].includes(error.name)) {
                    throw error;
                }
                // Fallback for platform authenticators (including Android Credential Manager on
                // some devices) that reject discoverable keys or hints with NotReadableError.
                var fallback = Object.assign({}, publicKey, {
                    authenticatorSelection: Object.assign({}, publicKey.authenticatorSelection, {
                        residentKey: 'discouraged',
                        requireResidentKey: false
                    })
                });
                delete fallback.hints;
                if (!fallback.excludeCredentials || fallback.excludeCredentials.length === 0) {
                    delete fallback.excludeCredentials;
                }
                try {
                    credential = await navigator.credentials.create({ publicKey: fallback, signal: signal });
                } catch (fallbackError) {
                    if (fallbackError && fallbackError.name === 'NotAllowedError'
                        && navigator.userActivation?.isActive === false
                        && /user (gesture|activation)/i.test(fallbackError.message || '')) {
                        throw error;
                    }
                    throw fallbackError;
                }
            }
        }

        if (!credential) {
            throw new DOMException('Registration was cancelled.', 'NotAllowedError');
        }

        var id = encodeBase64Url(credential.rawId || credential.id);
        var response = credential.response || {};
        var transports = response.transports || (typeof response.getTransports === 'function' ? response.getTransports() : []) || [];
        var attachment = credential.authenticatorAttachment || 'platform';

        return {
            credential_id: id,
            transports: transports,
            authenticatorAttachment: attachment,
            credential: {
                id: id,
                rawId: id,
                type: 'public-key',
                authenticatorAttachment: attachment,
                transports: transports,
                response: {
                    attestationObject: encodeBase64Url(response.attestationObject),
                    clientDataJSON: encodeBase64Url(response.clientDataJSON)
                }
            }
        };
    }

    // Creation can succeed locally even when the server rejects the registration.
    function confirmRegistration(registration) {
        if (!usesAndroid('create')) rememberBrowserPasskey(registration.credential_id);
    }

    async function verifyCredential(options, signal, authenticationMethod) {
        if (authenticationMethod === 'fingerprint' && (!usesAndroid('get', options)
            || !fingerprintAvailable())) {
            throw new DOMException('Fingerprint-only verification is unavailable on this platform. Use your password.', 'NotSupportedError');
        }
        if (!options || !Array.isArray(options.allowCredentials) || options.allowCredentials.length === 0) {
            throw new DOMException('No registered credential was found for this account.', 'NotFoundError');
        }

        var publicKey = {
            rpId: options.rpId,
            challenge: options.challenge,
            allowCredentials: usesAndroid('get', options) ? localCredentials(options.allowCredentials, false) : options.allowCredentials.map(function (item) {
                var descriptor = { type: 'public-key', id: decodeBase64Url(item.id) };
                if (Array.isArray(item.transports) && item.transports.length) descriptor.transports = item.transports;
                return descriptor;
            }),
            userVerification: 'required',
            timeout: options.timeout || 60000
        };

        if (needsRegistrationChoice(options)) {
            throw new DOMException('No matching device registration was found.', 'NotFoundError');
        }

        var assertion;
        if (usesAndroid('get', options)) {
            try {
                assertion = await requestAndroidPasskey('get', publicKey, signal, authenticationMethod);
            } catch (err) {
                if (authenticationMethod === 'fingerprint' || err.name !== 'NotSupportedError'
                    || window.AndroidDeviceBridge?.isNativeApp?.()
                    || typeof navigator === 'undefined'
                    || !navigator.credentials?.get) {
                    throw err;
                }
            }
        }

        if (!assertion) {
            if (typeof navigator === 'undefined' || typeof navigator.credentials?.get !== 'function') {
                throw new DOMException('WebAuthn verification is not supported in this browser.', 'NotSupportedError');
            }
            publicKey.challenge = decodeBase64Url(options.challenge);
            // A native-provider fallback must also use browser BufferSource IDs.
            publicKey.allowCredentials = options.allowCredentials.map(function (item) {
                var descriptor = { type: 'public-key', id: decodeBase64Url(item.id) };
                if (Array.isArray(item.transports) && item.transports.length) descriptor.transports = item.transports;
                return descriptor;
            });
            assertion = await navigator.credentials.get({ publicKey: publicKey, signal: signal });
            if (!assertion) {
                throw new DOMException('Verification was cancelled.', 'NotAllowedError');
            }
        }

        var response = assertion.response || {};
        var assertionId = encodeBase64Url(assertion.rawId || assertion.id);

        return {
            id: assertionId,
            rawId: assertionId,
            type: 'public-key',
            response: {
                clientDataJSON: encodeBase64Url(response.clientDataJSON),
                authenticatorData: encodeBase64Url(response.authenticatorData),
                signature: encodeBase64Url(response.signature),
                userHandle: response.userHandle ? encodeBase64Url(response.userHandle) : null
            }
        };
    }

    function getDeviceSignInCopy(capability) {
        var platform = (capability && capability.platform) || detectPlatform();
        var isNativeAndroid = Boolean(capability && capability.androidBridge === true);
        var os = isNativeAndroid ? 'android' : (platform.os || 'unknown');
        var osLabel = platform.osLabel || 'This Device';

        if (isNativeAndroid) {
            return {
                os: 'android',
                osLabel: osLabel,
                isDesktop: false,
                passkeyName: 'Device biometrics',
                passkeyShort: 'biometric sign-in',
                passkeyDesc: 'Use your account password and unlock this account’s key with Android fingerprint or face recognition.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Verify with biometrics',
                passkeyUseBtn: 'Use device biometrics',
                passkeyRetryName: 'Try device verification again',
                passkeyPromptTitle: 'Device biometric sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for biometric sign-in registered to this Android app.',
                passkeyPromptBtn: 'Verify with biometrics',
                passkeyNoCredTitle: 'No biometric sign-in registered on this device',
                passkeyLinkTitle: 'Link this device',
                passkeyIncompleteTitle: 'Device verification incomplete',
                passkeyUnavailableTitle: 'Device verification unavailable',
                passkeyRegisterDesc: 'Link a key only on a trusted device. Anyone authorized by Android can unlock its keys.',
                passkeyVerifyTitle: 'Verify with device biometrics',
                passkeyVerifyMessage: 'Follow the fingerprint or face prompt shown by Android.',
                faceDesc: 'Use the app camera to match your live face to the face registered for this account.'
            };
        }

        if (os === 'android') {
            return {
                os: 'android',
                osLabel: osLabel,
                isDesktop: false,
                passkeyName: 'Android biometrics',
                passkeyShort: 'Android biometric sign-in',
                passkeyDesc: 'Use fingerprint or face recognition, or Android’s supported device unlock method, to sign in.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Verify with biometrics',
                passkeyUseBtn: 'Use Android biometrics',
                passkeyRetryName: 'Try Android verification again',
                passkeyPromptTitle: 'Android biometric sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for biometric sign-in registered on this Android device.',
                passkeyPromptBtn: 'Verify with biometrics',
                passkeyNoCredTitle: 'No biometric sign-in registered on this Android device',
                passkeyLinkTitle: 'Link this Android device',
                passkeyIncompleteTitle: 'Biometric verification incomplete',
                passkeyUnavailableTitle: 'Biometric verification unavailable',
                passkeyRegisterDesc: 'Confirm your account password, then verify using fingerprint or face recognition supported by Android.',
                passkeyVerifyTitle: 'Verify with Android biometrics',
                passkeyVerifyMessage: 'Follow the fingerprint, face, or supported unlock prompt shown by Android.',
                faceDesc: 'Use your Android camera for a live face scan to verify liveness and sign in.'
            };
        }

        if (os === 'ios') {
            return {
                os: 'ios',
                osLabel: osLabel,
                isDesktop: false,
                passkeyName: 'Face ID / Touch ID',
                passkeyShort: 'Face ID or Touch ID',
                passkeyDesc: 'Use Face ID or Touch ID to sign in. Your device may request its passcode if needed.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Use Face ID / Touch ID',
                passkeyUseBtn: 'Use Face ID / Touch ID',
                passkeyRetryName: 'Try Face ID / Touch ID again',
                passkeyPromptTitle: 'Face ID / Touch ID sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for Face ID or Touch ID sign-in on this ' + osLabel + '.',
                passkeyPromptBtn: 'Continue with ' + osLabel,
                passkeyNoCredTitle: 'No Face ID or Touch ID sign-in registered on this ' + osLabel,
                passkeyLinkTitle: 'Link this ' + osLabel,
                passkeyIncompleteTitle: 'Face ID / Touch ID incomplete',
                passkeyUnavailableTitle: 'Face ID / Touch ID unavailable',
                passkeyRegisterDesc: 'Confirm your account password, then verify with Face ID or Touch ID. Your device may request its passcode if needed.',
                passkeyVerifyTitle: 'Verify with Face ID / Touch ID',
                passkeyVerifyMessage: 'Confirm with Face ID, Touch ID, or your ' + osLabel + ' passcode.',
                faceDesc: 'Use your ' + osLabel + ' front camera for a live face scan to verify liveness and sign in.'
            };
        }

        if (os === 'macos') {
            return {
                os: 'macos',
                osLabel: osLabel,
                isDesktop: true,
                passkeyName: 'Touch ID / Mac sign-in',
                passkeyShort: 'Touch ID or Mac sign-in',
                passkeyDesc: 'Use Touch ID or your Mac login password to verify and sign in.',
                passkeyIcon: 'bi-fingerprint',
                passkeyBtnLabel: 'Verify with Touch ID',
                passkeyUseBtn: 'Use Touch ID',
                passkeyRetryName: 'Try Touch ID again',
                passkeyPromptTitle: 'Touch ID sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for Touch ID sign-in on this Mac.',
                passkeyPromptBtn: 'Verify with Mac',
                passkeyNoCredTitle: 'No Touch ID sign-in registered on this Mac',
                passkeyLinkTitle: 'Link this Mac',
                passkeyIncompleteTitle: 'Touch ID verification incomplete',
                passkeyUnavailableTitle: 'Touch ID unavailable',
                passkeyRegisterDesc: 'Confirm your account password, then verify with Touch ID or your Mac login password.',
                passkeyVerifyTitle: 'Verify with Touch ID',
                passkeyVerifyMessage: 'Confirm with Touch ID or your Mac password prompt to continue.',
                faceDesc: 'Use your Mac camera for a live face scan to verify liveness and sign in.'
            };
        }

        if (os === 'windows') {
            return {
                os: 'windows',
                osLabel: osLabel,
                isDesktop: true,
                passkeyName: 'Fingerprint or face sign-in',
                passkeyShort: 'Windows Hello',
                passkeyDesc: 'Use Windows Hello fingerprint or face recognition on this PC. Windows may request your PIN if needed.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Verify with Windows Hello',
                passkeyUseBtn: 'Use Windows Hello',
                passkeyRetryName: 'Try Windows Hello again',
                passkeyPromptTitle: 'Windows Hello sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for Windows Hello biometric sign-in on this PC.',
                passkeyPromptBtn: 'Continue with Windows Hello',
                passkeyNoCredTitle: 'No Windows Hello sign-in registered on this PC',
                passkeyLinkTitle: 'Link this Windows PC',
                passkeyIncompleteTitle: 'Windows Hello verification incomplete',
                passkeyUnavailableTitle: 'Windows Hello unavailable',
                passkeyRegisterDesc: 'Confirm your account password, then verify with Windows Hello fingerprint or face recognition. Windows may request your PIN if needed.',
                passkeyVerifyTitle: 'Verify with Windows Hello',
                passkeyVerifyMessage: 'Complete the Windows Hello prompt on your PC to continue.',
                faceDesc: 'Use your PC webcam for a live face scan to verify liveness and sign in.'
            };
        }

        if (os === 'chromeos') {
            return {
                os: 'chromeos',
                osLabel: osLabel,
                isDesktop: true,
                passkeyName: 'Chromebook fingerprint sign-in',
                passkeyShort: 'Chromebook biometric sign-in',
                passkeyDesc: 'Use your Chromebook fingerprint sensor to sign in. Your Chromebook may request its PIN if needed.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Verify on Chromebook',
                passkeyUseBtn: 'Use Chromebook biometrics',
                passkeyRetryName: 'Try Chromebook unlock again',
                passkeyPromptTitle: 'Chromebook biometric sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for fingerprint sign-in on this Chromebook.',
                passkeyPromptBtn: 'Continue on Chromebook',
                passkeyNoCredTitle: 'No fingerprint sign-in registered on this Chromebook',
                passkeyLinkTitle: 'Link this Chromebook',
                passkeyIncompleteTitle: 'Chromebook verification incomplete',
                passkeyUnavailableTitle: 'Chromebook verification unavailable',
                passkeyRegisterDesc: 'Confirm your account password, then verify with your Chromebook fingerprint sensor. Your Chromebook may request its PIN if needed.',
                passkeyVerifyTitle: 'Verify on Chromebook',
                passkeyVerifyMessage: 'Confirm with your Chromebook fingerprint sensor to continue.',
                faceDesc: 'Use your Chromebook camera for a live face scan to verify liveness and sign in.'
            };
        }

        if (os === 'linux') {
            return {
                os: 'linux',
                osLabel: osLabel,
                isDesktop: true,
                passkeyName: 'Device biometrics',
                passkeyShort: 'biometric sign-in',
                passkeyDesc: 'Use fingerprint or face recognition supported by your Linux device. It may request its own unlock method if needed.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Verify with biometrics',
                passkeyUseBtn: 'Use device biometrics',
                passkeyRetryName: 'Try biometric verification again',
                passkeyPromptTitle: 'Device biometric sign-in',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for biometric sign-in registered on this device.',
                passkeyPromptBtn: 'Verify with biometrics',
                passkeyNoCredTitle: 'No biometric sign-in registered on this device',
                passkeyLinkTitle: 'Link this device',
                passkeyIncompleteTitle: 'Device verification incomplete',
                passkeyUnavailableTitle: 'Device biometrics unavailable',
                passkeyRegisterDesc: 'Confirm your account password, then verify with fingerprint or face recognition supported by your device.',
                passkeyVerifyTitle: 'Verify with device biometrics',
                passkeyVerifyMessage: 'Follow your device authentication prompt to continue.',
                faceDesc: 'Use your camera for a live face scan to verify liveness and sign in.'
            };
        }

        return {
            os: 'unknown',
            osLabel: osLabel,
            isDesktop: false,
            passkeyName: 'Device biometrics',
            passkeyShort: 'biometric sign-in',
            passkeyDesc: 'Use fingerprint or face recognition supported by your device. It may request its own unlock method if needed.',
            passkeyIcon: 'bi-shield-lock',
            passkeyBtnLabel: 'Verify with biometrics',
            passkeyUseBtn: 'Use device biometrics',
            passkeyRetryName: 'Try device verification again',
            passkeyPromptTitle: 'Device biometric sign-in',
            passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for biometric sign-in registered on this device.',
            passkeyPromptBtn: 'Verify with biometrics',
            passkeyNoCredTitle: 'No biometric sign-in registered on this device',
            passkeyLinkTitle: 'Link this device',
            passkeyIncompleteTitle: 'Device verification incomplete',
            passkeyUnavailableTitle: 'Device verification unavailable',
            passkeyRegisterDesc: 'Confirm your account password, then verify with fingerprint or face recognition supported by this device.',
            passkeyVerifyTitle: 'Verify with device biometrics',
            passkeyVerifyMessage: 'Follow the fingerprint, face, or supported unlock prompt on your device.',
            faceDesc: 'Capture a live camera face scan to verify liveness and sign in.'
        };
    }

    async function checkCamera() {
        if (!window.isSecureContext) {
            return { available: false, verified: true, cameraCount: 0, reason: 'insecure' };
        }
        if (typeof navigator === 'undefined' || !navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            return { available: false, verified: true, cameraCount: 0, reason: 'unsupported' };
        }
        var native = window.AndroidDeviceBridge;
        if (native && typeof native.hasCamera === 'function' && native.hasCamera() === false) {
            return { available: false, verified: true, cameraCount: 0, reason: 'no-camera' };
        }
        if (typeof navigator.mediaDevices.enumerateDevices === 'function') {
            try {
                var devices = await navigator.mediaDevices.enumerateDevices();
                if (Array.isArray(devices)) {
                    var cameras = devices.filter(function (device) {
                        return device && device.kind === 'videoinput';
                    });
                    if (cameras.length === 0) {
                        return { available: false, verified: true, cameraCount: 0, reason: 'no-camera' };
                    }
                    return { available: true, verified: true, cameraCount: cameras.length, reason: null };
                }
            } catch (_) {
                return { available: true, verified: false, cameraCount: null, reason: null };
            }
        }
        return { available: true, verified: false, cameraCount: null, reason: null };
    }

    function buildCapabilityDetail(base) {
        var platform = detectPlatform();
        var usesNativeAndroidPrompt = Boolean(base.androidBridge === true);
        var nativeBiometricCapabilities = base.nativeBiometricCapabilities || null;

        var authenticatorLabel = usesNativeAndroidPrompt
            ? 'Android biometric prompt'
            : 'Device biometric prompt';

        var methodLabel = 'Device biometrics';

        var disclaimer = usesNativeAndroidPrompt
            ? 'Android confirms your identity. Your biometric data stays on your device. The school stores a protected verification key and device details.'
            : 'Your device verifies you locally with an enrolled biometric or supported unlock method. The school stores a protected verification key and device details; biometric data stays on this device.';

        var detail = Object.assign({}, base, {
            platform: platform,
            // Kept as a compatibility field for existing views. An Android bridge alone does
            // not justify sensor-specific UI because Android does not disclose transducer type.
            supportsFingerprintSpecificUi: false,
            usesNativeAndroidPrompt: usesNativeAndroidPrompt,
            nativeBiometricCapabilities: nativeBiometricCapabilities,
            sensorTechnology: nativeBiometricCapabilities?.technology || 'UNKNOWN_OR_UNDISCLOSED',
            authenticatorLabel: authenticatorLabel,
            methodLabel: methodLabel,
            biometricType: 'device_lock',
            defaultDeviceName: platform.defaultDeviceName,
            disclaimer: disclaimer
        });
        detail.signInCopy = getDeviceSignInCopy(detail);
        return detail;
    }

    // Only stable codes cross the bridge. Keep vendor strings and sensor data out of the page.
    var nativeIssues = {
        BIOMETRICS_NOT_ENROLLED: ['enrollment-required', 'Set up device biometrics', 'Set up a supported fingerprint or other strong biometric in Android Settings, then return and check again.'],
        FINGERPRINT_AUTHENTICATION_UNSUPPORTED: ['unsupported', 'Fingerprint-only sign-in unavailable', 'This Android app version cannot start fingerprint-only sign-in. Update the Smart Attendance app or use another sign-in method.'],
        FINGERPRINT_NO_HARDWARE: ['sensor-unavailable', 'Fingerprint sensor unavailable', 'Android reports no fingerprint sensor for this request. Use another sign-in method.'],
        FINGERPRINT_NOT_ENROLLED: ['enrollment-required', 'No fingerprint enrolled', 'Android reports fingerprint hardware, but no fingerprint is enrolled. Add a fingerprint in Android Settings, then try again.'],
        STRONG_BIOMETRIC_REQUIRED: ['strong-biometric-required', 'Stronger device security required', 'Android needs a strong biometric to protect this device key. Check your security settings or use another sign-in method.'],
        FINGERPRINT_STRONG_BIOMETRIC_REQUIRED: ['strong-biometric-required', 'Fingerprint security requirement not met', 'Android accepted the fingerprint scan, but it could not unlock this account’s strong security key. Use a strong fingerprint enrollment or sign in with your password.'],
        NO_HARDWARE: ['sensor-unavailable', 'Device biometrics unavailable', 'Android could not find compatible biometric hardware.'],
        SECURITY_UPDATE_REQUIRED: ['security-update-required', 'Security update required', 'Install the Android security update before trying again.'],
        HARDWARE_UNAVAILABLE: ['hardware-unavailable', 'Sensor temporarily unavailable', 'Wait a moment and try again. If this continues, restart your device.', true],
        SENSOR_INITIALIZATION_FAILED: ['initialization-failed', 'Could not start device verification', 'Check your device’s security settings and try again.', true],
        SENSOR_COMMUNICATION_FAILED: ['sensor-error', 'Sensor connection interrupted', 'The biometric service stopped responding. Try again.', true],
        POOR_QUALITY: ['poor-quality', 'Sample could not be read', 'Try again with the sensor clean and your finger held still.', true],
        INSUFFICIENT_COVERAGE: ['incomplete', 'Incomplete scan', 'Cover the sensing area fully and try again.', true],
        INCOMPLETE_ACQUISITION: ['incomplete', 'Incomplete scan', 'Keep your finger in place until the device finishes reading it.', true],
        FINGER_NOT_DETECTED: ['no-contact', 'No finger detected', 'Place your finger on the sensor and try again.', true],
        LOCKOUT: ['locked', 'Device biometrics temporarily locked', 'Too many unsuccessful attempts. Wait before trying again.'],
        LOCKOUT_PERMANENT: ['locked', 'Unlock your device first', 'Unlock your device with its PIN, pattern, or password before trying biometrics again.'],
        STORAGE_FULL: ['storage-full', 'Biometric storage full', 'Review the biometrics saved in Android Settings before continuing.'],
        TIMEOUT: ['timeout', 'Device prompt timed out', 'The biometric prompt timed out. Start verification again.', true],
        ENROLLMENT_FAILED: ['failed', 'Device verification failed', 'Check your biometric settings and try again.', true],
        UNSUPPORTED_SENSOR_TECHNOLOGY: ['sensor-unavailable', 'Unsupported sensor', 'Use a biometric supported by this device or choose another sign-in method.']
    };

    function nativeIssue(code) {
        return Object.prototype.hasOwnProperty.call(nativeIssues, code) ? nativeIssues[code] : null;
    }

    function readNativeBiometricCapabilities(native) {
        if (!native || typeof native.getBiometricCapabilities !== 'function') return null;
        try {
            var raw = native.getBiometricCapabilities();
            var profile = typeof raw === 'string' ? JSON.parse(raw) : raw;
            if (!profile || typeof profile.has_enrolled_biometrics !== 'boolean') return null;
            return {
                biometricStrength: profile.biometric_strength || 'UNKNOWN',
                technology: profile.disclosed_by_platform === true && typeof profile.technology === 'string' ? profile.technology : 'UNKNOWN_OR_UNDISCLOSED',
                hardwarePresent: profile.hardware_present === true,
                fingerprintFeatureReported: profile.fingerprint_feature_reported === true,
                fingerprintHardwareKnown: profile.fingerprint_hardware_known === true || profile.fingerprint_feature_reported === true,
                fingerprintHardwarePresent: profile.fingerprint_hardware_present === true || profile.fingerprint_feature_reported === true,
                fingerprintEnrollmentKnown: profile.fingerprint_enrollment_known === true,
                hasEnrolledFingerprints: profile.has_enrolled_fingerprints === true,
                supportsFingerprintOnlyAuthentication: profile.supports_fingerprint_only_authentication === true,
                hasEnrolledBiometrics: profile.has_enrolled_biometrics === true,
                disclosedByPlatform: profile.disclosed_by_platform === true,
                exposesRawAcquisition: profile.exposes_raw_acquisition === true,
                exposesQualityFeedback: profile.exposes_quality_feedback === true,
                exposesMultiSampleEnrollment: profile.exposes_multi_sample_enrollment === true,
                availabilityError: typeof profile.availability_error === 'string' ? profile.availability_error : null
            };
        } catch (_) {
            return null;
        }
    }

    async function checkBrowser(operation) {
        var unavailable = function (reason) {
            return buildCapabilityDetail({ available: false, platformAvailable: null, androidBridge: false, reason: reason });
        };
        var credential = window.PublicKeyCredential;
        if (!credential || typeof navigator === 'undefined' || typeof navigator.credentials?.[operation] !== 'function') {
            return unavailable('unsupported');
        }

        var platformAvailable = null;
        if (typeof credential.isUserVerifyingPlatformAuthenticatorAvailable === 'function') {
            try {
                var result = await credential.isUserVerifyingPlatformAuthenticatorAvailable();
                if (typeof result === 'boolean') platformAvailable = result;
            } catch (_) {
                // Some browsers expose the probe without being able to run it.
            }
        }
        if (platformAvailable === null && typeof credential.getClientCapabilities === 'function') {
            try {
                var caps = await credential.getClientCapabilities();
                if (typeof caps?.userVerifyingPlatformAuthenticator === 'boolean') {
                    platformAvailable = caps.userVerifyingPlatformAuthenticator;
                }
            } catch (_) {
                // An inconclusive probe still permits a platform-only request.
            }
        }

        var hybridAvailable = false;
        if (operation === 'get' && typeof credential.getClientCapabilities === 'function') {
            try { hybridAvailable = (await credential.getClientCapabilities())?.hybridTransport === true; } catch (_) {}
        }
        var available = platformAvailable !== false || hybridAvailable;
        return buildCapabilityDetail({ available: available, platformAvailable: platformAvailable,
            androidBridge: false, reason: available ? null : 'unavailable' });
    }

    async function check(operation) {
        browserFallback[operation] = false;
        var unavailable = function (reason) {
            return buildCapabilityDetail({
                available: false,
                platformAvailable: null,
                androidBridge: false,
                reason: reason
            });
        };

        if (!window.isSecureContext) {
            return unavailable('insecure');
        }

        var native = window.AndroidDeviceBridge;
        if (native?.isNativeApp?.() && !usesAndroid(operation)
            && (typeof navigator === 'undefined' || typeof navigator.credentials?.[operation] !== 'function')) {
            return unavailable('update-app');
        }

        if (usesAndroid(operation)) {
            var profile = readNativeBiometricCapabilities(native);
            var error = profile?.availabilityError;
            var usable;
            if (profile) {
                if (!error && profile.biometricStrength === 'WEAK_CLASS_2') error = 'STRONG_BIOMETRIC_REQUIRED';
                if (!error && profile.hardwarePresent && !profile.hasEnrolledBiometrics) error = 'BIOMETRICS_NOT_ENROLLED';
                usable = !error && profile.hardwarePresent && profile.hasEnrolledBiometrics;
            } else {
                // Older app builds have no detailed capability response.
                usable = native?.isStrongBiometricAvailable?.() !== false && native?.isBiometricAvailable?.() !== false;
            }
            if (!usable) {
                var browser = await checkBrowser(operation);
                if (browser.available && browser.platformAvailable === true) {
                    browserFallback[operation] = true;
                    return browser;
                }
            }
            return buildCapabilityDetail({
                available: usable,
                platformAvailable: usable,
                androidBridge: true,
                nativeBiometricCapabilities: profile,
                nativeErrorCode: error,
                canOpenEnrollment: error === 'BIOMETRICS_NOT_ENROLLED' && profile?.availabilityError === error,
                reason: usable ? null : (nativeIssue(error)?.[0] || 'sensor-unavailable')
            });
        }

        return checkBrowser(operation);
    }

    function message(result, operation) {
        var settingUp = operation === 'create';
        var messages = {
            insecure: 'Device biometric authentication requires a secure (HTTPS) connection.',
            unsupported: 'This browser does not support biometric sign-in on this device.',
            'update-app': settingUp
                ? 'Update the Smart Attendance Android app to register biometric credentials on this device.'
                : 'Update the Smart Attendance Android app to verify with biometrics on this device.',
            'sensor-unavailable': 'No usable biometric authentication is available on this Android device. Check Android Settings or use another sign-in method.',
            unavailable: settingUp
                ? 'No supported biometric sign-in method was detected. Enable fingerprint or face recognition in your device settings, then try again.'
                : 'Biometric sign-in is unavailable in this browser.',
            unknown: 'This browser could not confirm biometric sign-in availability.'
        };
        var explanation = nativeIssue(result?.nativeErrorCode)?.[2] || messages[result && result.reason] || messages.unknown;
        return settingUp ? explanation : explanation + ' Sign in with your password instead.';
    }

    function classifyError(error, context) {
        context = context || 'verify';
        var isRegister = context === 'register';
        var name = (error && error.name) || '';
        var code = (error && error.code) || '';
        var nativeBiometricCode = (error && error.nativeBiometricCode) || '';
        var status = Number((error && error.status) || 0);
        var rawMsg = (error && error.message) || '';

        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            return {
                state: STATES.NETWORK_ERROR,
                title: 'You appear to be offline',
                message: 'Check your internet connection and try again.',
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        if (status === 419 || name === 'SessionExpiredError') {
            return {
                state: STATES.EXPIRED,
                title: 'Session expired',
                message: 'Your security session expired. Refresh this page and try again.',
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        if (status === 429 || code === 'ACCOUNT_LOCKED' || code === 'RATE_LIMITED' || name === 'RateLimitError') {
            return {
                state: STATES.FAILED,
                title: 'Too many attempts',
                message: rawMsg || 'Too many authentication attempts. Please wait a moment before trying again.',
                retryable: false,
                suggestPassword: !isRegister
            };
        }

        if (code === 'CONSENT_REQUIRED') {
            return {
                state: STATES.FAILED,
                title: 'Consent required',
                message: rawMsg || 'Please confirm your consent before registering this device.',
                retryable: true,
                suggestPassword: false
            };
        }

        if (status === 409 || name === 'InvalidStateError' || code === 'CREDENTIAL_ALREADY_REGISTERED') {
            return {
                state: STATES.DUPLICATE,
                title: 'Device already registered',
                message: isRegister
                    ? 'A credential from this device is already linked to your account. Revoke the existing entry below if you want to re-register.'
                    : 'This credential state is invalid for sign-in. Try re-registering this device in Settings.',
                retryable: false,
                suggestPassword: !isRegister
            };
        }

        var issue = nativeIssue(nativeBiometricCode);
        if (issue) {
            return {
                state: issue[0] === 'locked' ? STATES.LOCKED : (issue[0] === 'timeout' ? STATES.EXPIRED : STATES.FAILED),
                title: issue[1],
                message: issue[2],
                retryable: issue[3] === true,
                suggestPassword: !isRegister
            };
        }

        if (code === 'PASSKEY_CHALLENGE_EXPIRED' || code === 'CHALLENGE_EXPIRED' || name === 'TimeoutError') {
            return {
                state: STATES.EXPIRED,
                title: isRegister ? 'Registration timed out' : 'Verification expired',
                message: rawMsg || 'The authentication challenge expired before your device completed verification. Start again when ready.',
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        if (code === 'CREDENTIAL_REVOKED') {
            return {
                state: STATES.NO_CREDENTIAL,
                title: 'Credential revoked',
                message: rawMsg || 'This device credential was revoked. Register this device again or sign in with your password.',
                retryable: false,
                suggestPassword: !isRegister,
                suggestSetup: true
            };
        }

        if (name === 'AbortError') {
            return {
                state: STATES.CANCELLED,
                title: isRegister ? 'Registration cancelled' : 'Verification cancelled',
                message: 'You cancelled the device authentication prompt. You can try again at any time.',
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        if (name === 'NotAllowedError') {
            return {
                state: STATES.CANCELLED,
                title: isRegister ? 'Device prompt closed or declined' : 'Verification cancelled or declined',
                message: 'The device prompt was closed or declined. Try again when ready.',
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        if (name === 'NotFoundError' || code === 'BIOMETRIC_UNAVAILABLE') {
            return {
                state: STATES.NO_CREDENTIAL,
                title: 'No matching credential on this device',
                message: rawMsg || 'No matching registered credential was found for this account on this device.',
                retryable: false,
                suggestPassword: !isRegister,
                suggestSetup: true
            };
        }

        if (name === 'NotReadableError') {
            var isNative = Boolean(window.AndroidDeviceBridge?.isNativeApp?.());
            var isAndroid = detectPlatform().os === 'android';
            var credentialManagerError = /credential manager/i.test(rawMsg);
            return {
                state: STATES.FAILED,
                title: 'Device authentication could not start',
                message: credentialManagerError
                    ? (isNative
                        ? 'Android’s passkey service did not respond. Check your screen lock and preferred credential service in Settings, then try again or use your password.'
                        : (isAndroid
                            ? 'Android’s credential service did not respond. Confirm a screen lock and fingerprint are enabled, check that Google Play services and a preferred credential service are enabled in Settings, then try again or open this page in Chrome.'
                            : 'Your device’s credential service did not respond. Confirm a screen lock and biometrics are enabled in device settings, then try again.'))
                    : (isNative
                        ? 'The app could not connect to your device’s biometric service. Update or restart the Smart Attendance app and try again.'
                        : 'Your device could not complete biometric authentication right now. Check your screen lock and biometric settings, then try again.'),
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        if (name === 'NotSupportedError' || name === 'SecurityError') {
            return {
                state: STATES.UNSUPPORTED,
                title: 'Device authentication unavailable',
                message: name === 'SecurityError'
                    ? 'This site origin or HTTPS configuration does not permit WebAuthn authentication here.'
                    : (rawMsg || 'Your browser or device could not start platform authentication. Verify your OS biometric/screen-lock settings or use an alternative sign-in method.'),
                retryable: false,
                suggestPassword: !isRegister
            };
        }

        if (status >= 500 || error instanceof TypeError || name === 'TypeError') {
            return {
                state: STATES.NETWORK_ERROR,
                title: 'Connection or server error',
                message: rawMsg || 'Could not reach the authentication server. Check your connection and try again.',
                retryable: true,
                suggestPassword: !isRegister
            };
        }

        return {
            state: STATES.FAILED,
            title: isRegister ? 'Registration failed' : 'Verification failed',
            message: rawMsg || (isRegister
                ? 'Device registration could not be verified by the server. Please try again.'
                : 'Device verification could not be completed. Try again or use your password.'),
            retryable: true,
            suggestPassword: !isRegister
        };
    }

    function confirmOnClick(button, request, signal) {
        return new Promise(function (resolve, reject) {
            if (signal?.aborted) return resolve(null);
            var cancel = function () {
                button.removeEventListener('click', confirm, true);
                resolve(null);
            };
            var confirm = function (event) {
                event.preventDefault();
                event.stopImmediatePropagation();
                signal?.removeEventListener('abort', cancel);
                button.disabled = true;
                try {
                    Promise.resolve(request()).then(resolve, reject);
                } catch (error) {
                    reject(error);
                }
            };
            button.addEventListener('click', confirm, { once: true, capture: true });
            signal?.addEventListener('abort', cancel, { once: true });
            button.disabled = false;
            button.focus({ preventScroll: true });
        });
    }

    async function openNativeBiometricEnrollmentSettings() {
        if (!window.AndroidDeviceBridge?.isNativeApp?.() || !hasAndroidPasskeyBridge()) return false;
        try {
            return await requestAndroidPasskey('enroll', null);
        } catch (_) {
            return false;
        }
    }

    window.DevicePasskeys = {
        STATES: STATES,
        detectPlatform: detectPlatform,
        fingerprintDiagnostics: fingerprintDiagnostics,
        verificationMethod: verificationMethod,
        resolveVerificationMethod: resolveVerificationMethod,
        getDeviceSignInCopy: getDeviceSignInCopy,
        check: check,
        checkCamera: checkCamera,
        openNativeBiometricEnrollmentSettings: openNativeBiometricEnrollmentSettings,
        message: message,
        classifyError: classifyError,
        confirmOnClick: confirmOnClick,
        needsTap: needsTap,
        needsRegistrationChoice: needsRegistrationChoice,
        registerCredential: registerCredential,
        confirmRegistration: confirmRegistration,
        verifyCredential: verifyCredential,
        registerFingerprint: registerCredential,
        verifyFingerprint: verifyCredential,
        rememberBrowserPasskey: rememberBrowserPasskey,
        forgetBrowserPasskey: forgetBrowserPasskey,
        normalizePasskeyId: normalizePasskeyId
    };
})();
