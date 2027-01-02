import { FaceDetector, FaceLandmarker, FilesetResolver } from '@mediapipe/tasks-vision';
import {
    buildAdaptiveCaption, captureMessages, captureQuality, createDetectionView, createBestPictureHold, createQualityHysteresis, createStabilityWindow,
    createGuideTracker, describeLighting, detectCameraQualityProfile, drawPreview, easeMovement, fullFaceBox, getOvalBounds, inspectFace, inspectLandmarks,
    isLightIssue, measureSurroundings, resolveCaptureLimits, retryDetectionClean, retryLandmarksClean,
} from './face-capture-quality.js';
import { createCaptureControls } from './face-capture-controls.js';
import { canShowOutline, createFaceOutline, createOutlineSampler, measureOutline, placeOutline, traceOutline } from './face-outline.js';
import { canUseLandmarkWorker, createLandmarkClient } from './face-landmark-client.js';
import { createFarFaceFinder, createFrameStack } from './face-frame-stack.js';
import { createTurnArrow, createNoteHolder, createTurnTracker, endTurns, isMirroredPreview, turnPoints } from './face-head-turn.js';
export {
    buildAdaptiveCaption, captureMessages, captureQuality, createQualityHysteresis,
    detectCameraQualityProfile, drawPreview, getOvalBounds, inspectFace, inspectLandmarks, resolveCaptureLimits,
};
import { canProbeGuidanceGpu, createGuidancePerformance, probeGuidanceGpu, readFaceRuntimeCapabilities } from './face-guidance-performance.js';
import { createFaceDiagnostics, createFaceVerificationDiagnostics } from './face-guidance-diagnostics.js';

let runtimePromise = null;
let detectorPromise = null;
let landmarkPromise = null;
let edgePromise = null, edgeModel = null;
let activeDetector = null;
let lastVideoTimestampMs = 0;
let gpuProbeRejected = false;
// Adaptive camera-quality and device-speed profiling is enabled by default unless explicitly opted out.
const adaptiveGuidanceEnabled = import.meta.env.VITE_FACE_GUIDANCE_ADAPTIVE !== 'false';
const diagnostics = createFaceDiagnostics(import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS === 'true');
const diagnosticsEnabled = import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS === 'true';
const verificationDiagnostics = createFaceVerificationDiagnostics(diagnosticsEnabled);

export function beginFaceVerificationDiagnostic(kind, startedAt) { return verificationDiagnostics.begin(kind, startedAt); }
export function getFaceVerificationDiagnostics() { return verificationDiagnostics.snapshot(); }
export function clearFaceVerificationDiagnostics() { verificationDiagnostics.clear(); }

export function getFaceGuidanceDiagnostics() { return diagnostics.snapshot(); }
// Why the server refused the last scan on this page. The next one then waits for a better picture.
let lastRefusal = '';
export function noteScanResult(code) { lastRefusal = typeof code === 'string' ? code : ''; }
let lastQuality = null;
export function getFaceCaptureDiagnostics() { return lastQuality && { ...lastQuality }; }
export function clearFaceGuidanceDiagnostics() { diagnostics.clear(); lastQuality = null; }

function recordQuality(video, sample, stability, counts, angles = {}) {
    if (!diagnosticsEnabled) return;
    lastQuality = {
        width: video.videoWidth, height: video.videoHeight, goodFrames: stability.good, steadyMs: Math.round(stability.span),
        analyzed: counts.analyzed, singleFace: counts.singleFace, selected: counts.selected,
        status: angles.code || sample.code || (stability.ready ? 'READY' : 'FACE_NOT_STABLE'),
        landmarks: angles.code ? 'failed' : Number.isFinite(angles.yawDeg) ? 'checked' : 'pending',
    };
    for (const key of ['cx', 'cy', 'width', 'height', 'confidence', 'brightness', 'focus', 'contrast', 'dark', 'bright', 'roll',
        'yawDeg', 'pitchDeg', 'rollDeg']) {
        const value = angles[key] ?? sample[key];
        if (Number.isFinite(value)) lastQuality['face_' + key] = Number(value.toFixed(3));
    }
}

function getVisionRuntime() {
    if (!runtimePromise) {
        runtimePromise = FilesetResolver.forVisionTasks('/face-guidance/v1').catch(error => {
            runtimePromise = null;
            throw error;
        });
    }
    return runtimePromise;
}

export async function createDetector(delegate = 'CPU') {
    const runtime = await getVisionRuntime();
    return FaceDetector.createFromOptions(runtime, {
        baseOptions: { modelAssetPath: '/face-guidance/v1/blaze-face-short-range.tflite', delegate },
        runningMode: 'VIDEO',
        minDetectionConfidence: 0.70,
    });
}

function blankPicture() {
    const blank = document.createElement('canvas');
    blank.width = 320;
    blank.height = 240;
    blank.getContext('2d').fillRect(0, 0, 320, 240);
    return blank;
}

export function acquireDetector() {
    if (!detectorPromise) {
        detectorPromise = createDetector().then(instance => {
            // The first look takes a slow phone up to a second. Do it now instead of when the scan starts.
            try { instance.detectForVideo(blankPicture(), nextVideoTimestamp()); } catch (_) {}
            activeDetector = instance;
            return instance;
        }).catch(error => {
            detectorPromise = null;
            activeDetector = null;
            throw error;
        });
    }
    // Load in parallel with camera startup. Reuse both graphs on retakes.
    return Promise.all([detectorPromise, acquireLandmarker()]).then(([detector, landmarker]) => {
        // The worker also finds the edge of the face, without holding up the page.
        if (canShowOutline() && !landmarker.remote) loadEdgeModel();
        return detector;
    });
}

function acquireLandmarker() {
    if (!landmarkPromise) {
        const options = {
            baseOptions: { modelAssetPath: '/face-guidance/v1/face-landmarker.task', delegate: 'CPU' },
            runningMode: 'IMAGE', numFaces: 2, outputFacialTransformationMatrixes: true,
        };
        const inPage = () => getVisionRuntime().then(runtime => FaceLandmarker.createFromOptions(runtime, options));
        // The worker has a time limit to start. Download its files first, so a slow connection does not use it up,
        // and transfer the model buffer zero-copy so the worker never re-fetches or copies the 3.8 MB task bundle.
        const downloaded = () => getVisionRuntime().then(runtime => Promise.all(
            [runtime.wasmLoaderPath, runtime.wasmBinaryPath, options.baseOptions.modelAssetPath]
                .map(url => fetch(url).then(file => file.ok ? file.arrayBuffer() : null)),
        )).catch(() => null);
        const loading = canUseLandmarkWorker() ? downloaded().then(buffers => {
            const modelBuffer = Array.isArray(buffers) && buffers[2] instanceof ArrayBuffer && buffers[2].byteLength > 0
                ? buffers[2]
                : null;
            const workerOptions = modelBuffer
                ? {
                    ...options,
                    baseOptions: { delegate: options.baseOptions.delegate, modelAssetBuffer: new Uint8Array(modelBuffer) },
                }
                : options;
            return createLandmarkClient({
                runtime: '/face-guidance/v1',
                options: workerOptions,
                transfer: modelBuffer ? [modelBuffer] : [],
                fallback: inPage,
            });
        }) : inPage();
        landmarkPromise = loading.catch(() => {
            landmarkPromise = null;
            throw new Error('Face guidance could not load. Check your connection and retry.');
        });
    }
    return landmarkPromise;
}

