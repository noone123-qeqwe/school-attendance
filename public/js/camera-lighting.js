(function (globalScope) {
    'use strict';

    const TARGET_LUMA = 112;
    const ACTIVATE_LUMA = 82;
    const HOLD_LOW_LUMA = 94;
    const HOLD_HIGH_LUMA = 146;
    const TRIM_LUMA = 188;
    const TRIM_RELEASE_LUMA = 158;
    const HIGHLIGHT_SOFT = 0.045;
    const HIGHLIGHT_HARD = 0.09;
    const MIN_BOOST = -0.25;
    const MAX_BOOST = 1.0;
    const MAX_SCREEN_FILL = 0.72;

    // Webcam scans of a real face were refused below about 115, so a computer screen helps before that.
    const ROOM_LIGHT_ON_LUMA = 122;
    const ROOM_LIGHT_OFF_LUMA = 185;
    const ROOM_LIGHT_MIN_WIDTH = 900;
    // A webcam set for a dark room glares for a second or two before it adapts to the light.
    const ROOM_LIGHT_SETTLE_MS = 2000;
    const ROOM_LIGHT_LEVELS = [1, 0.6, 0.35];

    const SAMPLE_WIDTH = 64;
    const SAMPLE_HEIGHT = 48;
    const INITIAL_SAMPLE_DELAY_MS = 120;
    const SAMPLE_INTERVAL_MS = 320;
    const DARK_START_INTERVAL_MS = 180;
    const FACE_READING_TTL_MS = 450;
    const WARMUP_MS = 1000;
    const MAX_WARMUP_BLANK_FRAMES = 3;

    const EMA_LUMA_ALPHA = 0.32;
    const EMA_HIGHLIGHT_ALPHA = 0.40;
    const MIN_HARDWARE_INTERVAL_MS = 650;
    const NATIVE_BRIGHTNESS_INTERVAL_MS = 450;
    const FILL_FADE_MS = 420;

    const MAX_EXPOSURE_LIFT_EV = 2.0;
    const MAX_EXPOSURE_TRIM_EV = 1.0;
    const MIN_EXPOSURE_DELTA = 0.15;
    const RESTORE_TIMEOUT_MS = 1500;
    const MAX_HARDWARE_MISMATCHES = 2;

    const NATIVE_FILL_ON_THRESHOLD = 0.22;
    const NATIVE_FILL_OFF_THRESHOLD = 0.14;
    const NATIVE_BRIGHTNESS_MIN = 0.55;
    const NATIVE_BRIGHTNESS_MAX = 0.78;
    const NATIVE_BRIGHTNESS_STEP = 0.05;

    const instances = new WeakMap();

    function clamp(value, min, max) {
        return Math.max(min, Math.min(max, value));
    }

    function round3(value) {
        return Math.round(value * 1000) / 1000;
    }

    function normalizeRange(candidate) {
        if (!candidate || !Number.isFinite(candidate.min) || !Number.isFinite(candidate.max) || candidate.max <= candidate.min) {
            return null;
        }
        const span = candidate.max - candidate.min;
        const step = Number.isFinite(candidate.step) && candidate.step > 0 ? candidate.step : span / 100;
        return { min: candidate.min, max: candidate.max, step, span };
    }

    function quantize(value, range) {
        const clamped = clamp(value, range.min, range.max);
        const snapped = range.min + Math.round((clamped - range.min) / range.step) * range.step;
        return round3(clamp(snapped, range.min, range.max));
    }

    /**
     * Center-weighted Rec. 601 luminance metering tuned for a centered face oval.
     * Tracks highlight clipping ratio inside the face oval to protect skin tones.
     */
    function meterImageData(data, width, height) {
        if (!data || width <= 0 || height <= 0) return null;
        const stridePx = (width >= 32 && height >= 24) ? 2 : 1;
        const cx = width * 0.5;
        const cy = height * 0.44;
        const faceRx = Math.max(1, width * 0.22);
        const faceRy = Math.max(1, height * 0.30);
        const ringRx = Math.max(1, width * 0.40);
        const ringRy = Math.max(1, height * 0.44);

        let faceSum = 0;
        let faceCount = 0;
        let faceHighlights = 0;
        let ringSum = 0;
        let ringCount = 0;
        let maxChannel = 0;

        for (let y = 0; y < height; y += stridePx) {
            const dyFace = (y - cy) / faceRy;
            const dyRing = (y - cy) / ringRy;
            const dyFace2 = dyFace * dyFace;
            const dyRing2 = dyRing * dyRing;
            if (dyRing2 > 1 && dyFace2 > 1) continue;

            for (let x = 0; x < width; x += stridePx) {
                const dxRing = (x - cx) / ringRx;
                const inRing = (dxRing * dxRing + dyRing2) <= 1;
                if (!inRing) continue;

                const idx = (y * width + x) * 4;
                const r = data[idx];
                const g = data[idx + 1];
                const b = data[idx + 2];
                const peak = r > g ? (r > b ? r : b) : (g > b ? g : b);
                if (peak > maxChannel) maxChannel = peak;
                const luma = r * 0.299 + g * 0.587 + b * 0.114;

                const dxFace = (x - cx) / faceRx;
                if ((dxFace * dxFace + dyFace2) <= 1) {
                    faceSum += luma;
                    faceCount++;
                    if (luma >= 236 || peak >= 248) faceHighlights++;
                } else {
                    ringSum += luma;
                    ringCount++;
                }
            }
        }

        if (faceCount === 0 && ringCount === 0) return null;
        const faceLuma = faceCount > 0 ? faceSum / faceCount : ringSum / ringCount;
        const surroundLuma = ringCount > 0 ? ringSum / ringCount : faceLuma;
        const luma = (faceCount > 0 && ringCount > 0) ? (faceLuma * 0.78 + surroundLuma * 0.22) : faceLuma;
        const highlightRatio = faceCount > 0 ? faceHighlights / faceCount : 0;

        return {
            luma,
            faceLuma,
            surroundLuma,
            highlightRatio,
            maxChannel,
            isBlank: maxChannel <= 2 && luma <= 1,
        };
    }

    /**
     * Pure closed-loop update with EMA smoothing, hysteresis deadband,
     * highlight protection, direction-reversal dwell, and slew-rate limiting.
     */
    function stepController(prev, sample) {
        const smoothedLuma = prev.smoothedLuma === null
            ? sample.luma
            : prev.smoothedLuma + EMA_LUMA_ALPHA * (sample.luma - prev.smoothedLuma);
        const smoothedHighlights = prev.smoothedHighlights === null
            ? sample.highlightRatio
            : prev.smoothedHighlights + EMA_HIGHLIGHT_ALPHA * (sample.highlightRatio - prev.smoothedHighlights);

        let dir = 0;
        let rawDelta = 0;
        let urgent = false;

        if (smoothedHighlights >= HIGHLIGHT_HARD) {
            dir = -1;
            rawDelta = -0.15;
            urgent = true;
        } else if (prev.boost > 0 && smoothedHighlights >= HIGHLIGHT_SOFT) {
            dir = -1;
            rawDelta = -0.07;
            urgent = false;
        } else if (prev.boost > 0) {
            if (smoothedLuma < HOLD_LOW_LUMA) {
                dir = 1;
                const error = TARGET_LUMA - smoothedLuma;
                const maxUp = (smoothedLuma < 50 && prev.boost < 0.45) ? 0.16 : 0.09;
                rawDelta = Math.min(maxUp, Math.max(0.03, (error / TARGET_LUMA) * 0.22));
                urgent = (HOLD_LOW_LUMA - smoothedLuma) >= 28;
            } else if (smoothedLuma > HOLD_HIGH_LUMA) {
                dir = -1;
                const excess = smoothedLuma - TARGET_LUMA;
                urgent = smoothedLuma >= 175;
                const maxDown = smoothedLuma >= 195 ? 0.16 : (urgent ? 0.12 : 0.08);
                rawDelta = -Math.min(maxDown, Math.max(0.03, (excess / 100) * 0.18));
            }
        } else if (prev.boost < 0) {
            if (smoothedLuma > TRIM_LUMA) {
                dir = -1;
                rawDelta = -0.06;
                urgent = smoothedLuma >= 210;
            } else if (smoothedLuma < TRIM_RELEASE_LUMA) {
                dir = 1;
                rawDelta = 0.06;
                urgent = smoothedLuma < 120;
            }
        } else {
            if (smoothedLuma < ACTIVATE_LUMA) {
                dir = 1;
                const error = TARGET_LUMA - smoothedLuma;
                const maxUp = smoothedLuma < 50 ? 0.16 : 0.09;
                rawDelta = Math.min(maxUp, Math.max(0.04, (error / TARGET_LUMA) * 0.22));
                urgent = smoothedLuma < 60;
            } else if (smoothedLuma > TRIM_LUMA) {
                dir = -1;
                rawDelta = -0.06;
                urgent = smoothedLuma >= 210;
            }
        }

        let lastDirection = prev.lastDirection;
        let pendingDirection = prev.pendingDirection;
        let pendingDirectionCount = prev.pendingDirectionCount;
        let idleTicks = prev.idleTicks || 0;
        let appliedDelta = 0;

        if (dir === 0) {
            pendingDirection = 0;
            pendingDirectionCount = 0;
            idleTicks++;
            if (prev.boost === 0 && idleTicks >= 3) {
                lastDirection = 0;
            }
        } else {
            idleTicks = 0;
            if (lastDirection !== 0 && dir !== lastDirection && !urgent) {
                if (pendingDirection === dir) {
                    pendingDirectionCount++;
                } else {
                    pendingDirection = dir;
                    pendingDirectionCount = 1;
                }
                if (pendingDirectionCount >= 2) {
                    appliedDelta = rawDelta;
                    lastDirection = dir;
                    pendingDirection = 0;
                    pendingDirectionCount = 0;
                }
            } else {
                appliedDelta = rawDelta;
                lastDirection = dir;
                pendingDirection = 0;
                pendingDirectionCount = 0;
            }
        }

        let boost = clamp(prev.boost + appliedDelta, MIN_BOOST, MAX_BOOST);
        if (prev.boost > 0 && boost > 0 && boost < 0.025 && dir === -1) {
            boost = 0;
        }
        if (prev.boost > 0 && boost < 0 && smoothedLuma < TRIM_LUMA && smoothedHighlights < HIGHLIGHT_HARD) {
            boost = 0;
        }
        if (prev.boost < 0 && boost > 0 && smoothedLuma > ACTIVATE_LUMA) {
            boost = 0;
        }
        if (prev.boost < 0 && boost < 0 && boost > -0.02 && dir === 1) {
            boost = 0;
        }
        boost = round3(boost);

        return {
            boost,
            smoothedLuma,
            smoothedHighlights,
            lastDirection,
            pendingDirection,
            pendingDirectionCount,
            idleTicks,
        };
    }

    /**
     * Stages normalized boost across exposure compensation, warm-neutral screen fill, and
     * optional native screen brightness. Camera brightness is only ever trimmed: raising it
     * adds no light, it washes the picture out and lowers a real face's liveness score.
     */
    function computeAllocation(boost, caps) {
        const hasExposure = Boolean(caps.exposureRange);
        const hasBrightness = Boolean(caps.brightnessRange);

        let exposureTarget = null;
        if (hasExposure) {
            const range = caps.exposureRange;
            const base = caps.baseExposure;
            const maxEv = Math.min(range.max, base + MAX_EXPOSURE_LIFT_EV);
            const minEv = Math.max(range.min, base - MAX_EXPOSURE_TRIM_EV);
            let raw = base;
            if (boost > 0) {
                const frac = clamp(boost / 0.75, 0, 1);
                raw = base + frac * (maxEv - base);
            } else if (boost < 0) {
                const frac = clamp(boost / Math.abs(MIN_BOOST), -1, 0);
                raw = base + frac * (base - minEv);
            }
            exposureTarget = quantize(raw, range);
        }

        let brightnessTarget = null;
        if (hasBrightness) {
            const range = caps.brightnessRange;
            const base = caps.baseBrightness;
            const headroomDown = Math.max(0, base - range.min);
            let raw = base;
            if (boost < -0.15 && headroomDown > 0) {
                const frac = clamp((Math.abs(boost) - 0.15) / (Math.abs(MIN_BOOST) - 0.15), 0, 1);
                raw = base - frac * headroomDown * 0.10;
            }
            brightnessTarget = quantize(raw, range);
        }

        let screenFill = 0;
        if (boost > 0) {
            const fillStart = hasExposure ? 0.28 : 0.10;
            if (boost > fillStart) {
                const linear = clamp((boost - fillStart) / (1 - fillStart), 0, 1);
                screenFill = round3(clamp(Math.pow(linear, 1.12) * MAX_SCREEN_FILL, 0, MAX_SCREEN_FILL));
            }
        }

        let nativeBrightness = null;
        if (caps.nativeBrightness) {
            if (screenFill >= NATIVE_FILL_ON_THRESHOLD || (caps.nativeBrightnessActive && screenFill >= NATIVE_FILL_OFF_THRESHOLD)) {
                const denom = Math.max(0.05, MAX_SCREEN_FILL - NATIVE_FILL_OFF_THRESHOLD);
                const frac = clamp((screenFill - NATIVE_FILL_OFF_THRESHOLD) / denom, 0, 1);
                const raw = NATIVE_BRIGHTNESS_MIN + frac * (NATIVE_BRIGHTNESS_MAX - NATIVE_BRIGHTNESS_MIN);
                const snapped = Math.round(raw / NATIVE_BRIGHTNESS_STEP) * NATIVE_BRIGHTNESS_STEP;
                nativeBrightness = round3(clamp(snapped, NATIVE_BRIGHTNESS_MIN, NATIVE_BRIGHTNESS_MAX));
            }
        }

        return { exposureTarget, brightnessTarget, screenFill, nativeBrightness };
    }

    function nowMs() {
        return Date.now();
    }

    function getNativeBridge() {
        const win = globalScope.window || globalScope;
        return win && win.AndroidDeviceBridge ? win.AndroidDeviceBridge : null;
    }

    function hasNativeBrightnessSupport() {
        const bridge = getNativeBridge();
        return Boolean(bridge && typeof bridge.setScreenBrightness === 'function');
    }

    function createInitialController() {
        return {
            boost: 0,
            smoothedLuma: null,
            smoothedHighlights: null,
            lastDirection: 0,
            pendingDirection: 0,
            pendingDirectionCount: 0,
            idleTicks: 0,
        };
    }

    function mount(root) {
        if (!root) return null;
        if (instances.has(root)) return instances.get(root);

        const doc = root.ownerDocument || globalScope.document;
        const win = doc?.defaultView || globalScope.window || globalScope;
        if (!doc) return null;

        root.hidden = true;
        root.setAttribute?.('aria-hidden', 'true');

        let fill = root.querySelector?.('[data-light-fill]') || null;
        function ensureFill() {
            if (!fill) {
                fill = doc.createElement('div');
                fill.className = 'camera-light-fill';
                fill.setAttribute('data-light-fill', '');
                fill.setAttribute('aria-hidden', 'true');
                fill.hidden = true;
            }
            if (doc.body && fill.parentNode !== doc.body) {
                doc.body.appendChild(fill);
            }
            return fill;
        }
        ensureFill();

        let track = null;
        let activeStream = null;
        let explicitVideo = null;
        let explicitStage = null;
        let taggedStage = null;
        let stageObserver = null;
        let geometryListenersBound = false;
        let cachedVideo = null;
        let locked = false;
        let suspended = false;
        let epoch = 0;
        let revision = 0;
        let pending = Promise.resolve();
        let originalConstraints = {};
        let sampleTimer = null;
        let fillHideTimer = null;
        let fillShowFrame = null;
        let sampleCanvas = null;
        let sampleCtx = null;

        let warmUpStartedAt = 0;
        let blankFrames = 0;
        let lastVideoTime = -1;
        let faceReading = null;
        let meteringFace = false;
        let lastHardwareApplyAt = 0;
        let lastNativeApplyAt = 0;

        let controller = createInitialController();
        let currentFill = 0;
        let surround = null;
        let roomLight = null;
        let roomLightOn = false;
        let roomLightBlocked = false;
        let roomLightStep = 0;
        let roomLightChangedAt = 0;

        let exposureRange = null;
        let supportsExposureMode = false;
        let baseExposure = 0;
        let appliedExposure = null;
        let lastRequestedExposure = null;
        let hardwareModifiedExposure = false;
        let exposureMismatchCount = 0;

        let brightnessRange = null;
        let baseBrightness = 0;
        let appliedBrightness = null;
        let lastRequestedBrightness = null;
        let hardwareModifiedBrightness = false;
        let brightnessMismatchCount = 0;

        let nativeBrightnessActive = false;
        let appliedNativeBrightness = null;

        function currentTimeMs() {
            return (win && win.Date && typeof win.Date.now === 'function') ? win.Date.now() : nowMs();
        }

        function bridge() {
            return (win && win.AndroidDeviceBridge) ? win.AndroidDeviceBridge : getNativeBridge();
        }

        function nativeBrightnessAvailable() {
            const host = bridge();
            return Boolean(host && typeof host.setScreenBrightness === 'function');
        }

        function readSettings(target) {
            try { return target?.getSettings?.() || {}; } catch (_) { return {}; }
        }

        function clearTimers() {
            if (sampleTimer !== null) {
                win.clearTimeout(sampleTimer);
                sampleTimer = null;
            }
        }

        function clearFillTimers() {
            if (fillHideTimer !== null) {
                win.clearTimeout(fillHideTimer);
                fillHideTimer = null;
            }
            if (fillShowFrame !== null && typeof win.cancelAnimationFrame === 'function') {
                win.cancelAnimationFrame(fillShowFrame);
                fillShowFrame = null;
            }
        }

        function resolveStageElement() {
            if (explicitStage && typeof explicitStage.getBoundingClientRect === 'function') {
                return explicitStage;
            }
            const video = resolveVideo();
            if (!video) return null;
            const matched = typeof video.closest === 'function'
                ? video.closest('.face-camera-stage, .bio-login-camera-box, .peer-viewport, .qr-camera-frame, .camera-viewport-card, .biometric-camera-preview')
                : null;
            const candidate = matched || video.parentElement || null;
            if (candidate && typeof candidate.getBoundingClientRect === 'function') {
                return candidate;
            }
            return null;
        }

        function syncFillGeometry() {
            const el = ensureFill();
            const stageEl = resolveStageElement();
            const rect = stageEl?.getBoundingClientRect?.();
            if (rect && Number.isFinite(rect.width) && Number.isFinite(rect.height) && rect.width > 0 && rect.height > 0) {
                el.classList?.add('is-stage-bezel');
                el.style.setProperty('--camera-fill-top', Math.round(rect.top) + 'px');
                el.style.setProperty('--camera-fill-left', Math.round(rect.left) + 'px');
                el.style.setProperty('--camera-fill-width', Math.round(rect.width) + 'px');
                el.style.setProperty('--camera-fill-height', Math.round(rect.height) + 'px');
                try {
                    const radius = win?.getComputedStyle?.(stageEl)?.borderRadius;
                    if (radius) el.style.setProperty('--camera-fill-radius', radius);
                } catch (_) {}
                return stageEl;
            }
            el.classList?.remove('is-stage-bezel');
            return null;
        }

        function onViewportGeometryChange() {
            if (currentFill > 0) syncFillGeometry();
        }

        /**
         * The thin strip around the preview gives almost no light. On a computer, everything
         * outside the scan window turns warm white instead, so the screen works as a lamp.
         */
        function placeRoomLight() {
            const rect = surround?.getBoundingClientRect?.();
            if (!roomLight || !rect || !(rect.width > 0) || !(rect.height > 0)) return false;
            roomLight.style.setProperty('--room-light-top', Math.round(rect.top) + 'px');
            roomLight.style.setProperty('--room-light-left', Math.round(rect.left) + 'px');
            roomLight.style.setProperty('--room-light-width', Math.round(rect.width) + 'px');
            roomLight.style.setProperty('--room-light-height', Math.round(rect.height) + 'px');
            return true;
        }

        function setRoomLightStep(step) {
            roomLightStep = step;
            roomLightChangedAt = currentTimeMs();
            roomLight?.style.setProperty('--room-light-level', String(ROOM_LIGHT_LEVELS[step]));
        }

        function roomLightSettling() {
            return roomLightOn && currentTimeMs() - roomLightChangedAt < ROOM_LIGHT_SETTLE_MS;
        }

        function setRoomLight(on) {
            if (on === roomLightOn) return;
            if (on) {
                if (!roomLight) {
                    roomLight = doc.createElement('div');
                    roomLight.className = 'camera-room-light';
                    roomLight.setAttribute('aria-hidden', 'true');
                }
                if (!placeRoomLight()) return;
                setRoomLightStep(roomLightStep);
                doc.body?.appendChild(roomLight);
                doc.documentElement?.setAttribute?.('data-camera-room-light', '1');
                win.addEventListener?.('resize', placeRoomLight, { passive: true });
                win.addEventListener?.('scroll', placeRoomLight, { passive: true, capture: true });
            } else {
                roomLight?.remove?.();
                doc.documentElement?.removeAttribute?.('data-camera-room-light');
                win.removeEventListener?.('resize', placeRoomLight);
                win.removeEventListener?.('scroll', placeRoomLight, true);
            }
            roomLightOn = on;
        }

        function syncRoomLight(sample) {
            if (!surround || roomLightBlocked) return;
            const { smoothedLuma, smoothedHighlights } = controller;
            // The averages lag behind the camera, so the current picture has to glare as well.
            const glares = (highlights, luma) => highlights >= HIGHLIGHT_HARD || luma > ROOM_LIGHT_OFF_LUMA;
            const glaring = glares(smoothedHighlights, smoothedLuma) && glares(sample.highlightRatio, sample.luma);
            if (roomLightOn && glaring && !roomLightSettling()) {
                // Soften it before giving up. It never gets brighter again in the same scan, so it cannot flicker.
                if (roomLightStep < ROOM_LIGHT_LEVELS.length - 1) {
                    setRoomLightStep(roomLightStep + 1);
                } else {
                    roomLightBlocked = true;
                    setRoomLight(false);
                }
            } else if (!roomLightOn && smoothedLuma < ROOM_LIGHT_ON_LUMA && smoothedHighlights < HIGHLIGHT_SOFT) {
                setRoomLight(true);
            } else if (roomLightOn) {
                placeRoomLight();
            }
        }

        function bindGeometryTracking(stageEl) {
            if (!geometryListenersBound && typeof win?.addEventListener === 'function') {
                win.addEventListener('resize', onViewportGeometryChange, { passive: true });
                win.addEventListener('scroll', onViewportGeometryChange, { passive: true, capture: true });
                geometryListenersBound = true;
            }
            if (stageEl && typeof win?.ResizeObserver === 'function' && !stageObserver) {
                try {
                    stageObserver = new win.ResizeObserver(onViewportGeometryChange);
                    stageObserver.observe(stageEl);
                } catch (_) {
                    stageObserver = null;
                }
            }
        }

        function unbindGeometryTracking() {
            if (geometryListenersBound && typeof win?.removeEventListener === 'function') {
                win.removeEventListener('resize', onViewportGeometryChange);
                win.removeEventListener('scroll', onViewportGeometryChange, true);
                geometryListenersBound = false;
            }
            if (stageObserver) {
                try { stageObserver.disconnect(); } catch (_) {}
                stageObserver = null;
            }
        }

        function setFillActiveAttributes(active, stageEl) {
            if (active) {
                doc.documentElement?.setAttribute?.('data-camera-fill-active', '1');
                if (taggedStage && taggedStage !== stageEl) {
                    taggedStage.removeAttribute?.('data-camera-fill-active');
                }
                if (stageEl) {
                    stageEl.setAttribute?.('data-camera-fill-active', '1');
                    taggedStage = stageEl;
                }
            } else {
                doc.documentElement?.removeAttribute?.('data-camera-fill-active');
                if (taggedStage) {
                    taggedStage.removeAttribute?.('data-camera-fill-active');
                    taggedStage = null;
                }
            }
        }

        function setFillOpacity(nextOpacity, immediate) {
            const el = ensureFill();
            const rounded = round3(clamp(nextOpacity, 0, MAX_SCREEN_FILL));
            if (rounded <= 0) {
                currentFill = 0;
                if (fillShowFrame !== null && typeof win.cancelAnimationFrame === 'function') {
                    win.cancelAnimationFrame(fillShowFrame);
                    fillShowFrame = null;
                }
                el.style.setProperty('--camera-fill-opacity', '0');
                setFillActiveAttributes(false, null);
                unbindGeometryTracking();
                if (immediate) {
                    if (fillHideTimer !== null) {
                        win.clearTimeout(fillHideTimer);
                        fillHideTimer = null;
                    }
                    el.classList?.remove('is-active');
                    el.classList?.remove('is-stage-bezel');
                    el.hidden = true;
                } else if (!el.hidden && fillHideTimer === null) {
                    fillHideTimer = win.setTimeout(() => {
                        fillHideTimer = null;
                        if (currentFill === 0) {
                            el.classList?.remove('is-active');
                            el.classList?.remove('is-stage-bezel');
                            el.hidden = true;
                        }
                    }, FILL_FADE_MS);
                }
                return;
            }

            if (fillHideTimer !== null) {
                win.clearTimeout(fillHideTimer);
                fillHideTimer = null;
            }
            currentFill = rounded;
            const stageEl = syncFillGeometry();
            bindGeometryTracking(stageEl);
            setFillActiveAttributes(true, stageEl);
            el.classList?.add('is-active');
            if (el.hidden) {
                el.style.setProperty('--camera-fill-opacity', '0');
                el.hidden = false;
                if (!immediate && typeof win.requestAnimationFrame === 'function') {
                    if (fillShowFrame !== null && typeof win.cancelAnimationFrame === 'function') {
                        win.cancelAnimationFrame(fillShowFrame);
                    }
                    fillShowFrame = win.requestAnimationFrame(() => {
                        fillShowFrame = null;
                        if (currentFill > 0 && !el.hidden) {
                            el.style.setProperty('--camera-fill-opacity', String(currentFill));
                        }
                    });
                } else {
                    el.style.setProperty('--camera-fill-opacity', String(currentFill));
                }
            } else {
                el.style.setProperty('--camera-fill-opacity', String(currentFill));
            }
        }

        function releaseNativeBrightness() {
            if (!nativeBrightnessActive && appliedNativeBrightness === null) return;
            nativeBrightnessActive = false;
            appliedNativeBrightness = null;
            const host = bridge();
            try {
                if (host && typeof host.clearScreenBrightness === 'function') {
                    host.clearScreenBrightness();
                }
            } catch (_) {
                // Ignore host bridge teardown errors.
            }
        }

        function syncNativeBrightness(targetLevel, force) {
            if (targetLevel === null) {
                releaseNativeBrightness();
                return;
            }
            const host = bridge();
            if (!host || typeof host.setScreenBrightness !== 'function') return;
            const ts = currentTimeMs();
            if (!force && appliedNativeBrightness !== null && Math.abs(targetLevel - appliedNativeBrightness) < NATIVE_BRIGHTNESS_STEP * 0.5) {
                return;
            }
            if (!force && nativeBrightnessActive && (ts - lastNativeApplyAt) < NATIVE_BRIGHTNESS_INTERVAL_MS) {
                return;
            }
            try {
                const accepted = host.setScreenBrightness(targetLevel);
                if (accepted !== false) {
                    nativeBrightnessActive = true;
                    appliedNativeBrightness = targetLevel;
                    lastNativeApplyAt = ts;
                }
            } catch (_) {
                // Native screen brightness is unavailable on this host.
            }
        }

        function resolveVideo() {
            if (explicitVideo && (!activeStream || !explicitVideo.srcObject || explicitVideo.srcObject === activeStream)) {
                return explicitVideo;
            }
            if (cachedVideo && activeStream && cachedVideo.srcObject === activeStream) {
                return cachedVideo;
            }
            if (!activeStream || typeof doc.querySelectorAll !== 'function') return null;
            const videos = doc.querySelectorAll('video');
            for (let i = 0; i < videos.length; i++) {
                if (videos[i] && videos[i].srcObject === activeStream) {
                    cachedVideo = videos[i];
                    return cachedVideo;
                }
            }
            return null;
        }

        // Only retain two scalar readings from a single aligned face, for one tick.
        function observeFace(luma, highlightRatio) {
            faceReading = null;
            if (!track || locked || suspended || doc.hidden || !Number.isFinite(luma) || luma < 0 || luma > 255
                || !Number.isFinite(highlightRatio) || highlightRatio < 0 || highlightRatio > 1) return;
            faceReading = { luma, highlightRatio, fromFace: true, at: currentTimeMs() };
        }

        function captureSample() {
            const video = resolveVideo();
            if (!video) return null;
            const readyState = typeof video.readyState === 'number' ? video.readyState : 0;
            const vw = typeof video.videoWidth === 'number' ? video.videoWidth : 0;
            const vh = typeof video.videoHeight === 'number' ? video.videoHeight : 0;
            if (readyState < 2 || vw <= 0 || vh <= 0 || video.ended) return null;

            const currentTime = typeof video.currentTime === 'number' ? video.currentTime : 0;
            if (currentTime > 0 && currentTime === lastVideoTime) return null;

            if (faceReading) {
                const reading = faceReading;
                faceReading = null;
                const age = currentTimeMs() - reading.at;
                if (age >= 0 && age <= FACE_READING_TTL_MS) {
                    lastVideoTime = currentTime;
                    return reading;
                }
            }

            if (!sampleCanvas) {
                sampleCanvas = doc.createElement('canvas');
                sampleCanvas.width = SAMPLE_WIDTH;
                sampleCanvas.height = SAMPLE_HEIGHT;
                sampleCtx = sampleCanvas.getContext?.('2d', { willReadFrequently: true, alpha: false }) || null;
            }
            if (!sampleCtx) return null;

            try {
                sampleCtx.drawImage(video, 0, 0, SAMPLE_WIDTH, SAMPLE_HEIGHT);
                const imageData = sampleCtx.getImageData(0, 0, SAMPLE_WIDTH, SAMPLE_HEIGHT);
                if (!imageData || !imageData.data) return null;
                const sample = meterImageData(imageData.data, imageData.width || SAMPLE_WIDTH, imageData.height || SAMPLE_HEIGHT);
                if (!sample) return null;
                lastVideoTime = currentTime;
                return sample;
            } catch (_) {
                return null;
            }
        }

        async function applyConstraintObject(target, adjustment) {
            const constraints = {
                ...originalConstraints,
                advanced: [...(originalConstraints.advanced || []), adjustment],
            };
            await target.applyConstraints(constraints);
        }

        function buildCurrentAllocation() {
            return computeAllocation(controller.boost, {
                exposureRange,
                baseExposure,
                brightnessRange,
                baseBrightness,
                nativeBrightness: nativeBrightnessAvailable(),
                nativeBrightnessActive,
            });
        }

        function syncVisuals(allocation, immediateFill) {
            if (suspended || !track) return;
            setFillOpacity(allocation.screenFill, Boolean(immediateFill));
            syncNativeBrightness(allocation.nativeBrightness, Boolean(immediateFill));
        }

        function queueHardwareUpdate(wantExposure, wantBrightness, force) {
            if (!track || (!wantExposure && !wantBrightness)) return;
            const id = ++revision;
            const session = epoch;
            const target = track;

            pending = pending.catch(() => {}).then(async () => {
                if (!target || target !== track || session !== epoch || id !== revision) return;
                const ts = currentTimeMs();
                if (!force && lastHardwareApplyAt > 0 && (ts - lastHardwareApplyAt) < MIN_HARDWARE_INTERVAL_MS) return;

                const beforeSettings = readSettings(target);
                const combined = {};
                let sendingExposure = false;
                let sendingBrightness = false;

                if (wantExposure && exposureRange) {
                    if (supportsExposureMode) combined.exposureMode = 'continuous';
                    combined.exposureCompensation = wantExposure.value;
                    sendingExposure = true;
                }
                if (wantBrightness && brightnessRange) {
                    combined.brightness = wantBrightness.value;
                    sendingBrightness = true;
                }
                if (!sendingExposure && !sendingBrightness) return;
                rememberBaseline(target);

                let exposureAppliedOk = false;
                let brightnessAppliedOk = false;
                let capabilityDropped = false;

                async function tryExposureAlone() {
                    if (!sendingExposure || !exposureRange) return;
                    if (supportsExposureMode) {
                        try {
                            await applyConstraintObject(target, {
                                exposureMode: 'continuous',
                                exposureCompensation: wantExposure.value,
                            });
                            exposureAppliedOk = true;
                            return;
                        } catch (_) {
                            supportsExposureMode = false;
                        }
                    }
                    try {
                        await applyConstraintObject(target, {
                            exposureCompensation: wantExposure.value,
                        });
                        exposureAppliedOk = true;
                    } catch (_) {
                        exposureRange = null;
                        appliedExposure = null;
                        lastRequestedExposure = null;
                        hardwareModifiedExposure = false;
                        capabilityDropped = true;
                    }
                }

                async function tryBrightnessAlone() {
                    if (!sendingBrightness || !brightnessRange) return;
                    try {
                        await applyConstraintObject(target, {
                            brightness: wantBrightness.value,
                        });
                        brightnessAppliedOk = true;
                    } catch (_) {
                        brightnessRange = null;
                        appliedBrightness = null;
                        lastRequestedBrightness = null;
                        hardwareModifiedBrightness = false;
                        capabilityDropped = true;
                    }
                }

                if (sendingExposure && sendingBrightness) {
                    try {
                        await applyConstraintObject(target, combined);
                        exposureAppliedOk = true;
                        brightnessAppliedOk = true;
                    } catch (_) {
                        if (target !== track || session !== epoch) return;
                        await tryExposureAlone();
                        if (target !== track || session !== epoch) return;
                        await tryBrightnessAlone();
                    }
                } else if (sendingExposure) {
                    await tryExposureAlone();
                } else if (sendingBrightness) {
                    await tryBrightnessAlone();
                }

                if (target !== track || session !== epoch) return;

                const afterSettings = readSettings(target);

                if (exposureAppliedOk && exposureRange) {
                    const req = wantExposure.value;
                    lastRequestedExposure = req;
                    lastHardwareApplyAt = currentTimeMs();
                    const reported = afterSettings.exposureCompensation;
                    const previousReported = beforeSettings.exposureCompensation;
                    if (Number.isFinite(reported)) {
                        appliedExposure = round3(reported);
                        const tolerance = Math.max(exposureRange.step, 0.15);
                        const moved = !Number.isFinite(previousReported) || Math.abs(reported - previousReported) > exposureRange.step * 0.4;
                        if (Math.abs(reported - req) <= tolerance || moved) {
                            exposureMismatchCount = 0;
                        } else if (Math.abs(req - reported) > exposureRange.step * 1.1) {
                            exposureMismatchCount++;
                            if (exposureMismatchCount >= MAX_HARDWARE_MISMATCHES) {
                                exposureRange = null;
                                appliedExposure = null;
                                lastRequestedExposure = null;
                                hardwareModifiedExposure = false;
                                capabilityDropped = true;
                            }
                        }
                    } else {
                        appliedExposure = null;
                    }
                    if (exposureRange) {
                        hardwareModifiedExposure = Math.abs(req - baseExposure) > exposureRange.step * 0.5;
                    }
                }

                if (brightnessAppliedOk && brightnessRange) {
                    const req = wantBrightness.value;
                    lastRequestedBrightness = req;
                    lastHardwareApplyAt = currentTimeMs();
                    const reported = afterSettings.brightness;
                    const previousReported = beforeSettings.brightness;
                    if (Number.isFinite(reported)) {
                        appliedBrightness = round3(reported);
                        const tolerance = Math.max(brightnessRange.step, brightnessRange.span * 0.04);
                        const moved = !Number.isFinite(previousReported) || Math.abs(reported - previousReported) > brightnessRange.step * 0.4;
                        if (Math.abs(reported - req) <= tolerance || moved) {
                            brightnessMismatchCount = 0;
                        } else if (Math.abs(req - reported) > tolerance) {
                            brightnessMismatchCount++;
                            if (brightnessMismatchCount >= MAX_HARDWARE_MISMATCHES) {
                                brightnessRange = null;
                                appliedBrightness = null;
                                lastRequestedBrightness = null;
                                hardwareModifiedBrightness = false;
                                capabilityDropped = true;
                            }
                        }
                    } else {
                        appliedBrightness = null;
                    }
                    if (brightnessRange) {
                        hardwareModifiedBrightness = Math.abs(req - baseBrightness) > brightnessRange.step * 0.5;
                    }
                }

                // If a hardware capability was rejected or ignored, immediately shift to remaining actuators.
                if (capabilityDropped && target === track && session === epoch && !suspended && !locked) {
                    syncVisuals(buildCurrentAllocation(), false);
                }
            });
        }

        function maybeQueueHardware(allocation) {
            if (!track) return;
            const ts = currentTimeMs();
            if (lastHardwareApplyAt > 0 && (ts - lastHardwareApplyAt) < MIN_HARDWARE_INTERVAL_MS) return;

            let wantExposure = null;
            let exposureChanged = false;
            if (exposureRange && allocation.exposureTarget !== null) {
                const ref = lastRequestedExposure !== null ? lastRequestedExposure : baseExposure;
                const minDelta = Math.max(exposureRange.step, MIN_EXPOSURE_DELTA, exposureRange.span * 0.06);
                const returningToBase = allocation.exposureTarget === baseExposure && Math.abs(ref - baseExposure) > exposureRange.step * 0.5;
                if (returningToBase || Math.abs(allocation.exposureTarget - ref) >= minDelta) {
                    wantExposure = { value: allocation.exposureTarget };
                    exposureChanged = true;
                }
            }

            let wantBrightness = null;
            let brightnessChanged = false;
            if (brightnessRange && allocation.brightnessTarget !== null) {
                const ref = lastRequestedBrightness !== null ? lastRequestedBrightness : baseBrightness;
                const minDelta = Math.max(brightnessRange.step, brightnessRange.span * 0.06);
                const returningToBase = allocation.brightnessTarget === baseBrightness && Math.abs(ref - baseBrightness) > brightnessRange.step * 0.5;
                if (returningToBase || Math.abs(allocation.brightnessTarget - ref) >= minDelta) {
                    wantBrightness = { value: allocation.brightnessTarget };
                    brightnessChanged = true;
                }
            }

            if (exposureChanged || brightnessChanged) {
                // applyConstraints replaces prior advanced constraints, so retain the other active setting.
                if (exposureChanged && !wantBrightness && brightnessRange && hardwareModifiedBrightness && lastRequestedBrightness !== null) {
                    wantBrightness = { value: lastRequestedBrightness };
                }
                if (brightnessChanged && !wantExposure && exposureRange && hardwareModifiedExposure && lastRequestedExposure !== null) {
                    wantExposure = { value: lastRequestedExposure };
                }
                queueHardwareUpdate(wantExposure, wantBrightness, false);
            }
        }

        function scheduleSample(delay) {
            clearTimers();
            if (!track || suspended || doc.hidden) return;
            const session = epoch;
            sampleTimer = win.setTimeout(() => {
                sampleTimer = null;
                if (!track || session !== epoch || suspended || doc.hidden) return;
                tick();
                // Settle a dim preview quickly, then return to the usual cadence.
                // Hardware updates retain their independent rate limit.
                const darkStart = currentTimeMs() - warmUpStartedAt < WARMUP_MS
                    && controller.boost > 0 && controller.boost < .45 && controller.smoothedLuma < ACTIVATE_LUMA;
                scheduleSample(darkStart ? DARK_START_INTERVAL_MS : SAMPLE_INTERVAL_MS);
            }, delay);
        }

        function tick() {
            if (!track || locked || suspended || doc.hidden) return;
            if (track.readyState === 'ended') {
                stop();
                return;
            }
            const sample = captureSample();
            if (!sample) return;

            if (sample.isBlank && blankFrames < MAX_WARMUP_BLANK_FRAMES && (currentTimeMs() - warmUpStartedAt) < WARMUP_MS) {
                blankFrames++;
                return;
            }
            blankFrames = 0;

            // A bright window can dominate the scene estimate. Start smoothing
            // afresh when the face is located, preserving the boost and slew limits.
            if (sample.fromFace && !meteringFace) {
                controller.smoothedLuma = null;
                controller.smoothedHighlights = null;
            }
            meteringFace = Boolean(sample.fromFace);
            controller = stepController(controller, sample);
            syncRoomLight(sample);
            const allocation = buildCurrentAllocation();
            syncVisuals(allocation, false);
            maybeQueueHardware(allocation);
        }

        function suspend() {
            faceReading = null;
            meteringFace = false;
            suspended = true;
            clearTimers();
            setRoomLight(false);
            setFillOpacity(0, true);
            releaseNativeBrightness();
        }

        function resume() {
            if (!suspended) return;
            suspended = false;
            if (!track || track.readyState === 'ended' || doc.hidden) return;
            warmUpStartedAt = currentTimeMs();
            blankFrames = 0;
            lastVideoTime = -1;
            if (controller.boost > 0) {
                syncVisuals(buildCurrentAllocation(), false);
            }
            scheduleSample(INITIAL_SAMPLE_DELAY_MS);
        }

        function turnOff() {
            faceReading = null;
            meteringFace = false;
            controller = createInitialController();
            setRoomLight(false);
            roomLightBlocked = true;
            setFillOpacity(0, true);
            releaseNativeBrightness();
            if (track && (hardwareModifiedExposure || hardwareModifiedBrightness)) {
                const wantExposure = exposureRange && hardwareModifiedExposure ? { value: baseExposure } : null;
                const wantBrightness = brightnessRange && hardwareModifiedBrightness ? { value: baseBrightness } : null;
                queueHardwareUpdate(wantExposure, wantBrightness, true);
            }
        }

        // Some webcams keep these settings after the page lets go of them. The camera's own
        // values are remembered until they are back, so a raised one is never taken as normal.
        function baselineKey(target) {
            const id = readSettings(target).deviceId;
            return id ? 'camera-light-baseline:' + id : null;
        }

        function readBaseline(target) {
            try { return JSON.parse(win.localStorage.getItem(baselineKey(target))) || {}; } catch (_) { return {}; }
        }

        function rememberBaseline(target) {
            const key = baselineKey(target);
            if (!key) return;
            const values = {};
            if (exposureRange) values.exposureCompensation = baseExposure;
            if (brightnessRange) values.brightness = baseBrightness;
            try { win.localStorage.setItem(key, JSON.stringify(values)); } catch (_) {}
        }

        function forgetBaseline(target) {
            const key = baselineKey(target);
            try { if (key) win.localStorage.removeItem(key); } catch (_) {}
        }

        function stop() {
            faceReading = null;
            meteringFace = false;
            const previous = track;
            const base = originalConstraints;
            const restore = {};
            if (hardwareModifiedExposure && exposureRange) restore.exposureCompensation = baseExposure;
            if (hardwareModifiedBrightness && brightnessRange) restore.brightness = baseBrightness;
            const shouldRestore = Boolean(previous && previous.readyState !== 'ended' && Object.keys(restore).length > 0 && typeof previous.applyConstraints === 'function');

            epoch++;
            revision++;
            clearTimers();
            clearFillTimers();
            track = null;
            activeStream = null;
            explicitVideo = null;
            explicitStage = null;
            cachedVideo = null;
            unbindGeometryTracking();
            locked = false;
            suspended = false;
            originalConstraints = {};
            sampleCanvas = null;
            sampleCtx = null;
            lastVideoTime = -1;
            blankFrames = 0;
            lastHardwareApplyAt = 0;
            lastNativeApplyAt = 0;
            controller = createInitialController();

            exposureRange = null;
            supportsExposureMode = false;
            baseExposure = 0;
            appliedExposure = null;
            lastRequestedExposure = null;
            hardwareModifiedExposure = false;
            exposureMismatchCount = 0;

            brightnessRange = null;
            baseBrightness = 0;
            appliedBrightness = null;
            lastRequestedBrightness = null;
            hardwareModifiedBrightness = false;
            brightnessMismatchCount = 0;

            setRoomLight(false);
            surround = null;
            roomLightBlocked = false;
            roomLightStep = 0;
            setFillOpacity(0, true);
            releaseNativeBrightness();
            root.hidden = true;

            if (shouldRestore) {
                // Pages stop their track right after this call, so restore through a copy
                // that stays open just long enough to finish.
                let copy = null;
                try { copy = previous.clone?.() || null; } catch (_) {}
                const target = copy || previous;
                const release = () => { try { copy?.stop?.(); } catch (_) {} };
                const timeout = win.setTimeout(release, RESTORE_TIMEOUT_MS);
                pending = pending.catch(() => {}).then(async () => {
                    try {
                        if (target.readyState === 'ended') return;
                        await target.applyConstraints({
                            ...base,
                            advanced: [...(base.advanced || []), restore],
                        });
                        const now = readSettings(target);
                        const restored = Object.keys(restore).every(name => !Number.isFinite(now[name])
                            || Math.abs(now[name] - restore[name]) < 0.01);
                        if (restored) forgetBaseline(target);
                    } catch (_) {
                        // Track may have closed while restoring; the remembered values are used next time.
                    } finally {
                        win.clearTimeout(timeout);
                        release();
                    }
                });
            }
        }

        const api = {
            start(stream, options) {
                stop();
                const found = stream?.getVideoTracks?.()[0]
                    || stream?.getTracks?.().find(item => item.kind === 'video')
                    || null;
                if (!found || found.readyState === 'ended') return;

                track = found;
                activeStream = stream;
                explicitVideo = (options && typeof options === 'object' && options.video)
                    ? options.video
                    : (options && typeof options === 'object' && 'readyState' in options ? options : null);
                explicitStage = (options && typeof options === 'object' && options.stage)
                    ? options.stage
                    : null;
                surround = options?.surround && win.matchMedia?.('(pointer: fine)')?.matches
                    && win.innerWidth >= ROOM_LIGHT_MIN_WIDTH ? options.surround : null;
                cachedVideo = null;

                let capabilities = {};
                try { capabilities = track.getCapabilities?.() || {}; } catch (_) {}
                try { originalConstraints = track.getConstraints?.() || {}; } catch (_) { originalConstraints = {}; }
                const initialSettings = readSettings(track);
                const baseline = { ...initialSettings, ...readBaseline(track) };
                const canAdjust = typeof track.applyConstraints === 'function';

                if (canAdjust) {
                    const expRange = normalizeRange(capabilities.exposureCompensation);
                    if (expRange) {
                        exposureRange = expRange;
                        supportsExposureMode = Array.isArray(capabilities.exposureMode)
                            && capabilities.exposureMode.includes('continuous');
                        const initialExp = Number.isFinite(baseline.exposureCompensation)
                            ? baseline.exposureCompensation
                            : (0 >= expRange.min && 0 <= expRange.max ? 0 : (expRange.min + expRange.max) / 2);
                        baseExposure = quantize(initialExp, expRange);
                        lastRequestedExposure = baseExposure;
                        hardwareModifiedExposure = Number.isFinite(initialSettings.exposureCompensation)
                            && Math.abs(initialSettings.exposureCompensation - baseExposure) > expRange.step * 0.5;
                        appliedExposure = Number.isFinite(initialSettings.exposureCompensation) ? round3(initialSettings.exposureCompensation) : null;
                    }

                    const briRange = normalizeRange(capabilities.brightness);
                    if (briRange) {
                        brightnessRange = briRange;
                        const initialBri = Number.isFinite(baseline.brightness)
                            ? baseline.brightness
                            : (briRange.min + briRange.max) / 2;
                        baseBrightness = quantize(initialBri, briRange);
                        // Start from the real setting, so one left changed is put back during the scan.
                        lastRequestedBrightness = Number.isFinite(initialSettings.brightness)
                            ? initialSettings.brightness : baseBrightness;
                        hardwareModifiedBrightness = Number.isFinite(initialSettings.brightness)
                            && Math.abs(initialSettings.brightness - baseBrightness) > briRange.step * 0.5;
                        appliedBrightness = Number.isFinite(initialSettings.brightness) ? round3(initialSettings.brightness) : null;
                    }
                }

                warmUpStartedAt = nowMs();
                blankFrames = 0;
                lastVideoTime = -1;
                lastHardwareApplyAt = 0;
                lastNativeApplyAt = 0;
                controller = createInitialController();
                suspended = Boolean(doc.hidden);

                const currentTrack = track;
                currentTrack.addEventListener?.('ended', () => {
                    if (track === currentTrack) stop();
                }, { once: true });

                if (!suspended) {
                    scheduleSample(INITIAL_SAMPLE_DELAY_MS);
                }
            },
            stop,
            turnOff,
            observeFace,
            lock(value) {
                locked = Boolean(value);
                if (locked) faceReading = null;
            },
            async settle() {
                let current;
                do {
                    current = pending;
                    await current.catch(() => {});
                } while (current !== pending);

                if (currentFill > 0 && !doc.hidden && typeof win.requestAnimationFrame === 'function') {
                    await new Promise(resolve => {
                        const timeout = win.setTimeout(resolve, 100);
                        win.requestAnimationFrame(() => win.requestAnimationFrame(() => {
                            win.clearTimeout(timeout);
                            resolve();
                        }));
                    });
                }
            },
            getState() {
                return {
                    active: Boolean(track),
                    locked,
                    suspended,
                    luminance: controller.smoothedLuma !== null ? round3(controller.smoothedLuma) : null,
                    highlightRatio: controller.smoothedHighlights !== null ? round3(controller.smoothedHighlights) : null,
                    boost: controller.boost,
                    screenFill: currentFill,
                    roomLight: roomLightOn,
                    roomLightLevel: roomLightOn ? ROOM_LIGHT_LEVELS[roomLightStep] : 0,
                    roomLightSettling: roomLightSettling(),
                    exposureCompensation: appliedExposure,
                    brightness: appliedBrightness,
                    nativeScreenBrightness: appliedNativeBrightness,
                    capabilities: {
                        exposureCompensation: Boolean(exposureRange),
                        brightness: Boolean(brightnessRange),
                        nativeScreenBrightness: nativeBrightnessAvailable(),
                        screenFill: true,
                    },
                };
            },
        };

        win.addEventListener?.('pagehide', stop);
        doc.addEventListener?.('visibilitychange', () => {
            if (doc.hidden) suspend();
            else resume();
        });

        stop();
        instances.set(root, api);
        return api;
    }

    const exported = {
        mount,
        _internals: {
            meterImageData,
            stepController,
            computeAllocation,
            createInitialController,
            normalizeRange,
            quantize,
            constants: {
                TARGET_LUMA,
                ACTIVATE_LUMA,
                HOLD_LOW_LUMA,
                HOLD_HIGH_LUMA,
                TRIM_LUMA,
                TRIM_RELEASE_LUMA,
                HIGHLIGHT_SOFT,
                HIGHLIGHT_HARD,
                MAX_SCREEN_FILL,
                INITIAL_SAMPLE_DELAY_MS,
                SAMPLE_INTERVAL_MS,
                MIN_HARDWARE_INTERVAL_MS,
                FILL_FADE_MS,
                WARMUP_MS,
                NATIVE_FILL_ON_THRESHOLD,
                NATIVE_FILL_OFF_THRESHOLD,
            },
        },
    };

    if (globalScope.window) {
        globalScope.window.CameraLighting = exported;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = exported;
    }
})(typeof globalThis !== 'undefined' ? globalThis : window);
