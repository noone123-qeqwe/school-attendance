import { FaceDetector, FilesetResolver } from '@mediapipe/tasks-vision';
import { canProbeGuidanceGpu, createGuidancePerformance, probeGuidanceGpu, readFaceRuntimeCapabilities } from './face-guidance-performance.js';
import { createFaceDiagnostics, createFaceVerificationDiagnostics } from './face-guidance-diagnostics.js';

let runtimePromise = null;
let detectorPromise = null;
let activeDetector = null;
let lastVideoTimestampMs = 0;
let gpuProbeRejected = false;
// Enable in a validated build after device and recognition regression testing.
const adaptiveGuidanceEnabled = import.meta.env.VITE_FACE_GUIDANCE_ADAPTIVE === 'true';
const diagnostics = createFaceDiagnostics(import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS === 'true');
const diagnosticsEnabled = import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS === 'true';
const verificationDiagnostics = createFaceVerificationDiagnostics(diagnosticsEnabled);

export function beginFaceVerificationDiagnostic(kind, startedAt) { return verificationDiagnostics.begin(kind, startedAt); }
export function getFaceVerificationDiagnostics() { return verificationDiagnostics.snapshot(); }
export function clearFaceVerificationDiagnostics() { verificationDiagnostics.clear(); }

export function getFaceGuidanceDiagnostics() { return diagnostics.snapshot(); }
export function clearFaceGuidanceDiagnostics() { diagnostics.clear(); }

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

export function acquireDetector() {
    if (!detectorPromise) {
        detectorPromise = createDetector().then(instance => {
            activeDetector = instance;
            return instance;
        }).catch(error => {
            detectorPromise = null;
            activeDetector = null;
            throw error;
        });
    }
    return detectorPromise;
}

export function warmupDetector() {
    acquireDetector().catch(() => {});
}