// A second copy of the landmark model, for the outline only. Following one face through a video is
// about twice as fast as the separate pictures the checks need. Everything works without it.
function loadEdgeModel() {
    if (edgePromise || navigator.hardwareConcurrency <= 2 || navigator.deviceMemory <= 2) return;
    const loading = edgePromise = getVisionRuntime().then(runtime => FaceLandmarker.createFromOptions(runtime, {
        baseOptions: { modelAssetPath: '/face-guidance/v1/face-landmarker.task', delegate: 'CPU' },
        runningMode: 'VIDEO', numFaces: 1,
    })).then(model => {
        if (edgePromise !== loading) return model.close();
        // The first use includes slow setup. Do it now instead of during a scan.
        model.detectForVideo(blankPicture(), nextVideoTimestamp());
        edgeModel = model;
    }).catch(() => {});
}

export function warmupDetector() {
    acquireDetector().catch(() => {});
}

export function disposeDetector() {
    landmarkPromise?.then(model => model.close()).catch(() => {});
    landmarkPromise = null;
    try { edgeModel?.close(); } catch (_) {}
    edgePromise = edgeModel = null;
    const pending = detectorPromise;
    detectorPromise = null;
    if (activeDetector) {
        try { activeDetector.close(); } catch (_) {}
        activeDetector = null;
        return;
    }
    if (pending) {
        pending.then(instance => {
            try { instance?.close?.(); } catch (_) {}
        }).catch(() => {});
    }
}

export function nextVideoTimestamp(now = performance.now()) {
    lastVideoTimestampMs = Math.max(now, lastVideoTimestampMs + 1);
    return lastVideoTimestampMs;
}

// Request continuous autofocus only when the browser advertises support. Keep
// camera startup responsive on devices whose focus control is slow or absent.
export async function requestContinuousAutofocus(track, timeoutMs = 350) {
    if (!track || typeof track.applyConstraints !== 'function') return false;
    let focusModes;
    try { focusModes = track.getCapabilities?.().focusMode; } catch (_) { return false; }
    if (!Array.isArray(focusModes) || !focusModes.includes('continuous')) return false;

    let timeout;
    try {
        return await Promise.race([
            track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).then(() => true),
            new Promise(resolve => { timeout = setTimeout(() => resolve(false), timeoutMs); }),
        ]);
    } catch (_) {
        return false;
    } finally {
        clearTimeout(timeout);
    }
}

function waitWithSignal(ms, signal) {
    if (ms <= 0) return Promise.resolve();
    if (signal?.aborted) return Promise.reject(signal.reason || new DOMException('Aborted', 'AbortError'));
    return new Promise((resolve, reject) => {
        const onAbort = () => {
            clearTimeout(timer);
            reject(signal.reason || new DOMException('Aborted', 'AbortError'));
        };
        const timer = setTimeout(() => {
            signal?.removeEventListener('abort', onAbort);
            resolve();
        }, ms);
        signal?.addEventListener('abort', onAbort, { once: true });
    });
}

export function createChunkStreamer({ url, headers = {}, buildBody, signal, graceMs = 1500 } = {}) {
    const storedIndices = new Set();
    const enqueuedIndices = new Set();
    let disabled = !url || typeof fetch !== 'function';
    let queue = Promise.resolve();
    let activeAbort = null;

    const enqueue = (startIndex, chunkFrames) => {
        if (disabled || !Array.isArray(chunkFrames) || chunkFrames.length === 0 || signal?.aborted) return;
        const framesByIndex = {};
        let added = 0;
        for (let i = 0; i < chunkFrames.length; i++) {
            const idx = startIndex + i;
            if (enqueuedIndices.has(idx) || storedIndices.has(idx)) continue;
            enqueuedIndices.add(idx);
            framesByIndex[String(idx)] = chunkFrames[i];
            added++;
        }
        if (!added) return;
        queue = queue.then(async () => {
            if (disabled || signal?.aborted) return;
            const ctrl = new AbortController();
            activeAbort = ctrl;
            const onOuterAbort = () => ctrl.abort();
            signal?.addEventListener('abort', onOuterAbort, { once: true });
            try {
                const body = typeof buildBody === 'function' ? buildBody(framesByIndex) : { frames_by_index: framesByIndex };
                const res = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    signal: ctrl.signal,
                    headers: Object.assign({ 'Accept': 'application/json', 'Content-Type': 'application/json' }, headers),
                    body: JSON.stringify(body),
                });
                if (!res.ok) {
                    if (res.status === 404 || res.status === 405 || res.status === 403 || res.status === 429) {
                        disabled = true;
                    }
                    return;
                }
                const data = await res.json().catch(() => null);
                if (!disabled && data && data.ok === true && Array.isArray(data.stored)) {
                    for (const idx of data.stored) {
                        if (Number.isInteger(idx) && Object.hasOwn(framesByIndex, idx)) storedIndices.add(idx);
                    }
                }
            } catch (_) {
                // Network hiccup or abort: remaining frames fall back cleanly to final POST.
            } finally {
                signal?.removeEventListener('abort', onOuterAbort);
                if (activeAbort === ctrl) activeAbort = null;
            }
        });
    };

    const buildFinalPayload = async (allFrames) => {
        if (!disabled) {
            await Promise.race([
                queue,
                new Promise(resolve => setTimeout(resolve, Math.max(0, graceMs))),
            ]);
        }
        if (activeAbort) {
            try { activeAbort.abort(); } catch (_) {}
            activeAbort = null;
        }
        disabled = true;
        if (storedIndices.size === 0) {
            return { live_frames: allFrames };
        }
        const remaining = {};
        for (let i = 0; i < allFrames.length; i++) {
            if (!storedIndices.has(i)) {
                remaining[String(i)] = allFrames[i];
            }
        }
        if (Object.keys(remaining).length === 0 && allFrames.length > 0) {
            const lastIdx = allFrames.length - 1;
            remaining[String(lastIdx)] = allFrames[lastIdx];
        }
        return { frames_by_index: remaining };
    };

    const abort = () => {
        disabled = true;
        storedIndices.clear();
        enqueuedIndices.clear();
        if (activeAbort) {
            try { activeAbort.abort(); } catch (_) {}
            activeAbort = null;
        }
    };

    return { enqueue, buildFinalPayload, abort, getStoredCount: () => storedIndices.size };
}

