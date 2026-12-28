(function (globalScope) {
    'use strict';

    const ERROR_MESSAGES = Object.freeze({
        CAMERA_PERMISSION_DENIED: 'Camera permission was denied. Allow camera access in your device or browser settings and retry.',
        CAMERA_NOT_AVAILABLE: 'No compatible front-facing camera was found on this device. Use device verification or another device.',
        CAMERA_INITIALIZATION_FAILED: 'Could not initialize the camera. Close other camera apps and try again.',
        CAMERA_STREAM_INTERRUPTED: 'The camera video stream was interrupted. Keep the app in the foreground and retry.',
        CAMERA_FRAME_UNAVAILABLE: 'The camera did not produce live video frames. Restart the camera and retry.',
        NO_FACE_DETECTED: 'Move your face into the frame and look directly at the camera.',
        MULTIPLE_FACES_DETECTED: 'Multiple faces were detected. Keep only your face inside the frame.',
        FACE_NOT_CENTERED: 'Keep your face in the middle of the picture.',
        FACE_TOO_CLOSE: 'Move slightly farther away so your full face fits inside the frame.',
        FACE_TOO_FAR: 'Move slightly closer to the camera.',
        POOR_LIGHTING: 'Improve the lighting. Face an even light source and avoid strong backlight.',
        FACE_IMAGE_TOO_BLURRY: 'The image was too blurry. Hold still while the camera focuses.',
        FACE_OBSTRUCTED: 'Remove anything covering your face so both eyes, nose, and mouth are visible.',
        FACE_GLARE_DETECTED: 'Reduce glare on your glasses or face. Tilt your chin slightly down or turn away from bright direct light, then retry.',
        INCOMPLETE_CAPTURE: 'Live verification capture did not finish. Tap Retry to start a new scan.',
        INSUFFICIENT_SAMPLES: 'Three distinct, clear face samples are required before registration can continue.',
        LIVENESS_SESSION_CREATION_FAILED: 'Could not start a live verification session. Retry shortly, use device verification, or ask your teacher for help.',
        LIVENESS_SESSION_EXPIRED: 'Your live verification session expired. Tap Retry to start a fresh session.',
        LIVENESS_SESSION_MISMATCH: 'This verification session does not match your account or device. Start a new scan.',
        LIVENESS_NETWORK_TIMEOUT: 'Connection timed out while verifying your scan — please check your network and retry.',
        LIVENESS_MOTION_REQUIRED: 'Subtle live movement is needed to confirm presence. Look at the camera and blink naturally or gently nod while retrying.',
        LIVENESS_RATE_LIMITED: 'Too many scan attempts in a short time. Wait a moment before trying again.',
        LIVENESS_VERIFICATION_FAILED: 'Live human presence could not be verified. Look directly into the live camera in even light (static photos cannot verify liveness), or use device verification.',
        FACE_MATCH_FAILED: 'Your live face did not match the registered biometric profile. Retry in even lighting.',
        FACE_ALREADY_REGISTERED: 'This face is already registered on another account. Each account needs its own face. If this is your only account, or you have an identical twin, ask your school administrator for help.',
        BIOMETRIC_STORAGE_FAILED: 'Your biometric registration could not be saved securely. Please retry.',
        BACKEND_VERIFICATION_ERROR: 'Biometric verification encountered a server error. Please retry shortly.',
    });

    function createBiometricError(code, message) {
        const canonical = ERROR_MESSAGES[code] ? code : 'BACKEND_VERIFICATION_ERROR';
        const err = new Error(message || ERROR_MESSAGES[canonical]);
        err.code = canonical;
        err.error_code = canonical;
        return err;
    }

    function errorMessage(code, fallback) {
        if (code && ERROR_MESSAGES[code]) return ERROR_MESSAGES[code];
        return fallback || ERROR_MESSAGES.BACKEND_VERIFICATION_ERROR;
    }

    function detectNativeBridge() {
        if (globalScope.AndroidFaceBiometricBridge
            && typeof globalScope.AndroidFaceBiometricBridge.startFaceLivenessSession === 'function') {
            return { platform: 'android', bridge: globalScope.AndroidFaceBiometricBridge };
        }
        if (globalScope.IOSFaceBiometricBridge
            && typeof globalScope.IOSFaceBiometricBridge.startFaceLivenessSession === 'function') {
            return { platform: 'ios', bridge: globalScope.IOSFaceBiometricBridge };
        }
        return null;
    }

    function loadExternalScript(url) {
        return new Promise((resolve, reject) => {
            if (!url || typeof document === 'undefined') {
                reject(createBiometricError('LIVENESS_SESSION_CREATION_FAILED', 'Provider SDK script URL is not configured.'));
                return;
            }
            const existing = document.querySelector(`script[data-biometric-sdk="${url}"]`);
            if (existing && existing.dataset.loaded === '1') {
                resolve();
                return;
            }
            const script = document.createElement('script');
            script.src = url;
            script.async = true;
            script.dataset.biometricSdk = url;
            script.onload = () => {
                script.dataset.loaded = '1';
                resolve();
            };
            script.onerror = () => reject(createBiometricError('LIVENESS_NETWORK_TIMEOUT', 'Could not load the live biometric verification SDK.'));
            document.head.appendChild(script);
        });
    }

    async function runNativeBridgeSession(nativeInfo, session, signal) {
        if (signal?.aborted) {
            throw createBiometricError('INCOMPLETE_CAPTURE', 'Live verification was canceled.');
        }
        const payload = JSON.stringify({
            session_id: session.session_id,
            provider: session.provider,
            provider_session_id: session.provider_session_id,
            client_payload: session.client_payload || {},
        });
        const raw = await nativeInfo.bridge.startFaceLivenessSession(payload);
        const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
        if (!parsed || parsed.cancelled) {
            throw createBiometricError('INCOMPLETE_CAPTURE', 'Live verification was canceled.');
        }
        if (parsed.error_code) {
            throw createBiometricError(parsed.error_code, parsed.message);
        }
        return parsed;
    }

    /**
     * Launch official FaceTec Browser SDK 3D FaceScan session using backend-issued sessionToken.
     * Static photos are NEVER substituted for a genuine FaceTec 3D FaceScan.
     */
    async function runFaceTecBrowserSession(session, { onStage, signal } = {}) {
        const clientPayload = session.client_payload || {};
        const token = clientPayload.session_token || session.provider_session_id;
        const deviceKey = clientPayload.device_key_identifier;
        const publicEncKey = clientPayload.public_face_scan_encryption_key;
        const sdkUrl = clientPayload.browser_sdk_url || session.capabilities?.facetec?.browser_sdk_url || '';

        if (!token || !deviceKey) {
            throw createBiometricError('LIVENESS_SESSION_CREATION_FAILED', 'FaceTec session parameters are incomplete.');
        }

        if (!globalScope.FaceTecSDK && sdkUrl) {
            await loadExternalScript(sdkUrl);
        }

        const sdk = globalScope.FaceTecSDK;
        if (!sdk || typeof sdk.FaceTecSession !== 'function') {
            throw createBiometricError(
                'LIVENESS_SESSION_CREATION_FAILED',
                'FaceTec 3D Browser SDK is not installed on this client. Use the official app or device verification.'
            );
        }

        onStage?.('capturing', 'Starting FaceTec 3D live camera verification…');

        await new Promise((resolve, reject) => {
            if (typeof sdk.initializeInDevelopmentMode !== 'function' && typeof sdk.initializeInProductionMode !== 'function') {
                resolve();
                return;
            }
            const onInit = initialized => {
                if (initialized) resolve();
                else reject(createBiometricError('LIVENESS_SESSION_CREATION_FAILED', 'FaceTec 3D SDK could not initialize in this browser.'));
            };
            if (clientPayload.production_key_text && typeof sdk.initializeInProductionMode === 'function') {
                sdk.initializeInProductionMode(clientPayload.production_key_text, deviceKey, publicEncKey || '', onInit);
            } else {
                sdk.initializeInDevelopmentMode(deviceKey, publicEncKey || '', onInit);
            }
        });

        if (signal?.aborted) {
            throw createBiometricError('INCOMPLETE_CAPTURE', 'FaceTec 3D capture was canceled.');
        }

        return new Promise((resolve, reject) => {
            let settled = false;
            const finish = (ok, val) => {
                if (settled) return;
                settled = true;
                if (ok) resolve(val);
                else reject(val);
            };

            const processor = {
                processSessionResultWhileFaceTecSDKWaits(sessionResult, faceScanResultCallback) {
                    if (!sessionResult || !sessionResult.faceScan) {
                        faceScanResultCallback?.cancel?.();
                        finish(false, createBiometricError('INCOMPLETE_CAPTURE', '3D FaceScan capture did not finish. Retry live verification.'));
                        return;
                    }
                    const ua = typeof sdk.createFaceTecAPIUserAgentString === 'function'
                        ? sdk.createFaceTecAPIUserAgentString(sessionResult.sessionId || '')
                        : navigator.userAgent;

                    finish(true, {
                        provider: 'facetec',
                        session_id: session.session_id,
                        provider_session_id: session.provider_session_id,
                        face_scan: sessionResult.faceScan,
                        audit_trail_image: Array.isArray(sessionResult.auditTrail) ? (sessionResult.auditTrail[0] || '') : '',
                        low_quality_audit_trail_image: Array.isArray(sessionResult.lowQualityAuditTrail) ? (sessionResult.lowQualityAuditTrail[0] || '') : '',
                        client_user_agent: ua,
                        _facetecCallback: faceScanResultCallback,
                    });
                },
                onFaceTecSDKCompletelyDone() {
                    if (!settled) {
                        finish(false, createBiometricError('INCOMPLETE_CAPTURE', 'Live 3D capture was closed before completion.'));
                    }
                },
            };

            try {
                new sdk.FaceTecSession(processor, token);
            } catch (err) {
                finish(false, createBiometricError('CAMERA_INITIALIZATION_FAILED', err?.message || 'Could not launch FaceTec 3D camera session.'));
            }
        });
    }

    /**
     * Launch official AWS Amplify Rekognition FaceLivenessDetector session.
     * Never substitutes a webcam screenshot for Rekognition live video streaming.
     */
    async function runAwsRekognitionSession(session, { container, onStage, signal } = {}) {
        const clientPayload = session.client_payload || {};
        const awsSessionId = clientPayload.session_id || session.provider_session_id;
        const region = clientPayload.region || '';
        const sdkUrl = clientPayload.amplify_sdk_url || session.capabilities?.aws_rekognition?.amplify_sdk_url || '';

        if (!awsSessionId || !region) {
            throw createBiometricError('LIVENESS_SESSION_CREATION_FAILED', 'Amazon Rekognition Face Liveness session parameters are missing.');
        }

        if (!globalScope.SmartAttendanceAwsLiveness && sdkUrl) {
            await loadExternalScript(sdkUrl);
        }

        const host = globalScope.SmartAttendanceAwsLiveness;
        if (!host || typeof host.startSession !== 'function') {
            throw createBiometricError(
                'LIVENESS_SESSION_CREATION_FAILED',
                'Amazon Rekognition Amplify FaceLivenessDetector is not mounted in this browser. Use a supported browser or device verification.'
            );
        }

        onStage?.('capturing', 'Streaming live video to Amazon Rekognition Face Liveness…');

        try {
            await host.startSession({
                sessionId: awsSessionId,
                region,
                container,
                signal,
                onProgress: msg => onStage?.('liveness', msg),
            });
        } catch (err) {
            if (err?.error_code) throw err;
            const state = String(err?.state || err?.name || '').toUpperCase();
            if (state.includes('TIMEOUT')) {
                throw createBiometricError('LIVENESS_NETWORK_TIMEOUT');
            }
            if (state.includes('CAMERA_ACCESS_ERROR') || state.includes('NOTALLOWED')) {
                throw createBiometricError('CAMERA_PERMISSION_DENIED');
            }
            if (state.includes('FACE_DISTANCE')) {
                throw createBiometricError('FACE_TOO_CLOSE');
            }
            if (state.includes('MULTIPLE_FACES')) {
                throw createBiometricError('MULTIPLE_FACES_DETECTED');
            }
            if (state.includes('NO_FACE') || state.includes('FACE_NOT_DETECTED')) {
                throw createBiometricError('NO_FACE_DETECTED');
            }
            if (state.includes('GLARE')) {
                throw createBiometricError('FACE_GLARE_DETECTED');
            }
            if (state.includes('LIGHT') || state.includes('DARK') || state.includes('BRIGHT')) {
                throw createBiometricError('POOR_LIGHTING');
            }
            if (state.includes('BLUR') || state.includes('FOCUS')) {
                throw createBiometricError('FACE_IMAGE_TOO_BLURRY');
            }
            if (state.includes('CANCEL') || state.includes('ABORT')) {
                throw createBiometricError('INCOMPLETE_CAPTURE', 'Live verification was canceled.');
            }
            throw createBiometricError('LIVENESS_VERIFICATION_FAILED', err?.message);
        }

        return {
            provider: 'aws_rekognition',
            session_id: session.session_id,
            provider_session_id: awsSessionId,
        };
    }

    /**
     * Execute the appropriate genuine live liveness capture SDK for the backend-selected provider.
     */
    async function runSession(session, options = {}) {
        const provider = session?.provider;
        const nativeInfo = detectNativeBridge();

        if (nativeInfo && (provider === 'facetec' || provider === 'aws_rekognition')) {
            try {
                const capsRaw = typeof nativeInfo.bridge.getFaceLivenessCapabilities === 'function'
                    ? nativeInfo.bridge.getFaceLivenessCapabilities()
                    : null;
                const caps = typeof capsRaw === 'string' ? JSON.parse(capsRaw) : capsRaw;
                if (caps && Array.isArray(caps.supported_providers) && caps.supported_providers.includes(provider)) {
                    return await runNativeBridgeSession(nativeInfo, session, options.signal);
                }
            } catch (err) {
                if (err?.error_code) throw err;
            }
        }

        if (provider === 'facetec') {
            return runFaceTecBrowserSession(session, options);
        }
        if (provider === 'aws_rekognition') {
            return runAwsRekognitionSession(session, options);
        }
        throw createBiometricError('LIVENESS_SESSION_CREATION_FAILED', `Unsupported liveness provider: ${provider || 'unknown'}`);
    }

    function completeProviderUI(captureResult, backendResult) {
        const cb = captureResult?._facetecCallback;
        if (!cb) return;
        try {
            if (backendResult?.success && backendResult?.scan_result_blob && typeof cb.proceedToNextStep === 'function') {
                cb.proceedToNextStep(backendResult.scan_result_blob);
            } else if (typeof cb.cancel === 'function') {
                cb.cancel();
            }
        } catch (_) {}
    }

    globalScope.FaceLivenessSDK = Object.freeze({
        ERROR_MESSAGES,
        createBiometricError,
        errorMessage,
        detectNativeBridge,
        runSession,
        completeProviderUI,
    });
})(typeof window === 'undefined' ? globalThis : window);
