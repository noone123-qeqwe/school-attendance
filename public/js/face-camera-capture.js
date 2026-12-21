(function (globalScope) {
    'use strict';

    function constraints() {
        return {
            audio: false,
            video: {
                facingMode: { ideal: 'user' },
                width: { ideal: 1280, max: 1920 },
                height: { ideal: 720, max: 1920 },
                frameRate: { ideal: 30, max: 30 },
                resizeMode: { ideal: 'none' },
            },
        };
    }

    const diagnostics = globalScope.document?.currentScript?.dataset.diagnostics === 'on';
    let lastCamera = null;
    async function open(mediaDevices) {
        if (!diagnostics) return requestCamera(mediaDevices);
        lastCamera = { status: 'OPENING' };
        try {
            const stream = await requestCamera(mediaDevices);
            lastCamera = { status: 'READY' };
            try {
                const settings = stream.getVideoTracks()[0].getSettings();
                for (const key of ['width', 'height', 'frameRate']) {
                    if (Number.isFinite(settings[key])) lastCamera[key] = settings[key];
                }
            } catch (_) { /* Some WebViews omit getSettings. */ }
            return stream;
        } catch (error) {
            lastCamera = { status: 'CAMERA_INITIALIZATION_FAILED' };
            throw error;
        }
    }

    async function requestCamera(mediaDevices) {
        const devices = mediaDevices || globalScope.navigator?.mediaDevices;
        if (typeof devices?.getUserMedia !== 'function') {
            const error = new Error('Camera access is not available in this browser.');
            error.name = 'NotSupportedError';
            throw error;
        }

        try {
            return await devices.getUserMedia(constraints());
        } catch (error) {
            // Older camera stacks can reject resizeMode or a maximum resolution.
            // Retry with ideal-only sizing while preserving the front camera and
            // frame-rate preference. Permission and busy-camera failures remain
            // actionable and are not retried as a different capture request.
            if (!['OverconstrainedError', 'ConstraintNotSatisfiedError'].includes(error?.name)) throw error;
            return devices.getUserMedia({
                audio: false,
                video: {
                    facingMode: { ideal: 'user' },
                    width: { ideal: 1280 },
                    height: { ideal: 720 },
                    frameRate: { ideal: 24 },
                },
            });
        }
    }

    async function requestContinuousAutofocus(track, timeoutMs = 350) {
        if (!track || typeof track.applyConstraints !== 'function') return false;
        let capabilities;
        try { capabilities = track.getCapabilities?.(); } catch (_) { return false; }
        const advanced = ['focusMode', 'whiteBalanceMode', 'exposureMode']
            .filter(key => Array.isArray(capabilities?.[key]) && capabilities[key].includes('continuous'))
            .map(key => ({ [key]: 'continuous' }));
        if (!advanced.length) return false;

        let timer;
        try {
            return await Promise.race([
                track.applyConstraints({ advanced }).then(() => true),
                new Promise(resolve => { timer = setTimeout(() => resolve(false), timeoutMs); }),
            ]);
        } catch (_) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    globalScope.FaceCameraCapture = Object.freeze({
        constraints, open, requestContinuousAutofocus, diagnostics: () => lastCamera && { ...lastCamera },
    });
})(typeof window === 'undefined' ? globalThis : window);