// Capture ends as soon as the camera has enough good frames. The challenge
// clock starts at the options response and still gates the final login POST.
export async function buildFaceLoginPayload({ frames, streamer, startedAt, minElapsedMs, signal }) {
    signal.throwIfAborted();
    const minimum = Number.isFinite(minElapsedMs) ? Math.max(3500, minElapsedMs) : 3500;
    const remaining = Math.ceil(startedAt + minimum + 50 - performance.now());
    // Preprocess frames 2..3 if not already streamed at sample 4 during capture.
    // Keep the last frame for the final request and resend any frames the server didn't acknowledge.
    if (streamer && Array.isArray(frames) && frames.length >= 4 && (remaining >= 500 || typeof streamer.getStoredCount === 'function')) {
        streamer.enqueue(2, frames.slice(2, 4));
    }
    const [payload] = await Promise.all([
        streamer ? streamer.buildFinalPayload(frames) : { live_frames: frames },
        waitWithSignal(remaining, signal),
    ]);
    signal.throwIfAborted();
    return payload;
}

async function encodeFrame(canvas, asBlobs, { cameraProfile = null, lastEncodeMs = 0, encodeState = null } = {}) {
    const jpeg = quality => new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
    const longest = Math.max(Number(canvas.width) || 0, Number(canvas.height) || 0);
    const baseQualities = longest > 0 && longest <= 720
        ? [.94, .88, .82, .75]
        : (cameraProfile?.speedTier === 'slow' || lastEncodeMs > 45)
            ? [.86, .80, .74]
            : [.90, .84, .78, .72];
    const preferred = encodeState?.preferredQuality;
    const qualities = Number.isFinite(preferred)
        ? [preferred, ...baseQualities.filter(q => q < preferred)]
        : baseQualities;
    let blob;
    for (const quality of qualities) {
        blob = await jpeg(quality);
        // Lower quality at most halves the size. Skip attempts that cannot fit.
        if (blob && (blob.size <= 179970 || blob.size > 360000)) {
            if (encodeState && blob.size <= 179970) encodeState.preferredQuality = quality;
            break;
        }
    }
    if (blob?.size > 179970) {
        // Sensor grain compresses poorly. Average some of it away at a smaller size
        // before giving up detail to stronger JPEG compression.
        const original = canvas;
        canvas = document.createElement('canvas');
        try {
            for (const [scale, quality] of [[.75, .80], [.625, .74], [.5, .74]]) {
                canvas.width = Math.round(original.width * scale);
                canvas.height = Math.round(original.height * scale);
                const ctx = canvas.getContext('2d');
                ctx.imageSmoothingQuality = 'high';
                ctx.drawImage(original, 0, 0, canvas.width, canvas.height);
                blob = await jpeg(quality);
                if (blob && blob.size <= 179970) break;
            }
        } finally {
            canvas.width = canvas.height = 0;
        }
    }
    if (!blob || blob.type !== 'image/jpeg' || blob.size > 179970) {
        throw new Error('The camera sample could not be saved. Try again in even light.');
    }
    if (asBlobs) return blob;
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = () => reject(new Error('Could not read the camera sample.'));
        reader.readAsDataURL(blob);
    });
}

async function repeatedFrame(frame, frames) {
    for (const previous of frames) {
        if (typeof frame === 'string') {
            if (previous === frame) return true;
        } else if (frame.size === previous.size) {
            const bytes = new Uint8Array(await frame.arrayBuffer());
            const earlier = new Uint8Array(await previous.arrayBuffer());
            if (bytes.every((byte, i) => byte === earlier[i])) return true;
        }
    }
    return false;
}

