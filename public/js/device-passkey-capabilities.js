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
        var nativeAndroid = Boolean(window.AndroidDeviceBridge?.isNativeApp?.());
        var nativeIos = Boolean(window.IOSBiometricBridge?.isNativeApp?.());
        var nativeApp = nativeAndroid || nativeIos;

        var os = 'unknown';
        if (nativeAndroid || lower.indexOf('android') !== -1) os = 'android';
        else if (nativeIos || lower.indexOf('iphone') !== -1 || lower.indexOf('ipad') !== -1 || lower.indexOf('ipod') !== -1) os = 'ios';
        else if (lower.indexOf('macintosh') !== -1 || lower.indexOf('mac os x') !== -1) os = 'macos';
        else if (lower.indexOf('windows') !== -1) os = 'windows';
        else if (lower.indexOf('cros') !== -1) os = 'chromeos';
        else if (lower.indexOf('linux') !== -1) os = 'linux';

        var browser = 'unknown';
        if (nativeAndroid) browser = 'android-app';
        else if (nativeIos) browser = 'ios-app';
        else if (lower.indexOf('edg/') !== -1 || lower.indexOf('edga/') !== -1 || lower.indexOf('edgios/') !== -1) browser = 'edge';
        else if (lower.indexOf('firefox') !== -1 || lower.indexOf('fxios') !== -1) browser = 'firefox';
        else if (lower.indexOf('chrome') !== -1 || lower.indexOf('crios') !== -1) browser = 'chrome';
        else if (lower.indexOf('safari') !== -1) browser = 'safari';

        var osLabelMap = {
            android: nativeAndroid ? 'Android App' : 'Android Device',
            ios: nativeIos ? 'iOS App' : (lower.indexOf('ipad') !== -1 ? 'iPad' : 'iPhone'),
            macos: 'Mac',
            windows: 'Windows PC',
            chromeos: 'Chromebook',
            linux: 'Linux Device',
            unknown: 'This Device'
        };
        var browserLabelMap = {
            'android-app': 'Smart Attendance App',
            'ios-app': 'Smart Attendance iOS App',
            edge: 'Edge',
            firefox: 'Firefox',
            chrome: 'Chrome',
            safari: 'Safari',
            unknown: 'Browser'
        };

        var defaultDeviceName = nativeApp
            ? osLabelMap[os]
            : (browser !== 'unknown' && os !== 'unknown'
                ? browserLabelMap[browser] + ' on ' + osLabelMap[os]
                : osLabelMap[os]);

        return {
            os: os,
            browser: browser,
            nativeApp: nativeApp,
            nativeAndroid: nativeAndroid,
            nativeIos: nativeIos,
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
        var nativeIos = window.IOSBiometricBridge;
        if (nativeIos?.isNativeApp?.()) {
            var iosReady = fingerprintAvailable();
            return buildCapabilityDetail({
                available: iosReady,
                platformAvailable: iosReady,
                androidBridge: false,
                iosBridge: true,
                reason: iosReady ? null : 'unsupported'
            });
        }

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

    // WebAuthn verifies the user with a platform passkey. Browsers NEVER guarantee
    // whether verification used a fingerprint, face, PIN, pattern, or password.
    // Only native Android (dedicated fingerprint hardware or verified vendor SDK)
    // and native iOS (LAContext.biometryType == .touchID) can guarantee fingerprint-only.
    function fingerprintDiagnostics() {
        try {
            var raw = window.AndroidDeviceBridge?.getFingerprintDiagnostics?.()
                ?? window.IOSBiometricBridge?.getFingerprintDiagnostics?.();
            var result = typeof raw === 'string' ? JSON.parse(raw) : raw;
            return result?.fingerprint?.hardware && result.fingerprint.enrollment &&
                result.fingerprint.authentication ? result : null;
        } catch (_) { return null; }
    }

    function isNativeAppHost() {
        return Boolean(window.AndroidDeviceBridge?.isNativeApp?.() || window.IOSBiometricBridge?.isNativeApp?.());
    }

    function fingerprintAvailable() {
        if (!isNativeAppHost()) return false;
        var diag = fingerprintDiagnostics();
        var auth = diag?.fingerprint?.authentication;
        if (!auth || auth.status !== 'available' || auth.mode !== 'fingerprint-only') return false;
        // Reject multi-biometric Android reports without verified vendor override.
        if (diag.platform === 'android-apk'
            && diag.fingerprint?.hardware?.multiBiometricHardware === true
            && auth.modalityEvidence !== 'android_vendor_fingerprint_only') {
            return false;
        }
        // Reject iOS non-Touch ID devices (e.g. Face ID-only).
        if (diag.platform === 'ios-native' && diag.biometryType && diag.biometryType !== 'touch_id') {
            return false;
        }
        return true;
    }

    /**
     * Strictly classifies the authentication modality into four distinct levels:
     * - 'fingerprint_only': verified native Android dedicated/vendor fingerprint OR native iOS Touch ID
     * - 'device_biometric': native app with generic biometrics where fingerprint-only is NOT guaranteed
     * - 'device_passkey':   web browser WebAuthn passkey (never claimed as fingerprint-only)
     * - 'unavailable':      no supported authentication capability
     */
    function authModality(capability) {
        if (fingerprintAvailable()) {
            return 'fingerprint_only';
        }
        var usesNativeBridge = Boolean(capability?.androidBridge || capability?.iosBridge);
        if (usesNativeBridge && isNativeAppHost()) {
            var diag = fingerprintDiagnostics();
            var auth = diag?.fingerprint?.authentication;
            if (capability?.available || auth?.status === 'general-only') {
                return 'device_biometric';
            }
            return 'unavailable';
        }
        if (capability?.available) {
            return 'device_passkey';
        }
        return 'unavailable';
    }

    function fingerprintUnavailableReason(capability) {
        var diag = fingerprintDiagnostics();
        var fp = diag?.fingerprint;
        if (diag?.platform === 'ios-native') {
            if (diag.biometryType === 'face_id') {
                return 'Fingerprint-only authentication is unavailable on Face ID devices. Sign in with your password instead.';
            }
            if (fp?.enrollment?.status === 'not-enrolled') {
                return 'No Touch ID fingerprint is enrolled on this iOS device. Enroll Touch ID in Settings or sign in with your password.';
            }
            if (fp?.authentication?.status === 'temporarily-unavailable') {
                return 'Touch ID is temporarily locked out or unavailable. Sign in with your password instead.';
            }
            if (fp?.authentication?.unavailableReason) {
                return fp.authentication.unavailableReason;
            }
            return 'Fingerprint-only authentication is unavailable on this iOS device. Sign in with your password instead.';
        }
        if (diag?.platform === 'android-apk') {
            if (fp?.hardware?.multiBiometricHardware === true || fp?.authentication?.modalityEvidence === 'android_multi_biometric_cannot_guarantee_fingerprint') {
                return 'Fingerprint-only authentication is unavailable because this Android device supports multiple biometric methods (such as face unlock) and cannot guarantee fingerprint-only verification. Sign in with your password instead.';
            }
            if (fp?.enrollment?.status === 'not-enrolled') {
                return 'No fingerprint is enrolled on this Android device. Register a fingerprint in Android Settings or sign in with your password.';
            }
            if (fp?.hardware?.status === 'unavailable') {
                return 'This Android device does not have fingerprint sensor hardware. Sign in with your password instead.';
            }
            if (fp?.authentication?.keyPolicy === 'NO') {
                return 'This device cannot enforce hardware-backed Android Keystore biometric keys. Sign in with your password instead.';
            }
            if (fp?.authentication?.keyPolicy === 'ERROR') {
                return 'Android could not verify hardware Keystore biometric policy. Try again or sign in with your password.';
            }
            if (fp?.authentication?.status === 'temporarily-unavailable') {
                return 'Fingerprint authentication is temporarily unavailable. Try again shortly or sign in with your password.';
            }
            return 'Fingerprint-only authentication is unavailable on this Android device. Sign in with your password instead.';
        }
        if (capability?.available) {
            return 'Web browsers cannot guarantee fingerprint-only authentication. Use Device Passkey Verification or your password.';
        }
        return 'Fingerprint-only authentication and Device Passkey Verification are unavailable in this browser. Sign in with your password instead.';
    }

    function verificationMethod(capability) {
        var modality = authModality(capability);
        if (modality === 'fingerprint_only') return 'fingerprint';
        if (modality === 'device_passkey') return 'device-passkey';
        // Never silently substitute generic native biometrics (Face ID / multi-biometric BiometricPrompt)
        // when strict fingerprint-only authentication is unavailable.
        return null;
    }

    function resolveVerificationMethod(method, options) {
        // An explicit fingerprint request must never be downgraded to a generic or browser prompt.
        return method || 'device-passkey';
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
        var modality = authModality(capability);
        var isNativeAndroid = Boolean(platform.nativeAndroid || (capability && capability.androidBridge === true && isNativeAppHost()));
        var isNativeIos = Boolean(platform.nativeIos);
        var os = isNativeAndroid ? 'android' : (isNativeIos ? 'ios' : (platform.os || 'unknown'));
        var osLabel = platform.osLabel || 'This Device';
        var isDesktop = ['macos', 'windows', 'chromeos', 'linux'].indexOf(os) !== -1;

        if (modality === 'fingerprint_only') {
            return {
                os: os,
                osLabel: osLabel,
                isDesktop: false,
                passkeyName: 'Fingerprint Verification',
                passkeyShort: 'fingerprint verification',
                passkeyDesc: isNativeIos
                    ? 'Verify with Touch ID using your Secure Enclave hardware key. Device passcode fallback is disabled.'
                    : 'Verify with your dedicated fingerprint sensor using a hardware-backed Android Keystore key.',
                passkeyIcon: 'bi-fingerprint',
                passkeyBtnLabel: 'Verify with Fingerprint',
                passkeyUseBtn: 'Use Fingerprint Verification',
                passkeyRetryName: 'Try Fingerprint Verification again',
                passkeyPromptTitle: 'Fingerprint Verification',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to verify with your registered fingerprint key.',
                passkeyPromptBtn: 'Verify with Fingerprint',
                passkeyNoCredTitle: 'No fingerprint key registered on this device',
                passkeyLinkTitle: 'Register fingerprint key',
                passkeyIncompleteTitle: 'Fingerprint verification incomplete',
                passkeyUnavailableTitle: 'Fingerprint verification unavailable',
                passkeyRegisterDesc: 'Register a hardware-backed fingerprint key only on your personal device.',
                passkeyVerifyTitle: 'Verify with Fingerprint',
                passkeyVerifyMessage: isNativeIos
                    ? 'Place your finger on the Touch ID sensor to sign this challenge.'
                    : 'Touch your fingerprint sensor to unlock this account’s hardware key.',
                faceDesc: 'Use the app camera to match your live face to the face registered for this account.'
            };
        }

        if (isNativeAndroid || isNativeIos) {
            return {
                os: os,
                osLabel: osLabel,
                isDesktop: false,
                passkeyName: 'Device Biometric Verification',
                passkeyShort: 'device biometric verification',
                passkeyDesc: 'Fingerprint-only verification cannot be guaranteed on this device. Use your account password instead.',
                passkeyIcon: 'bi-shield-lock',
                passkeyBtnLabel: 'Use Password',
                passkeyUseBtn: 'Use Password',
                passkeyRetryName: 'Try again',
                passkeyPromptTitle: 'Device Biometric Verification',
                passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to continue.',
                passkeyPromptBtn: 'Continue',
                passkeyNoCredTitle: 'No biometric credential registered on this device',
                passkeyLinkTitle: 'Link this device',
                passkeyIncompleteTitle: 'Device verification incomplete',
                passkeyUnavailableTitle: 'Fingerprint verification unavailable',
                passkeyRegisterDesc: 'Strict fingerprint-only registration is unavailable on this device. Use your password or face verification.',
                passkeyVerifyTitle: 'Device verification',
                passkeyVerifyMessage: 'Fingerprint-only authentication is unavailable on this device. Sign in with your password.',
                faceDesc: 'Use the app camera to match your live face to the face registered for this account.'
            };
        }

        // ALL WebAuthn web browsers MUST be labeled "Device Passkey Verification".
        // Browsers cannot guarantee whether WebAuthn used fingerprint, face, PIN, or device password.
        return {
            os: os,
            osLabel: osLabel,
            isDesktop: isDesktop,
            passkeyName: 'Device Passkey Verification',
            passkeyShort: 'Device Passkey Verification',
            passkeyDesc: 'Use a WebAuthn passkey saved on this ' + osLabel + '. Your browser does not guarantee fingerprint-only authentication.',
            passkeyIcon: 'bi-shield-lock',
            passkeyBtnLabel: 'Verify with Device Passkey',
            passkeyUseBtn: 'Use Device Passkey Verification',
            passkeyRetryName: 'Try Device Passkey Verification again',
            passkeyPromptTitle: 'Device Passkey Verification',
            passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for a WebAuthn passkey registered on this ' + osLabel + '.',
            passkeyPromptBtn: 'Verify with Device Passkey',
            passkeyNoCredTitle: 'No Device Passkey registered on this ' + osLabel,
            passkeyLinkTitle: 'Register Device Passkey',
            passkeyIncompleteTitle: 'Device Passkey Verification incomplete',
            passkeyUnavailableTitle: 'Device Passkey Verification unavailable',
            passkeyRegisterDesc: 'Confirm your account password, then create a WebAuthn passkey on this device.',
            passkeyVerifyTitle: 'Device Passkey Verification',
            passkeyVerifyMessage: 'Follow your browser’s WebAuthn passkey prompt to continue.',
            faceDesc: 'Use your camera for a live face scan to verify liveness and sign in.'
        };
    }

    async function checkCamera() {
        if (!window.isSecureContext) {
            return { available: false, verified: true, cameraCount: 0, reason: 'insecure' };
        }
        if (typeof navigator === 'undefined' || !navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            return { available: false, verified: true, cameraCount: 0, reason: 'unsupported' };
        }
        var nativeIos = window.IOSBiometricBridge;
        if (nativeIos?.isNativeApp?.()) {
            var iosReady = fingerprintAvailable();
            return buildCapabilityDetail({
                available: iosReady,
                platformAvailable: iosReady,
                androidBridge: false,
                iosBridge: true,
                reason: iosReady ? null : 'unsupported'
            });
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
        var usesNativeAndroidPrompt = Boolean(base.androidBridge === true && platform.nativeAndroid);
        var usesNativeIos = Boolean(platform.nativeIos);
        var nativeBiometricCapabilities = base.nativeBiometricCapabilities || null;
        var modality = authModality(base);
        var guaranteesFingerprint = modality === 'fingerprint_only';

        var authenticatorLabel = guaranteesFingerprint
            ? 'Fingerprint Verification'
            : (modality === 'device_biometric'
                ? 'Device Biometric Verification'
                : 'Device Passkey Verification');

        var methodLabel = authenticatorLabel;

        var disclaimer = guaranteesFingerprint
            ? 'Verified hardware fingerprint-only key protection is active. Your biometric data stays on your device and never leaves secure hardware.'
            : (usesNativeAndroidPrompt || usesNativeIos
                ? 'Fingerprint-only authentication cannot be guaranteed on this device. Your biometric data stays on your device; use your account password instead.'
                : 'WebAuthn Device Passkey Verification confirms you locally through your browser authenticator. Browsers do not guarantee fingerprint-only authentication.');

        var detail = Object.assign({}, base, {
            platform: platform,
            authModality: modality,
            guaranteesFingerprint: guaranteesFingerprint,
            supportsFingerprintSpecificUi: guaranteesFingerprint,
            usesNativeAndroidPrompt: usesNativeAndroidPrompt,
            usesNativeIos: usesNativeIos,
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

        var nativeIos = window.IOSBiometricBridge;
        if (nativeIos?.isNativeApp?.()) {
            var iosReady = fingerprintAvailable();
            return buildCapabilityDetail({
                available: iosReady,
                platformAvailable: iosReady,
                androidBridge: false,
                iosBridge: true,
                reason: iosReady ? null : 'unsupported'
            });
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
            var diag = fingerprintDiagnostics();
            var explicitNativeUnavailable = Boolean(
                diag && diag.platform === 'android-apk'
                && (diag.fingerprint?.hardware?.status === 'unavailable'
                    || diag.fingerprint?.enrollment?.status === 'not-enrolled'
                    || diag.fingerprint?.hardware?.multiBiometricHardware === true)
            );
            if (!usable && !explicitNativeUnavailable) {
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
        fingerprintAvailable: fingerprintAvailable,
        authModality: authModality,
        fingerprintUnavailableReason: fingerprintUnavailableReason,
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
