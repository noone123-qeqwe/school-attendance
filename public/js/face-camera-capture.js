(function (globalScope) {
    'use strict';

    function constraints() {
        return {
            audio: false,
            video: {
                facingMode: { ideal: 'user' },
                width: { ideal: 640, max: 960 },
                height: { ideal: 640, max: 960 },
                frameRate: { ideal: 24, max: 30 },
                resizeMode: { ideal: 'crop-and-scale' },
            },
        };
    }

    async function open(mediaDevices) {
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
                    width: { ideal: 640 },
                    height: { ideal: 640 },
                    frameRate: { ideal: 24 },
                },
            });
        }
    }

    async function requestContinuousAutofocus(track, timeoutMs = 350) {
        if (!track || typeof track.applyConstraints !== 'function') return false;
        let modes;
        try { modes = track.getCapabilities?.().focusMode; } catch (_) { return false; }
        if (!Array.isArray(modes) || !modes.includes('continuous')) return false;

        let timer;
        try {
            return await Promise.race([
                track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).then(() => true),
                new Promise(resolve => { timer = setTimeout(() => resolve(false), timeoutMs); }),
            ]);
        } catch (_) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    globalScope.FaceCameraCapture = Object.freeze({ constraints, open, requestContinuousAutofocus });
})(typeof window === 'undefined' ? globalThis : window);