// Strict capture gate: continuously analyze frames, verify full-face oval containment,
// quality, pose, visibility and consecutive-frame stability before counting any sample.
export async function captureSequence({
    video, canvas, detector, poses, signal, expiresIn, startedAt = performance.now(), cameraInitMs,
    count = 5, asBlobs = false, onGuide, onProgress, onChunk, onReset, streamer = null, controlsAfter, lighting,
    livenessMode = false, allowManual = !livenessMode, confirmReview = true, countdownMs = captureQuality.countdownMs,
    quickCapture = false,
    minElapsedMs = 3600,
    getReadyMs = 0,
}) {
    if (![3, 5].includes(count) || (poses && (poses.length !== count || poses.some(p => p !== 'front')))) {
        throw new Error('This camera check has changed. Refresh the page and retry.');
    }
    signal.throwIfAborted();
    const landmarker = await acquireLandmarker();
    signal.throwIfAborted();
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    const candidate = document.createElement('canvas');
    const copy = candidate.getContext('2d', { willReadFrequently: true });
    if (!ctx || !copy) throw new Error('Camera capture is unavailable. Use another verification method.');
    const baseLimits = resolveCaptureLimits(captureQuality, { livenessMode });
    // Only the hands-free local enrollment and login flows opt in. Use
    // the existing stability window as the preparation time for these scans.
    const quick = quickCapture && livenessMode && !allowManual && (count === 3 || !confirmReview);
    const configuredCountdown = Number.isFinite(countdownMs) && countdownMs > 0 ? countdownMs : baseLimits.countdownMs;
    const effectiveCountdownMs = quick ? 0 : configuredCountdown;
    const start = performance.now();
    const timing = diagnosticsEnabled ? { cameraMs: cameraInitMs, analysisMs: [], encodeMs: [], completed: false,
        execution: { profiles: {}, gpu: {} } } : null;
    const ticketEnd = startedAt + (Number(expiresIn) * 1000) - 1500;
    let deadline = Math.min(start + 40000, ticketEnd);
    if (!Number.isFinite(deadline)) throw new Error('Invalid scan. Start a new camera check.');
    const controls = createCaptureControls(controlsAfter, video, { allowManual });
    const review = Boolean(confirmReview) && count === 5 && !!controls;
    const counts = diagnosticsEnabled ? { analyzed: 0, singleFace: 0, selected: 0 } : null;
    const stability = createStabilityWindow(baseLimits);
    const hysteresis = createQualityHysteresis({ graceMs: 420, livenessMode });
    // Phones have cleaner cameras and passed in dimmer light, so only computers wait for a better picture.
    // Phones only get the "move back" and backlight parts: their cameras cope with a far or dim face.
    // After a refusal over the person or the light, phones ask for more room and light as well.
    const careful = /^LIVENESS_|LIGHTING|IMAGE_QUALITY/.test(lastRefusal);
    const pictureHold = livenessMode
        ? createBestPictureHold({ careful, closeOnly: !globalThis.matchMedia?.('(pointer: fine)')?.matches }) : null;
    // Taking a sample waits for more camera frames. Keep the outline on the face meanwhile.
    const stack = createFrameStack({ video, wait: (ms, signal) => { sampler.glance(); return waitWithSignal(ms, signal); } });
    const farFaces = createFarFaceFinder();
    let countdownEnd = 0;
    let poseCheckedAt = -Infinity;
    let gap = 0;
    const frames = [];
    const performanceProfile = adaptiveGuidanceEnabled ? createGuidancePerformance(navigator, () =>
        readFaceRuntimeCapabilities(video.srcObject?.getVideoTracks?.()?.[0])) : null;
    let guidanceDetector = detector;
    let gpuProbeAttempted = false;
    let previousTime = -1;
    let lastVideoAt = start;
    let lastGood = null;
    const candidateLeadMs = quick ? 90 : 125;
    let best = null;
    let nextSample = start;
    let lastGuideKey = '';
    let lastHint = { message: '', state: '', at: -Infinity };
    let streamed = false, streamReset = false, secondStreamed = false;
    let avgAnalysisMs = 0;
    let lastNoiseRatio = 1;
    let lastEncodeMs = 0;
    const encodeState = { preferredQuality: null };
    let cameraProfile = null;
    const guideTracker = controls?.outline ? createGuideTracker() : null;
    const landmarkInputView = createDetectionView(640);
    const sampler = createOutlineSampler({
        video, outline: controls?.outline, wait: waitWithSignal,
        detect: image => detector.detectForVideo(image, nextVideoTimestamp()).detections,
        measure: outlineFrom,
        trace: (image, width, height) => landmarker.remote
            ? landmarker.detect(landmarkInputView.render(image)).then(points => traceOutline(points, width, height))
            : edgeModel && traceOutline(edgeModel.detectForVideo(image, nextVideoTimestamp()), width, height),
    });
    const surroundView = document.createElement('canvas');
    let surroundings = null, surroundingsAt = -Infinity, lightIssueAt = null;
    let struggleSince = null;
    // Time to settle in. The countdown starts once the face is in place, and shaking does not stop it.
    let settled = !(getReadyMs > 0), settledAt = null, placedAt = -Infinity;
    let deliveredFps = null, framesAtStart = null;
    // The advertised rate is only a promise. Dim rooms and busy USB ports often deliver less.
    const measureDelivery = now => {
        const total = video.getVideoPlaybackQuality?.().totalVideoFrames;
        if (!Number.isFinite(total)) return;
        if (!framesAtStart) framesAtStart = { total, at: now };
        else if (now - framesAtStart.at >= 800 && !frames.length && total > framesAtStart.total) {
            deliveredFps = (total - framesAtStart.total) * 1000 / (now - framesAtStart.at);
            framesAtStart = { total, at: now };
        }
    };
    const readSurroundings = (sample, now) => {
        if (now - surroundingsAt < 400 || !sample.bounds) return surroundings;
        surroundView.width = 32; surroundView.height = 24;
        const view = surroundView.getContext('2d', { willReadFrequently: true });
        view.drawImage(canvas, 0, 0, 32, 24);
        surroundingsAt = now;
        surroundings = measureSurroundings(view.getImageData(0, 0, 32, 24).data, 32, 24, sample.bounds);
        return surroundings;
    };
    const detectionView = createDetectionView();
    const landmarkView = createDetectionView(320);
    const findLandmarks = image => {
        const retry = found => retryLandmarksClean(found, view => landmarker.detect(view), image, landmarkView);
        const found = landmarker.detect(landmarkInputView.render(image));
        // The line keeps following the face while the worker looks.
        return typeof found?.then === 'function' ? sampler.during(found.then(retry), signal) : retry(found);
    };
    const readTrackMetadata = () => {
        const track = video.srcObject?.getVideoTracks?.()?.[0] || null;
        const inspector = typeof globalThis !== 'undefined' ? globalThis.FaceCameraCapture?.inspectCameraTrack : null;
        if (typeof inspector === 'function') {
            return inspector(track, video);
        }
        let settings = {}, capabilities = {};
        try { settings = track?.getSettings?.() || {}; } catch (_) {}
        try { capabilities = track?.getCapabilities?.() || {}; } catch (_) {}
        const focusModes = Array.isArray(capabilities.focusMode) ? capabilities.focusMode : [];
        return {
            width: Number(video.videoWidth || settings.width || 0),
            height: Number(video.videoHeight || settings.height || 0),
            frameRate: Number.isFinite(settings.frameRate) && settings.frameRate > 0 ? Number(settings.frameRate) : null,
            fixedFocus: focusModes.length > 0 && !focusModes.includes('continuous') && !focusModes.includes('auto'),
        };
    };
    const guide = (message, state = 'invalid', seconds = 0, details = null, customDirection = null) => {
        const ringStep = details && Number.isFinite(details.countdownProgress)
            ? Math.round(details.countdownProgress * 20)
            : '';
        const direction = state === 'review'
            ? 'Review your sample before sending.'
            : (customDirection || message);
        const key = `${state}|${seconds}|${ringStep}|${message}|${direction}`;
        const at = performance.now();
        // Let the user finish reading a hint before replacing it with another of the same kind.
        const flicker = state !== 'valid' && details?.code !== 'MULTIPLE_FACES' && state === lastHint.state && message !== lastHint.message && at - lastHint.at < 600;
        if (flicker) return;
        controls?.outline?.show(state, frames.length / count);
        if (message !== lastHint.message || state !== lastHint.state) lastHint = { message, state, at };
        if (lastGuideKey !== key) {
            const enrichedDetails = (details && cameraProfile)
                ? {
                    ...details,
                    cameraTier: cameraProfile.resolutionTier,
                    opticsTier: cameraProfile.opticsTier,
                    speedTier: cameraProfile.speedTier,
                }
                : details;
            onGuide(message, state, direction, seconds, enrichedDetails);
        }
        lastGuideKey = key;
    };
    const clearGate = () => {
        stability.clear();
        hysteresis.clear();
        countdownEnd = 0;
        poseCheckedAt = -Infinity;
        best = null;
    };
    const reset = () => {
        clearGate();
        lastGood = null;
        nextSample = performance.now();
        if (frames.length) {
            frames.length = 0;
            onProgress(0);
            controls?.taken(0, count);
            if (streamed && !streamReset) {
                streamReset = true;
                if (onReset) onReset();
                else streamer?.abort?.();
            }
        }
    };
    try {
        guide(captureMessages.showFace, 'invalid');
        while (frames.length < count) {
            signal.throwIfAborted();
            const now = performance.now();
            if (document.hidden || now - lastVideoAt > 4000) throw new Error('Camera paused. Start a new scan.');
            if (now >= deadline) throw new Error('Camera check timed out. Try again in even light.');
            const videoTime = video.currentTime;
            if (video.readyState < 2 || videoTime === previousTime) {
                await waitWithSignal(quick ? 24 : 75, signal);
                continue;
            }
            previousTime = videoTime;
            lastVideoAt = now;
            const analysisStart = performance.now();
            if (lastGood && (lastGood.sourceWidth !== video.videoWidth || lastGood.sourceHeight !== video.videoHeight)) reset();
            const trackMeta = readTrackMetadata();
            measureDelivery(now);
            if (deliveredFps) trackMeta.frameRate = Math.min(trackMeta.frameRate || Infinity, deliveredFps);
            // Budget webcams often top out at 640 × 360. Accept them in every flow,
            // but keep full-size review samples for cameras that can provide them.
            const compact = livenessMode || Math.min(video.videoWidth, video.videoHeight) < captureQuality.minShortSide;
            cameraProfile = adaptiveGuidanceEnabled
                ? detectCameraQualityProfile({
                    width: video.videoWidth,
                    height: video.videoHeight,
                    frameRate: trackMeta.frameRate,
                    fixedFocus: trackMeta.fixedFocus,
                    noiseRatio: lastNoiseRatio,
                    analysisMs: avgAnalysisMs,
                    performanceProfile: performanceProfile?.profile ?? null,
                    allowCompactResolution: compact,
                })
                : (compact || trackMeta.fixedFocus
                    ? detectCameraQualityProfile({
                        width: video.videoWidth,
                        height: video.videoHeight,
                        fixedFocus: trackMeta.fixedFocus,
                        noiseRatio: lastNoiseRatio,
                        allowCompactResolution: compact,
                    })
                    : null);
            const lightState = lighting?.getState?.();
            const lightBoost = Number(lightState?.boost || 0);
            const frameLimits = (lightBoost >= 0.15 || cameraProfile)
                ? resolveCaptureLimits(captureQuality, { livenessMode, lowLightBoost: lightBoost, cameraProfile })
                : baseLimits;
            drawPreview(video, canvas, ctx, frameLimits);
            let detectionResult;
            try {
                detectionResult = guidanceDetector.detectForVideo(canvas, nextVideoTimestamp(now));
                if (guidanceDetector !== detector && !detectionResult.detections?.length) {
                    if (timing) timing.execution.gpu.fallbackNoDetection = 1;
                    try { guidanceDetector.close(); } catch (_) {}
                    guidanceDetector = detector;
                    detectionResult = detector.detectForVideo(canvas, nextVideoTimestamp());
                    gpuProbeRejected = true;
                }
                if (guidanceDetector === detector) {
                    detectionResult = retryDetectionClean(detectionResult,
                        image => detector.detectForVideo(image, nextVideoTimestamp()), canvas, detectionView);
                }
            } catch (error) {
                if (guidanceDetector === detector) throw error;
                if (timing) timing.execution.gpu.fallbackError = 1;
                try { guidanceDetector.close(); } catch (_) {}
                guidanceDetector = detector;
                gpuProbeRejected = true;
                detectionResult = detector.detectForVideo(canvas, nextVideoTimestamp());
            }
            const { detections } = detectionResult;
            if (counts) {
                counts.analyzed++;
                if (detections.length === 1) counts.singleFace++;
            }
            const zone = guideTracker?.observe(detections.length === 1 ? detections[0].boundingBox : null,
                canvas.width, canvas.height, frameLimits, now) || null;
            // The outline shows the detection itself, not the smoothed area used by the checks.
            sampler.checked(detections, canvas, videoTime * 1000);
            const sample = detections.length === 1
                ? inspectFace(canvas, ctx, detections[0], frameLimits, hysteresis.holdState, zone)
                : {
                    code: detections.length ? 'MULTIPLE_FACES' : 'FACE_NOT_DETECTED',
                    state: 'invalid',
                    message: detections.length ? captureMessages.multipleFaces : captureMessages.showFace,
                };
            if (detections.length) farFaces.clear();
            else if (farFaces.isFar(canvas, image => detector.detectForVideo(image, nextVideoTimestamp()), now)) {
                Object.assign(sample, { code: 'FACE_TOO_SMALL', state: 'adjust', message: captureMessages.moveCloser });
            }
            if (sample.positioned) lighting?.observeFace?.(sample.faceLuma, sample.bright);
            else lighting?.observeFace?.();
            sample.zone = zone;
            const advised = !frames.length && Boolean(pictureHold?.apply(sample, now, Boolean(lightState?.roomLightSettling),
                sample.positioned ? readSurroundings(sample, now) : null));
            if (!isLightIssue(sample.code)) lightIssueAt = null;
            else lightIssueAt ??= now;
            const correctingLight = lightIssueAt !== null && now - lightIssueAt < 1500
                && Boolean(lightState?.active) && lightBoost < .95;

            if (now - start >= 650) {
                if (sample.code === 'FACE_NOT_DETECTED' && Number.isFinite(lightState?.luminance) && lightState.luminance < 50) {
                    sample.message = 'Face a light and show your face to the camera.';
                } else if (sample.code === 'FACE_OBSTRUCTED' || sample.code === 'LANDMARK_DETECTION_FAILED') {
                    sample.message = 'Brush hair away from your eyes. Keep your nose and mouth visible.';
                } else if (isLightIssue(sample.code) && !advised) {
                    sample.message = describeLighting(sample, readSurroundings(sample, now)).message;
                }
            }
            if (Number.isFinite(sample.noiseRatio)) {
                lastNoiseRatio = lastNoiseRatio * 0.65 + sample.noiseRatio * 0.35;
            }
            const frameAnalysisMs = performance.now() - analysisStart;
            avgAnalysisMs = avgAnalysisMs > 0 ? avgAnalysisMs * 0.7 + frameAnalysisMs * 0.3 : frameAnalysisMs;
            performanceProfile?.observe(frameAnalysisMs, performance.now());
            if (timing) {
                const profile = performanceProfile?.profile || 'baseline';
                timing.execution.profiles[profile] = (timing.execution.profiles[profile] || 0) + 1;
            }
            if (timing && timing.analysisMs.length < 256) timing.analysisMs.push(performance.now() - analysisStart);
            if (guidanceDetector !== detector && performanceProfile?.profile !== 'high') {
                if (timing) timing.execution.gpu.fallbackPressure = 1;
                try { guidanceDetector.close(); } catch (_) {}
                guidanceDetector = detector;
                gpuProbeRejected = true;
            }
            if (detections.length > 1 || (lastGood && (now - lastGood.at > 1400 ||
                (!sample.message && Math.hypot(sample.cx - lastGood.cx, sample.cy - lastGood.cy) > (livenessMode ? 0.18 : 0.14))))) {
                reset();
            }
            if (!settled) {
                // Finding the right position takes as long as it takes, up to the time of the whole check.
                deadline = Math.min(now + 40000, ticketEnd);
                if (sample.positioned) {
                    placedAt = now;
                    settledAt ??= now + getReadyMs;
                } else if (now - placedAt > 1000) settledAt = null;
                settled = Boolean(sample.positioned) && now >= settledAt;
                if (!settled) {
                    const left = settledAt === null ? 0 : Math.max(1, Math.ceil((settledAt - now) / 1000));
                    controls?.update(sample, false, false);
                    guide(sample.message || 'Get ready · ' + left + '…', sample.message ? sample.state || 'adjust' : 'valid', left, {
                        code: sample.code || 'FACE_NOT_STABLE', stability: 0,
                        countdownProgress: left ? 1 - (settledAt - now) / getReadyMs : 0,
                    });
                    lastVideoAt = performance.now();
                    await sampler.rest(80, signal);
                    continue;
                }
            }
            // Count only time with a good picture in which the person could not hold still.
            if (sample.message) struggleSince = null;
            else struggleSince ??= now;
            const stable = stability.observe(sample, now,
                livenessMode && struggleSince !== null ? easeMovement(frameLimits, now - struggleSince) : frameLimits);
            const rawGateReady = frames.length ? stable.sampleReady : stable.ready;
            let initialPose;
            if (rawGateReady && !frames.length && !countdownEnd && now - poseCheckedAt >= 450) {
                const points = await findLandmarks(canvas);
                sampler.learn(traceOutline(points, canvas.width, canvas.height), detections[0], videoTime * 1000);
                initialPose = inspectLandmarks(points, canvas.width, canvas.height, frameLimits, zone);
                poseCheckedAt = now;
                if (initialPose.message) {
                    Object.assign(sample, initialPose, { positioned: false, sharp: false });
                    clearGate();
                    stable.ready = false;
                    stable.sampleReady = false;
                }
            }
            recordQuality(video, sample, stable, counts, initialPose);
            const rawGateSatisfied = frames.length ? stable.sampleReady : stable.ready;
            const stabilized = hysteresis.observe(sample, rawGateSatisfied, now);
            const effectiveSample = stabilized.sample;
            const isGateSatisfied = stabilized.gateSatisfied;
            controls?.update(effectiveSample, isGateSatisfied, frames.length > 0);
            if (!sample.message) lastGood = { ...sample, at: now, sourceWidth: video.videoWidth, sourceHeight: video.videoHeight };
            if (!isGateSatisfied) {
                countdownEnd = 0;
                poseCheckedAt = -Infinity;
                best = null;
                const caption = buildAdaptiveCaption(sample, {
                    livenessMode,
                    lowLightBoost: lightBoost,
                    cameraProfile,
                    elapsedMs: now - start,
                    allowWarmup: adaptiveGuidanceEnabled && !frames.length,
                    correctingLight,
                });
                const statusCode = sample.code || (stable.moving ? 'FACE_MOVING' : 'FACE_NOT_STABLE');
                guide(caption.message, caption.state, 0, {
                    code: statusCode,
                    stability: stable.progress,
                    countdownProgress: 0,
                }, caption.direction);
                if (initialPose?.message) await waitWithSignal(450, signal);
            } else if (!frames.length && controls?.manual && !controls.requested) {
                best = null;
                countdownEnd = 0;
                guide('Ready. Tap Capture and hold still.', 'valid', 0, {
                    code: 'READY', stability: 1, countdownProgress: 1,
                });
            } else {
                if (!countdownEnd) {
                    // The user has already held still through the full stability check.
                    // Overlap only the short live prompt, preserving the three-step timer.
                    const overlap = livenessMode && effectiveCountdownMs === 1000 ? Math.min(500, stable.span) : 0;
                    countdownEnd = now + (frames.length || controls?.manual ? 0 : effectiveCountdownMs - overlap);
                }
                const remaining = Math.max(0, countdownEnd - now);
                const stepMs = effectiveCountdownMs >= 1800 ? effectiveCountdownMs / 3 : 1000;
                const seconds = remaining > 0
                    ? (effectiveCountdownMs >= 1800
                        ? Math.min(3, Math.max(1, Math.ceil(remaining / stepMs)))
                        : Math.ceil(remaining / 1000))
                    : 0;
                const countdownProgress = quick ? frames.length / count
                    : remaining > 0 ? Math.max(0, 1 - remaining / effectiveCountdownMs) : 1;
                const readyMsg = livenessMode
                    ? (seconds ? 'Blink naturally or nod slightly · ' + seconds + '…' : 'Blink naturally or nod slightly…')
                    : (seconds ? 'Hold still. Capturing in ' + seconds + '…' : 'Hold still.');
                guide(readyMsg, 'valid', seconds, {
                    code: 'READY', stability: 1, countdownProgress,
                });
                const target = Math.max(nextSample, countdownEnd);
                if (now >= target - candidateLeadMs) {
                    const usable = !stabilized.isGraceHold && !sample.message && (!quick || rawGateSatisfied);
                    if (quick && !usable) best = null;
                    // The first fully stable frame just passed the landmark check.
                    // Reuse that result only for this exact image. Later samples
                    // still compare candidates and validate the winning frame.
                    const firstApproved = quick && usable && !best && initialPose && !initialPose.message;
                    const ready = (firstApproved || best !== null) && now >= target;
                    if (usable && (!best || sample.quality > best.quality)) {
                        if (candidate.width !== canvas.width || candidate.height !== canvas.height) {
                            candidate.width = canvas.width;
                            candidate.height = canvas.height;
                        }
                        copy.drawImage(canvas, 0, 0);
                        best = sample;
                    }
                    if (ready) {
                        const stackBox = {
                            x: (best.cx - best.width / 2) * candidate.width,
                            y: (best.cy - best.height / 2) * candidate.height,
                            width: best.width * candidate.width,
                            height: best.height * candidate.height,
                        };
                        const stackHints = {
                            noiseRatio: best.noiseRatio,
                            faceLuma: best.faceLuma,
                            speedTier: cameraProfile?.speedTier || 'baseline',
                        };
                        let angles;
                        if (firstApproved) {
                            angles = initialPose;
                            await stack.improve(candidate, stackBox, signal, stackHints);
                        } else if (landmarker.remote) {
                            // Snapshot the un-stacked 640px landmark view before stack.improve draws onto candidate,
                            // so the worker computes 3D landmarks concurrently while the main thread stacks frames.
                            const landmarkJob = findLandmarks(candidate).then(points =>
                                inspectLandmarks(points, candidate.width, candidate.height, frameLimits, best.zone));
                            [angles] = await Promise.all([
                                landmarkJob,
                                stack.improve(candidate, stackBox, signal, stackHints),
                            ]);
                        } else {
                            angles = inspectLandmarks(await findLandmarks(candidate), candidate.width, candidate.height, frameLimits, best.zone);
                        }
                        if (angles.message) {
                            recordQuality(video, best, stable, counts, angles);
                            if (angles.code === 'MULTIPLE_FACES') reset();
                            else clearGate();
                            controls?.update({ ...best, ...angles, positioned: false }, false, frames.length > 0);
                            guide(angles.message, angles.state || 'invalid', 0, { code: angles.code, stability: 0 });
                            await waitWithSignal(450, signal);
                            // The check itself can take over a second on a slow phone. The face and the camera were there.
                            lastVideoAt = performance.now();
                            if (lastGood) lastGood.at = lastVideoAt;
                            continue;
                        }
                        if (!firstApproved && !landmarker.remote) {
                            await stack.improve(candidate, stackBox, signal, stackHints);
                        }
                        const encodeStart = performance.now();
                        let frame;
                        try { frame = await encodeFrame(candidate, asBlobs, { cameraProfile, lastEncodeMs, encodeState }); }
                        finally {
                            lastEncodeMs = performance.now() - encodeStart;
                            if (timing) timing.encodeMs.push(lastEncodeMs);
                        }
                        if (await repeatedFrame(frame, frames)) {
                            clearGate();
                            guide('The camera image repeated. Blink naturally and look straight ahead.', 'adjust', 0, { code: 'REPEATED_FRAME' });
                            await waitWithSignal(350, signal);
                            continue;
                        }
                        signal.throwIfAborted();
                        if (document.hidden) throw new Error('Camera paused. Start a new scan.');
                        frames.push(frame);
                        // Saving a picture can take a slow phone over a second. That is not a face that went away.
                        if (lastGood) lastGood.at = performance.now();
                        if (counts) counts.selected++;
                        recordQuality(video, best, stable, counts, angles);
                        onProgress(frames.length);
                        controls?.taken(frames.length, count);
                        if (!review && frames.length === 2 && !streamed && (onChunk || streamer)) {
                            streamed = true;
                            if (onChunk) onChunk(frames.slice());
                            else streamer?.enqueue?.(0, frames.slice(0, 2));
                        } else if (!review && count === 5 && frames.length === 4 && streamer && !streamReset && !secondStreamed) {
                            streamed = true;
                            secondStreamed = true;
                            streamer.enqueue(2, frames.slice(2, 4));
                        }
                        if (frames.length === count) {
                            if (!review) break;
                            guide('Review your sample. Confirm to verify or retake.', 'review');
                            const confirmed = await controls.review(video, frames[0], signal, ticketEnd - performance.now(), lighting);
                            if (performance.now() >= ticketEnd) throw new Error('Review expired. Start a new scan.');
                            deadline = ticketEnd;
                            if (confirmed) {
                                onChunk?.(frames.slice(0, 2));
                                break;
                            }
                            reset();
                            lastVideoAt = performance.now();
                            deadline = Math.min(lastVideoAt + 40000, ticketEnd);
                            continue;
                        }
                        if (quick) {
                            // Leave time for the steady window and final JPEG within
                            // the 1.5 s target. Never compress gaps to catch up after a stall.
                            nextSample = now + (count === 5 ? 200 : 430);
                        } else {
                            const speedTier = cameraProfile?.speedTier || 'baseline';
                            if (frames.length === 1) {
                                const minGap = livenessMode
                                    ? (speedTier === 'fast' ? 320 : speedTier === 'slow' ? 420 : 480)
                                    : (speedTier === 'fast' ? 280 : 400);
                                const requiredElapsed = Number.isFinite(minElapsedMs) && minElapsedMs > 0 ? minElapsedMs : 3600;
                                gap = Math.max(minGap, (startedAt + requiredElapsed - now) / (count - 1));
                                nextSample = now;
                            }
                            const minStepFloor = livenessMode
                                ? (speedTier === 'fast' ? 280 : 380)
                                : 300;
                            nextSample = Math.max(nextSample + gap, now + minStepFloor);
                        }
                        best = null;
                    }
                }
            }
            // Probe immediately after a capture, while the current frame is clear
            // and there is time before the next sample. Keep the CPU on failure.
            const probeNow = performance.now();
            if (!quick && !gpuProbeAttempted && !gpuProbeRejected && frames.length && !best && !sample.message
                && nextSample - probeNow >= 400 && deadline - probeNow >= 6000
                && performanceProfile?.profile === 'high') {
                gpuProbeAttempted = true;
                if (!canProbeGuidanceGpu()) {
                    if (timing) timing.execution.gpu.unavailable = 1;
                } else {
                    const gpu = await probeGuidanceGpu({
                        cpu: detector, createGpu: () => createDetector('GPU'), canvas,
                        timestamp: () => nextVideoTimestamp(), signal,
                    });
                    if (gpu) {
                        guidanceDetector = gpu;
                        if (timing) timing.execution.gpu.selected = 1;
                    } else {
                        gpuProbeRejected = true;
                        if (timing) timing.execution.gpu.rejected = 1;
                    }
                }
            }
            // Wake early enough before each sample target to verify consecutive clean frames.
            const idleInterval = !sample.message && frames.length && performanceProfile
                ? performanceProfile.idleInterval() : 280;
            const selecting = !!best || (!sample.message && !isGateSatisfied);
            const baseCadence = performanceProfile?.interval(selecting) ?? 125;
            const cadence = (adaptiveGuidanceEnabled && cameraProfile?.speedTier === 'fast' && selecting)
                ? 90
                : baseCadence;
            const streakLeadMs = Math.max(
                220,
                (frameLimits.sampleStreak - 1) * Math.max(cadence, Math.round(avgAnalysisMs || 0))
            );
            const untilCandidate = Math.max(nextSample, countdownEnd) - streakLeadMs - now;
            let interval = isGateSatisfied && !best && untilCandidate > 0
                ? Math.min(frames.length ? idleInterval : cadence, untilCandidate) : cadence;
            // An idle poll can otherwise miss the entire two-frame selection window.
            // Wake for the first candidate, then for the target. Never sample early.
            if (isGateSatisfied) {
                const untilSelection = Math.max(nextSample, countdownEnd) - now - (best ? 0 : candidateLeadMs);
                if (untilSelection > 0) interval = Math.min(interval, Math.ceil(untilSelection));
            }
            if (quick && !sample.message) {
                if (!isGateSatisfied && !frames.length) {
                    // Space consecutive observations over the full steady window.
                    const needed = Math.max(1, frameLimits.required - stable.good);
                    interval = Math.max(60, Math.ceil((frameLimits.steadyMs - stable.span) / needed));
                } else if (best) {
                    interval = Math.min(interval, candidateLeadMs);
                }
            }
            // Slow analysis on a busy device is not a stalled camera. Time only the wait for new frames.
            lastVideoAt = performance.now();
            const delay = interval - (lastVideoAt - now);
            await sampler.rest(quick ? Math.max(16, Math.ceil(delay)) : Math.max(40, delay), signal);
        }
        if (performance.now() >= deadline) throw new Error('The camera check expired. Try again.');
        if (timing) timing.completed = true;
        return frames;
    } finally {
        lighting?.observeFace?.();
        sampler.dispose();
        controls?.dispose();
        if (timing) diagnostics.record({ ...timing, captureMs: performance.now() - start });
        if (guidanceDetector !== detector) {
            try { guidanceDetector.close(); } catch (_) {}
        }
        detectionView.dispose();
        landmarkView.dispose();
        landmarkInputView.dispose();
        stack.dispose();
        farFaces.dispose();
        candidate.width = surroundView.width = 0;
        canvas.width = 0;
    }
}