export function disposeDetector() {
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

function poseFromEyes(keypoints, width, height) {
    if (keypoints.length < 4) return null;
    const [first, second, nose, mouth] = keypoints;
    const [left, right] = first.x < second.x ? [first, second] : [second, first];
    const dx = (right.x - left.x) * width;
    const dy = (right.y - left.y) * height;
    const distance = Math.hypot(dx, dy);
    const eyeX = (left.x + right.x) / 2;
    const eyeY = (left.y + right.y) / 2;
    const perpendicular = point => ((point.y - eyeY) * height * dx - (point.x - eyeX) * width * dy) / distance;
    const mouthHeight = perpendicular(mouth);
    if (distance < 16 || Math.abs(dy / distance) > 0.29 || mouthHeight < 12) return null;
    return {
        yaw: ((nose.x - eyeX) * width * dx + (nose.y - eyeY) * height * dy) / distance ** 2,
        pitch: perpendicular(nose) / mouthHeight,
    };
}

export function inspectFace(canvas, ctx, detection) {
    const box = detection.boundingBox;
    if (!box) return { message: 'Center your face in the oval.' };
    const { width, height } = canvas;
    const { originX: x, originY: y, width: w, height: h } = box;
    if (w < Math.max(72, width * 0.25) || h < Math.max(72, height * 0.29)) {
        return { message: 'Move a little closer.' };
    }
    if (x < 0 || y < 0 || x + w > width || y + h > height || w > width * 0.84 || h > height * 0.89) {
        return { message: 'Move back slightly so your full face stays in view.' };
    }
    const cx = (x + w / 2) / width;
    const cy = (y + h / 2) / height;
    if (Math.abs(cx - 0.5) > 0.17 || Math.abs(cy - 0.5) > 0.20) {
        return { message: 'Center your face in the oval.' };
    }

    const { data } = ctx.getImageData(Math.floor(x), Math.floor(y), Math.floor(w), Math.floor(h));
    const stride = Math.floor(w) * 4;
    const luminance = index => data[index] * 0.299 + data[index + 1] * 0.587 + data[index + 2] * 0.114;
    let count = 0, sum = 0, squared = 0, detail = 0;
    for (let row = 1; row < Math.floor(h) - 1; row += 4) {
        for (let col = 1; col < Math.floor(w) - 1; col += 4) {
            const index = row * stride + col * 4;
            const level = luminance(index);
            const edge = 4 * level - luminance(index - 4) - luminance(index + 4)
                - luminance(index - stride) - luminance(index + stride);
            count++;
            sum += level;
            squared += level * level;
            detail += edge * edge;
        }
    }
    const brightness = sum / count;
    if (brightness < 49) return { message: 'Add light in front of your face.' };
    if (brightness > 219) return { message: 'Reduce the light on your face.' };
    if (squared / count - brightness ** 2 < 196) return { message: 'Use even light from the front.' };
    if (detail / count < 24) return { message: 'Hold still and let the camera focus.' };
    const keypoints = detection.keypoints || [];
    if (keypoints.length < 4) {
        return { message: 'Keep both eyes and the center of your face unobstructed.' };
    }
    const pose = poseFromEyes(keypoints, width, height);
    if (!pose || !Number.isFinite(pose.yaw) || !Number.isFinite(pose.pitch)) {
        return { message: 'Keep both eyes visible and face straight ahead.' };
    }
    if (Math.abs(pose.yaw) > 0.18 || pose.pitch < 0.32 || pose.pitch > 0.76) {
        return { message: 'Look straight at the camera.' };
    }
    const quality = Math.log1p(detail / count) - Math.abs(brightness - 130) / 100
        - Math.hypot(cx - 0.5, cy - 0.5) - Math.abs(pose.yaw);
    return { ...pose, cx, cy, quality };
}

export function drawPreview(video, canvas, ctx) {
    const viewportAspect = video.clientWidth / video.clientHeight || 1;
    const width = Math.min(video.videoWidth, video.videoHeight * viewportAspect);
    const height = Math.min(video.videoHeight, video.videoWidth / viewportAspect);
    const scale = Math.min(1, 640 / Math.max(width, height));
    const targetWidth = Math.round(width * scale);
    const targetHeight = Math.round(height * scale);
    if (Math.min(targetWidth, targetHeight) < 100) throw new Error('The camera resolution is too low. Use another verification method.');
    if (canvas.width !== targetWidth || canvas.height !== targetHeight) {
        canvas.width = targetWidth;
        canvas.height = targetHeight;
    }
    ctx.drawImage(video, (video.videoWidth - width) / 2, (video.videoHeight - height) / 2,
        width, height, 0, 0, targetWidth, targetHeight);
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
    let disabled = !url || typeof fetch !== 'function';
    let queue = Promise.resolve();
    let activeAbort = null;

    const enqueue = (startIndex, chunkFrames) => {
        if (disabled || !Array.isArray(chunkFrames) || chunkFrames.length === 0 || signal?.aborted) return;
        const framesByIndex = {};
        for (let i = 0; i < chunkFrames.length; i++) {
            framesByIndex[String(startIndex + i)] = chunkFrames[i];
        }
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
        if (activeAbort) {
            try { activeAbort.abort(); } catch (_) {}
            activeAbort = null;
        }
    };

    return { enqueue, buildFinalPayload, abort, getStoredCount: () => storedIndices.size };
}

async function encodeFrame(canvas, asBlobs) {
    const jpeg = quality => new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
    let blob = await jpeg(0.86);
    if (blob && blob.size > 179970) blob = await jpeg(0.74);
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

// Compare two clear candidates per time window. Encode only the winner, from
// the exact pixels inspected. The server independently checks every sample.
export async function captureSequence({
    video, canvas, detector, poses, signal, expiresIn, startedAt = performance.now(), cameraInitMs,
    count = 5, asBlobs = false, onGuide, onProgress, onChunk, onReset,
}) {
    if (![3, 5].includes(count) || (poses && (poses.length !== count || poses.some(p => p !== 'front')))) {
        throw new Error('This camera check has changed. Refresh the page and retry.');
    }
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    const candidate = document.createElement('canvas');
    const copy = candidate.getContext('2d');
    if (!ctx || !copy) throw new Error('Camera capture is unavailable. Use another verification method.');
    const start = performance.now();
    const timing = diagnosticsEnabled ? { cameraMs: cameraInitMs, analysisMs: [], encodeMs: [], completed: false } : null;
    const deadline = Math.min(start + 40000, startedAt + (Number(expiresIn) * 1000) - 1500);
    if (!Number.isFinite(deadline)) throw new Error('Invalid scan. Start a new camera check.');
    // Spread samples over the ticket minimum. A slow camera startup already
    // counts toward it, but still allow enough time to observe natural motion.
    const gap = Math.max(400, (startedAt + 3600 - start) / (count - 1));
    const frames = [];
    const performanceProfile = adaptiveGuidanceEnabled ? createGuidancePerformance(navigator, () =>
        readFaceRuntimeCapabilities(video.srcObject?.getVideoTracks?.()?.[0])) : null;
    let guidanceDetector = detector;
    let gpuProbeAttempted = false;
    let previousTime = -1;
    let lastVideoAt = start;
    let lastGood = null;
    let best = null;
    let nextSample = start;
    let lastGuide = '';
    let streamed = false;
    const guide = (message, state = 'searching') => {
        if (lastGuide !== message) onGuide(message, state, 'Look straight at the camera.');
        lastGuide = message;
    };
    const reset = () => {
        best = lastGood = null;
        nextSample = performance.now();
        if (frames.length) {
            frames.length = 0;
            onProgress(0);
            if (streamed) onReset?.();
        }
    };
    guide('Position your face inside the oval.');
    try {
        while (frames.length < count) {
            signal.throwIfAborted();
            const now = performance.now();
            if (document.hidden || now - lastVideoAt > 4000) throw new Error('Camera paused. Start a new scan.');
            if (now >= deadline) throw new Error('Camera check timed out. Try again in even light.');
            const videoTime = video.currentTime;
            if (video.readyState < 2 || videoTime === previousTime) {
                await waitWithSignal(75, signal);
                continue;
            }
            previousTime = videoTime;
            lastVideoAt = now;
            const analysisStart = performance.now();
            drawPreview(video, canvas, ctx);
            let detectionResult;
            try {
                detectionResult = guidanceDetector.detectForVideo(canvas, nextVideoTimestamp(now));
                if (guidanceDetector !== detector && !detectionResult.detections?.length) {
                    try { guidanceDetector.close(); } catch (_) {}
                    guidanceDetector = detector;
                    detectionResult = detector.detectForVideo(canvas, nextVideoTimestamp());
                    gpuProbeRejected = true;
                }
            } catch (error) {
                if (guidanceDetector === detector) throw error;
                try { guidanceDetector.close(); } catch (_) {}
                guidanceDetector = detector;
                gpuProbeRejected = true;
                detectionResult = detector.detectForVideo(canvas, nextVideoTimestamp());
            }
            const { detections } = detectionResult;
            const sample = detections.length === 1 ? inspectFace(canvas, ctx, detections[0]) : {
                message: detections.length ? 'Only one person should be visible.' : 'Center your full face in the oval and clear the camera view.',
            };
            performanceProfile?.observe(performance.now() - analysisStart, performance.now());
            if (timing && timing.analysisMs.length < 256) timing.analysisMs.push(performance.now() - analysisStart);
            if (guidanceDetector !== detector && performanceProfile?.profile !== 'high') {
                try { guidanceDetector.close(); } catch (_) {}
                guidanceDetector = detector;
                gpuProbeRejected = true;
            }
            // Probe only between captured samples, with a clear frame and enough
            // time left. No images or measurements leave the device.
            if (!gpuProbeAttempted && !gpuProbeRejected && frames.length && !best && !sample.message &&
                nextSample - now >= 550 && deadline - now >= 6000 &&
                performanceProfile?.profile === 'high' && canProbeGuidanceGpu()) {
                gpuProbeAttempted = true;
                const gpu = await probeGuidanceGpu({
                    cpu: detector, createGpu: () => createDetector('GPU'), canvas,
                    timestamp: () => nextVideoTimestamp(), signal,
                });
                if (gpu) guidanceDetector = gpu;
                else gpuProbeRejected = true;
            }
            if (detections.length > 1 || (lastGood && (now - lastGood.at > 1700 ||
                (!sample.message && Math.hypot(sample.cx - lastGood.cx, sample.cy - lastGood.cy) > 0.17)))) {
                reset();
            }
            if (sample.message) {
                best = null;
                guide(sample.message);
            } else {
                lastGood = { ...sample, at: now };
                guide('Face detected. Keep looking at the camera.', 'detected');
                if (now >= nextSample) {
                    const ready = best !== null;
                    if (!best || sample.quality > best.quality) {
                        if (candidate.width !== canvas.width || candidate.height !== canvas.height) {
                            candidate.width = canvas.width;
                            candidate.height = canvas.height;
                        }
                        copy.drawImage(canvas, 0, 0);
                        best = sample;
                    }
                    if (ready) {
                        const encodeStart = timing ? performance.now() : 0;
                        let frame;
                        try { frame = await encodeFrame(candidate, asBlobs); }
                        finally { if (timing) timing.encodeMs.push(performance.now() - encodeStart); }
                        signal.throwIfAborted();
                        if (document.hidden) throw new Error('Camera paused. Start a new scan.');
                        frames.push(frame);
                        onProgress(frames.length);
                        if (frames.length === 2 && !streamed && onChunk) {
                            streamed = true;
                            onChunk(frames.slice());
                        }
                        if (frames.length === count) break;
                        nextSample = Math.max(nextSample + gap, now + 300);
                        best = null;
                    }
                }
            }
            // Only reduce work in the gap after a usable sample. Reacquisition,
            // quality failures and candidate selection retain their existing cadence.
            const idleInterval = !sample.message && frames.length && performanceProfile
                ? performanceProfile.idleInterval() : 280;
            const interval = !best && nextSample > now ? Math.min(idleInterval, nextSample - now) : (performanceProfile?.interval(!!best) ?? 125);
            await waitWithSignal(Math.max(40, interval - (performance.now() - now)), signal);
        }
        if (performance.now() >= deadline) throw new Error('The camera check expired. Try again.');
        if (timing) timing.completed = true;
        return frames;
    } finally {
        if (timing) diagnostics.record({ ...timing, captureMs: performance.now() - start });
        if (guidanceDetector !== detector) {
            try { guidanceDetector.close(); } catch (_) {}
        }
        candidate.width = 0;
        canvas.width = 0;
    }
}
