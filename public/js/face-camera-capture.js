(function (globalScope) {
    'use strict';

    const activeStreams = new Set();

    // Phone sensors are 4:3. A 16:9 picture cuts off both sides of an upright phone, and the
    // live-person check needs to see what is around the face. Webcams are usually 16:9.
    const isPhone = () => globalScope.matchMedia?.('(pointer: fine)')?.matches === false;

    function constraints() {
        return {
            audio: false,
            video: {
                facingMode: { ideal: 'user' },
                width: { ideal: 1280, max: 1920 },
                height: { ideal: isPhone() ? 960 : 720, max: 1920 },
                frameRate: { ideal: 30, max: 30 },
                resizeMode: { ideal: 'none' },
            },
        };
    }

    function createCameraError(code, message, cause) {
        const err = new Error(message);
        err.code = code;
        err.error_code = code;
        err.name = cause?.name || code;
        if (cause) err.cause = cause;
        return err;
    }

    function classifyError(error) {
        if (error?.error_code && String(error.error_code).startsWith('CAMERA_')) {
            return { code: error.error_code, message: error.message };
        }
        const name = error?.name || '';
        if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
            return {
                code: 'CAMERA_PERMISSION_DENIED',
                message: 'Camera permission was denied. Allow camera access in your device or browser settings, then try again.',
            };
        }
        if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'NotSupportedError') {
            return {
                code: 'CAMERA_NOT_AVAILABLE',
                message: 'No camera was found. Connect a compatible front-facing camera or use another device.',
            };
        }
        if (name === 'NotReadableError' || name === 'TrackStartError') {
            return {
                code: 'CAMERA_INITIALIZATION_FAILED',
                message: 'The camera is busy or could not start. Close other camera apps and try again.',
            };
        }
        if (name === 'SecurityError') {
            return {
                code: 'CAMERA_INITIALIZATION_FAILED',
                message: 'Camera access requires a secure HTTPS connection. Open the secure site and try again.',
            };
        }
        if (name === 'OverconstrainedError' || name === 'ConstraintNotSatisfiedError') {
            return {
                code: 'CAMERA_INITIALIZATION_FAILED',
                message: 'This camera could not use the requested resolution. Close other apps and try again.',
            };
        }
        if (name === 'AbortError') {
            return {
                code: 'CAMERA_STREAM_INTERRUPTED',
                message: 'Camera startup was interrupted. Tap Retry to start a new scan.',
            };
        }
        return {
            code: 'CAMERA_INITIALIZATION_FAILED',
            message: error?.message || 'Unable to initialize the camera. Check permissions and try again.',
        };
    }

    async function checkPermission() {
        const perms = globalScope.navigator?.permissions;
        if (!perms || typeof perms.query !== 'function') {
            return { state: 'unknown' };
        }
        try {
            const status = await perms.query({ name: 'camera' });
            return { state: status?.state || 'unknown' };
        } catch (_) {
            // Safari / Firefox / WebViews may reject querying 'camera' permission name.
            return { state: 'unknown' };
        }
    }

    function stopStream(stream) {
        if (!stream) return;
        activeStreams.delete(stream);
        try {
            const tracks = typeof stream.getTracks === 'function' ? stream.getTracks() : [];
            tracks.forEach(track => {
                try { track.stop(); } catch (_) {}
            });
        } catch (_) {}
    }

    function stopAll() {
        Array.from(activeStreams).forEach(stopStream);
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

        // Prevent competing camera streams on rapid retries or component remounts.
        if (!mediaDevices && activeStreams.size > 0) {
            stopAll();
        }

        let stream;
        try {
            stream = await devices.getUserMedia(constraints());
        } catch (error) {
            // Older camera stacks can reject resizeMode, maximum bounds, or HD dimensions.
            // Retry progressively down to VGA and bare front-camera preferences while
            // keeping permission and busy-camera failures immediately actionable.
            if (!['OverconstrainedError', 'ConstraintNotSatisfiedError'].includes(error?.name)) throw error;
            const fallbacks = [
                {
                    audio: false,
                    video: {
                        facingMode: { ideal: 'user' },
                        width: { ideal: 1280 },
                        height: { ideal: isPhone() ? 960 : 720 },
                        frameRate: { ideal: 24 },
                    },
                },
                {
                    audio: false,
                    video: {
                        facingMode: { ideal: 'user' },
                        width: { ideal: 640 },
                        height: { ideal: 480 },
                    },
                },
                {
                    audio: false,
                    video: {
                        facingMode: { ideal: 'user' },
                    },
                },
            ];
            let lastErr = error;
            for (const candidate of fallbacks) {
                try {
                    stream = await devices.getUserMedia(candidate);
                    lastErr = null;
                    break;
                } catch (retryError) {
                    lastErr = retryError;
                    if (!['OverconstrainedError', 'ConstraintNotSatisfiedError'].includes(retryError?.name)) {
                        throw retryError;
                    }
                }
            }
            if (!stream && lastErr) throw lastErr;
        }

        if (stream && typeof stream.getTracks === 'function') {
            activeStreams.add(stream);
        }
        await preferSmoothVideo(stream?.getVideoTracks?.()[0]);
        return stream;
    }

    /**
     * Many budget webcams offer HD only at 5-15 fps but run smoothly at 640 x 480.
     * Smooth video matters more for a live scan, so step down once, before the
     * preview starts. Every failure keeps the stream the browser already chose.
     */
    async function preferSmoothVideo(track, timeoutMs = 600) {
        if (typeof track?.applyConstraints !== 'function') return false;
        let settings, limits;
        try {
            settings = track.getSettings?.() || {};
            limits = track.getCapabilities?.()?.frameRate;
        } catch (_) { return false; }
        if (!(settings.frameRate > 0 && settings.frameRate < 20)
            || Math.max(settings.width || 0, settings.height || 0) <= 640
            || (Number.isFinite(limits?.max) && limits.max < 20)) return false;
        let timer;
        try {
            return await Promise.race([
                track.applyConstraints({
                    facingMode: { ideal: 'user' },
                    width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { ideal: 30 },
                }).then(() => true),
                new Promise(resolve => { timer = setTimeout(() => resolve(false), timeoutMs); }),
            ]);
        } catch (_) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    async function waitForLiveVideo(video, stream, { timeoutMs = 8000, signal = null } = {}) {
        if (!video || !stream) {
            throw createCameraError('CAMERA_INITIALIZATION_FAILED', 'Video preview element or stream unavailable.');
        }
        const track = typeof stream.getVideoTracks === 'function' ? stream.getVideoTracks()[0] : null;
        if (!track || track.readyState === 'ended') {
            throw createCameraError('CAMERA_STREAM_INTERRUPTED', 'Camera track ended before live video started.');
        }

        video.srcObject = stream;
        if (typeof video.play === 'function') {
            try {
                await video.play();
            } catch (err) {
                throw createCameraError('CAMERA_INITIALIZATION_FAILED', 'Could not start live camera preview.', err);
            }
        }

        const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now();
        return new Promise((resolve, reject) => {
            let settled = false;
            let pollTimer = null;
            let deadlineTimer = null;

            const finish = (ok, value) => {
                if (settled) return;
                settled = true;
                clearTimeout(pollTimer);
                clearTimeout(deadlineTimer);
                signal?.removeEventListener?.('abort', onAbort);
                track.removeEventListener?.('ended', onTrackEnded);
                if (ok) resolve(value);
                else reject(value);
            };

            const onAbort = () => finish(false, createCameraError('CAMERA_STREAM_INTERRUPTED', 'Camera startup was canceled.'));
            const onTrackEnded = () => finish(false, createCameraError('CAMERA_STREAM_INTERRUPTED', 'The live camera stream was interrupted.'));

            if (signal?.aborted) {
                onAbort();
                return;
            }
            signal?.addEventListener?.('abort', onAbort, { once: true });
            track.addEventListener?.('ended', onTrackEnded, { once: true });

            deadlineTimer = setTimeout(() => {
                finish(false, createCameraError(
                    'CAMERA_FRAME_UNAVAILABLE',
                    'The camera opened but did not deliver live video frames. Close other camera apps and retry.'
                ));
            }, timeoutMs);

            const hasValidFrame = () => (
                track.readyState === 'live'
                && Number(video.readyState) >= 2
                && Number(video.videoWidth) >= 240
                && Number(video.videoHeight) >= 240
            );

            if (typeof video.requestVideoFrameCallback === 'function') {
                const onFrame = () => {
                    if (hasValidFrame()) {
                        const now = typeof performance !== 'undefined' ? performance.now() : Date.now();
                        finish(true, {
                            width: video.videoWidth,
                            height: video.videoHeight,
                            readyMs: Math.round(now - startedAt),
                        });
                        return;
                    }
                    if (!settled) video.requestVideoFrameCallback(onFrame);
                };
                try {
                    video.requestVideoFrameCallback(onFrame);
                } catch (_) {
                    // Fallback to polling below
                }
            }

            const poll = () => {
                if (settled) return;
                if (track.readyState !== 'live') {
                    onTrackEnded();
                    return;
                }
                if (hasValidFrame()) {
                    const now = typeof performance !== 'undefined' ? performance.now() : Date.now();
                    finish(true, {
                        width: video.videoWidth,
                        height: video.videoHeight,
                        readyMs: Math.round(now - startedAt),
                    });
                    return;
                }
                pollTimer = setTimeout(poll, 50);
            };
            poll();
        });
    }

    /**
     * Open a lifecycle-managed front camera session that checks permissions, confirms active
     * video frames + valid dimensions, monitors track interruptions/mute/backgrounding,
     * and guarantees idempotent track cleanup.
     */
    async function openManaged({ video, signal = null, timeoutMs = 8000, onInterrupted = null, mediaDevices = null } = {}) {
        const perm = await checkPermission();
        if (perm.state === 'denied') {
            throw createCameraError(
                'CAMERA_PERMISSION_DENIED',
                'Camera permission is blocked. Enable camera permission in your browser or device settings, then retry.'
            );
        }

        let stream;
        try {
            stream = await open(mediaDevices);
        } catch (err) {
            const mapped = classifyError(err);
            throw createCameraError(mapped.code, mapped.message, err);
        }

        if (signal?.aborted) {
            stopStream(stream);
            throw createCameraError('CAMERA_STREAM_INTERRUPTED', 'Camera startup was canceled.');
        }

        const track = typeof stream.getVideoTracks === 'function' ? stream.getVideoTracks()[0] : null;
        let disposed = false;
        let muteTimer = null;

        const notifyInterrupt = (code, message) => {
            if (disposed) return;
            dispose();
            if (typeof onInterrupted === 'function') {
                onInterrupted({ code, message });
            }
        };

        const onEnded = () => notifyInterrupt('CAMERA_STREAM_INTERRUPTED', 'The live camera disconnected. Tap Retry to restart the camera.');
        const onMute = () => {
            clearTimeout(muteTimer);
            muteTimer = setTimeout(() => {
                if (!disposed && track && (track.muted || track.readyState !== 'live')) {
                    notifyInterrupt('CAMERA_FRAME_UNAVAILABLE', 'The camera stopped sending video frames. Check other apps and retry.');
                }
            }, 2500);
        };
        const onUnmute = () => clearTimeout(muteTimer);

        track?.addEventListener?.('ended', onEnded, { once: true });
        track?.addEventListener?.('mute', onMute);
        track?.addEventListener?.('unmute', onUnmute);

        const dispose = () => {
            if (disposed) return;
            disposed = true;
            clearTimeout(muteTimer);
            track?.removeEventListener?.('ended', onEnded);
            track?.removeEventListener?.('mute', onMute);
            track?.removeEventListener?.('unmute', onUnmute);
            stopStream(stream);
            if (video && video.srcObject === stream) {
                video.srcObject = null;
            }
        };

        let metrics = null;
        if (video) {
            try {
                [metrics] = await Promise.all([
                    waitForLiveVideo(video, stream, { timeoutMs, signal }),
                    requestContinuousAutofocus(track),
                ]);
                if (signal?.aborted || disposed || track?.readyState !== 'live') {
                    throw createCameraError('CAMERA_STREAM_INTERRUPTED', 'Camera startup was canceled.');
                }
            } catch (err) {
                dispose();
                throw err;
            }
        }

        return {
            stream,
            track,
            metrics,
            isActive: () => !disposed && Boolean(track && track.readyState === 'live' && !track.muted),
            pausePreview: () => {
                if (!disposed && track) track.enabled = false;
            },
            resumePreview: async () => {
                if (disposed || !track || track.readyState !== 'live') {
                    return false;
                }
                track.enabled = true;
                if (video && typeof video.play === 'function') {
                    try { await video.play(); } catch (_) {}
                }
                return true;
            },
            stop: dispose,
        };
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

    function inspectCameraTrack(track, video = null) {
        let settings = {}, capabilities = {};
        try { settings = track?.getSettings?.() || {}; } catch (_) {}
        try { capabilities = track?.getCapabilities?.() || {}; } catch (_) {}
        const width = Number(video?.videoWidth || settings.width || 0);
        const height = Number(video?.videoHeight || settings.height || 0);
        const longSide = Math.max(width, height);
        const shortSide = Math.min(width, height);
        const frameRate = Number.isFinite(settings.frameRate) && settings.frameRate > 0
            ? Number(settings.frameRate)
            : null;
        const focusModes = Array.isArray(capabilities.focusMode) ? capabilities.focusMode : [];
        const fixedFocus = focusModes.length > 0
            && !focusModes.includes('continuous')
            && !focusModes.includes('auto');
        const resolutionTier = longSide >= 1600 ? 'fhd'
            : longSide >= 960 ? 'hd'
            : (longSide >= 600 && shortSide >= 440) ? 'vga'
            : longSide > 0 ? 'sd' : 'unknown';
        const fpsTier = frameRate !== null && frameRate <= 16 ? 'low'
            : frameRate !== null && frameRate >= 28 ? 'high' : 'normal';
        return { width, height, longSide, shortSide, frameRate, fixedFocus, resolutionTier, fpsTier };
    }

    // Give the preview box the camera's own shape, so no empty bars show beside the picture. Also after the phone is turned.
    function fitPreview(video) {
        const fit = () => {
            const ratio = video?.videoWidth / video?.videoHeight;
            if (ratio > 0 && Number.isFinite(ratio)) video.parentElement?.style?.setProperty('--camera-aspect', String(Math.min(16 / 9, Math.max(9 / 16, ratio))));
        };
        fit();
        if (video) video.onresize = fit;
    }

    globalScope.FaceCameraCapture = Object.freeze({
        constraints,
        open,
        openManaged,
        waitForLiveVideo,
        checkPermission,
        classifyError,
        stopStream,
        stopAll,
        requestContinuousAutofocus,
        fitPreview,
        preferSmoothVideo,
        inspectCameraTrack,
        diagnostics: () => lastCamera && { ...lastCamera },
    });
})(typeof window === 'undefined' ? globalThis : window);