function outlineFrom({ boundingBox, keypoints }, width, height) {
    return measureOutline(fullFaceBox(boundingBox, width, height, captureQuality), keypoints, width, height);
}

// Extra step on an unrecognized device, after the five frontal samples and before the camera closes.
// Returns one frontal picture and up to three of each requested turn. The server checks them again.
export async function captureHeadTurns({ video, canvas, turns, signal, expiresIn, startedAt, onGuide, onProgress }) {
    signal.throwIfAborted();
    const landmarker = await acquireLandmarker();
    signal.throwIfAborted();
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (!ctx) throw new Error('Camera capture is unavailable. Use another verification method.');
    const limits = resolveCaptureLimits(captureQuality, { livenessMode: true });
    const tracker = createTurnTracker(turns);
    const readable = createNoteHolder();
    const mirrored = isMirroredPreview(video);
    const arrow = createTurnArrow(video, mirrored);
    // Backup for the outline: the plain detector keeps hold of a face through much wider turns.
    const detector = await acquireDetector();
    signal.throwIfAborted();
    const outline = canShowOutline() ? createFaceOutline(video, mirrored) : null;
    const sampler = createOutlineSampler({
        video, outline, wait: waitWithSignal,
        detect: image => detector.detectForVideo(image, nextVideoTimestamp()).detections,
        measure: outlineFrom,
    });
    let turned = 0, checkMs = 0;
    const ticketEnd = startedAt + Number(expiresIn) * 1000 - 6000;
    const copies = [];
    const turnInputView = createDetectionView(640);
    let front = null, previousTime = -1, step = null, facePlace = null;
    // Copying is fast. Compressing is slow, so it waits until the turns are over.
    const copy = longest => {
        const image = document.createElement('canvas');
        const scale = Math.min(1, longest / Math.max(canvas.width, canvas.height));
        image.width = Math.round(canvas.width * scale);
        image.height = Math.round(canvas.height * scale);
        image.getContext('2d').drawImage(canvas, 0, 0, image.width, image.height);
        copies.push(image);
        return image;
    };
    const pictures = turns.map(() => []);
    try {
        onProgress?.(0, turns.length);
        while (!tracker.done()) {
            signal.throwIfAborted();
            const now = performance.now();
            if (document.hidden) throw new Error('Camera paused. Start a new scan.');
            // Getting ready may take a while, so only the time of the whole check counts.
            if (!(now < ticketEnd)) {
                throw new Error('Time is up. Try again: look straight at the camera, then turn your head when the arrow appears.');
            }
            if (video.readyState < 2 || video.currentTime === previousTime) {
                await waitWithSignal(8, signal);
                continue;
            }
            previousTime = video.currentTime;
            drawPreview(video, canvas, ctx, limits);
            // The same picture seen by the quick detector lets later looks carry a slow edge along.
            const seen = outline && landmarker.remote && checkMs > 100 ? detector.detectForVideo(canvas, nextVideoTimestamp()).detections : null;
            const asked = performance.now();
            const found = landmarker.detect(turnInputView.render(canvas));
            // A quick answer moves the line itself. Only a slow one needs looks in between.
            const points = typeof found?.then === 'function' ? await sampler.during(found, signal, 120) : found;
            checkMs = performance.now() - asked;
            if (points?.faceLandmarks?.length > 1) {
                // Not a hidden face in a fast turn. The server would refuse these pictures.
                onGuide?.('Only one person can be in the picture.', 'invalid', false, step?.side ?? null);
                outline?.show('invalid', turned);
                tracker.skip(now);
                await waitWithSignal(Math.max(8, 40 - (performance.now() - now)), signal);
                continue;
            }
            const edge = outline && traceOutline(points, canvas.width, canvas.height);
            if (edge && seen?.length === 1) sampler.learn(edge, seen[0], previousTime * 1000);
            if (edge && !step?.side) facePlace = placeOutline(edge, video, mirrored);
            if (edge) outline.track(edge, previousTime * 1000);
            else sampler.look();
            step = tracker.observe(turnPoints(points, canvas.width, canvas.height), now);
            if (step.failed) throw new Error('The turns did not follow the arrows. Try again: look straight, wait for each arrow, then turn.');
            if (step.failed === false) {
                // A late turn or a forgiven mistake starts this turn over, with new pictures.
                pictures[step.turn] = [];
            }
            if (step.keep && step.turn < 0) {
                front = copy(Infinity);
            } else if (step.keep) pictures[step.turn].push(copy(640));
            if (step.finished) {
                onProgress?.(step.turn + 1, turns.length);
                // The screen is hard to see with a turned head, so the phone also tells by feel.
                try { globalThis.navigator?.vibrate?.(60); } catch (_) {}
            }
            // The arms grow with the turn itself and meet when every turn is done.
            if (step.turn >= 0) {
                const reached = step.finished ? 1 : step.keep ? .95 : step.amount;
                if (reached !== null) turned = Math.max(step.turn / turns.length, (step.turn + reached) / turns.length);
            }
            outline?.show(step.state === 'invalid' ? 'invalid' : 'valid', turned);
            // Only once the random wait is over, so the next side is never shown early.
            arrow.point(step.side, facePlace);
            onGuide?.(readable(step, now), step.state, false, step.side);
            // Leave the page time to draw, but do not miss a fast turn.
            await waitWithSignal(Math.max(8, 40 - (performance.now() - now)), signal);
        }
        await endTurns({ arrow, sampler, outline, onGuide, paint: () => waitWithSignal(50, signal) });
        const turnEncodeState = { preferredQuality: null };
        const [encodedFront, ...encodedGroups] = await Promise.all([
            encodeFrame(front, false, { encodeState: turnEncodeState }),
            ...pictures.map(group => Promise.all(group.map(image => encodeFrame(image, false, { encodeState: turnEncodeState })))),
        ]);
        signal.throwIfAborted();
        const encoded = { front: encodedFront, turns: [] };
        const sent = new Set([encoded.front]);
        for (const groupPictures of encodedGroups) {
            const list = [];
            for (const picture of groupPictures) {
                // Some cameras repeat a picture in low light, and the server refuses repeats.
                if (!sent.has(picture)) list.push(picture);
                sent.add(picture);
            }
            encoded.turns.push(list);
        }
        return encoded;
    } finally {
        arrow.dispose();
        sampler.dispose();
        outline?.dispose();
        turnInputView.dispose();
        copies.forEach(image => { image.width = 0; });
        canvas.width = 0;
    }
}
