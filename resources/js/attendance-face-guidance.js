import { FaceDetector, FilesetResolver } from '@mediapipe/tasks-vision';

export const directions = {
    front: 'Look straight at the camera.',
    left: 'Slowly turn toward your left shoulder.',
    right: 'Slowly turn toward your right shoulder.',
    up: 'Tilt your chin slightly up.',
    down: 'Tilt your chin slightly down.',
};

let runtimePromise = null;
let detectorPromise = null;
let activeDetector = null;
let lastVideoTimestampMs = 0;

function getVisionRuntime() {
    if (!runtimePromise) {
        runtimePromise = FilesetResolver.forVisionTasks('/face-guidance/v1').catch(error => {
            runtimePromise = null;
            throw error;
        });
    }
    return runtimePromise;
}

export async function createDetector() {
    const runtime = await getVisionRuntime();
    return FaceDetector.createFromOptions(runtime, {
        baseOptions: { modelAssetPath: '/face-guidance/v1/blaze-face-short-range.tflite' },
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
        return { message: 'Move back so your whole face is visible.' };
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
    if (detail / count < 24) return { message: 'Hold still so the camera can focus.' };
    const pose = poseFromEyes(detection.keypoints || [], width, height);
    return pose ? { ...pose, cx, cy } : { message: 'Keep your head level and both eyes visible.' };
}

export function matchesPose(sample, pose, front) {
    if (!front) return Math.abs(sample.yaw) <= 0.12 && sample.pitch >= 0.35 && sample.pitch <= 0.73;
    const yaw = sample.yaw - front.yaw;
    const pitch = sample.pitch - front.pitch;
    switch (pose) {
        case 'front': return Math.abs(yaw) <= 0.075 && Math.abs(pitch) <= 0.06;
        case 'left': return yaw >= 0.17 && yaw <= 0.59 && Math.abs(pitch) <= 0.12;
        case 'right': return yaw <= -0.17 && yaw >= -0.59 && Math.abs(pitch) <= 0.12;
        case 'up': return pitch <= -0.12 && pitch >= -0.31 && Math.abs(yaw) <= 0.15;
        case 'down': return pitch >= 0.12 && pitch <= 0.31 && Math.abs(yaw) <= 0.15;
        default: return false;
    }
}

export function captureSteps(poses) {
    return poses.flatMap((pose, index) => index ? [{ pose: 'front', count: 1, transition: true }, { pose, count: 2 }] : [{ pose, count: 2 }]);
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
                if (data && data.ok === true && Array.isArray(data.stored)) {
                    for (const idx of data.stored) {
                        if (Number.isInteger(idx) && idx >= 0) storedIndices.add(idx);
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
        if (!disabled && activeAbort) {
            await Promise.race([
                queue,
                new Promise(resolve => setTimeout(resolve, Math.max(0, graceMs))),
            ]);
        } else if (!disabled) {
            await queue;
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
        if (activeAbort) {
            try { activeAbort.abort(); } catch (_) {}
            activeAbort = null;
        }
    };

    return { enqueue, buildFinalPayload, abort, getStoredCount: () => storedIndices.size };
}

export async function captureSequence({ video, canvas, detector, poses, signal, expiresIn, onGuide, onProgress, onPoseComplete, startedAt }) {
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (!ctx) throw new Error('Camera capture is unavailable. Use another verification method.');
    const sequenceStart = typeof startedAt === 'number' && Number.isFinite(startedAt) ? startedAt : performance.now();
    const deadline = sequenceStart + expiresIn * 1000;
    const TARGET_INTERVAL_MS = 95;
    const MIN_IDLE_MS = 35;
    const MIN_FRAME_GAP_MS = 110;
    const SERVER_MIN_ELAPSED_MS = 3600;
    let front = null;
    let completed = 0;
    let previousVideoTime = -1;
    let lastGuideKey = '';
    const emitGuide = (message, state, instruction) => {
        const key = state + '|' + instruction + '|' + message;
        if (key === lastGuideKey) return;
        lastGuideKey = key;
        onGuide(message, state, instruction);
    };
    const captures = [];
    let poseChunkStart = 0;
    for (const step of captureSteps(poses)) {
        const holdMs = step.transition ? 120 : 220;
        let stableSince = 0;
        let last = null;
        let lastCapture = 0;
        let nextDelay = TARGET_INTERVAL_MS;
        let firstCheck = true;
        const frames = [];
        const instruction = step.transition ? 'Return to the center.' : directions[step.pose];
        emitGuide('Looking for your face.', 'searching', instruction);
        while (frames.length < step.count) {
            if (!firstCheck || video.readyState < 2 || video.currentTime === previousVideoTime) {
                await waitWithSignal(nextDelay, signal);
            }
            firstCheck = false;
            signal.throwIfAborted();
            const now = performance.now();
            if (now >= deadline) throw new Error('The camera check timed out. Try again or ask your teacher for help.');
            if (video.readyState < 2 || video.currentTime === previousVideoTime) {
                nextDelay = 50;
                continue;
            }
            previousVideoTime = video.currentTime;
            drawPreview(video, canvas, ctx);
            const { detections } = detector.detectForVideo(canvas, nextVideoTimestamp(now));
            const detectElapsed = performance.now() - now;
            nextDelay = Math.max(MIN_IDLE_MS, TARGET_INTERVAL_MS - detectElapsed);
            const sample = detections.length === 1 ? inspectFace(canvas, ctx, detections[0]) : {
                message: detections.length > 1 ? 'Only one person should be in the frame.' : 'Center your face in the oval.',
            };
            if (sample.message || !matchesPose(sample, step.pose, front)) {
                stableSince = 0;
                last = null;
                frames.length = 0;
                emitGuide(sample.message || 'Face detected.', sample.message ? 'searching' : 'detected', instruction);
                continue;
            }

            if (!last || Math.hypot(sample.cx - last.cx, sample.cy - last.cy) > 0.035
                || Math.abs(sample.yaw - last.yaw) > 0.05 || Math.abs(sample.pitch - last.pitch) > 0.05) {
                stableSince = now;
                frames.length = 0;
            }
            last = sample;
            emitGuide('Face detected. Hold steady.', 'detected', instruction);
            if (now - stableSince < holdMs || now - lastCapture < MIN_FRAME_GAP_MS) continue;
            let frame = canvas.toDataURL('image/jpeg', 0.78);
            if (frame.length > 210000) {
                frame = canvas.toDataURL('image/jpeg', 0.70);
            }
            if (!frame.startsWith('data:image/jpeg;base64,') || frame.length > 240000) {
                throw new Error('The camera frame could not be captured. Try again or use device verification.');
            }
            frames.push(frame);
            lastCapture = now;
        }
        if (!front) front = last;
        captures.push(...frames);
        if (!step.transition) {
            completed++;
            onProgress(completed, step.pose);
            if (typeof onPoseComplete === 'function') {
                onPoseComplete({
                    startIndex: poseChunkStart,
                    frames: captures.slice(poseChunkStart),
                    poseIndex: completed - 1,
                    pose: step.pose,
                    isLast: completed === poses.length,
                });
            }
            poseChunkStart = captures.length;
        }
    }
    const remainingFloor = SERVER_MIN_ELAPSED_MS - (performance.now() - sequenceStart);
    if (remainingFloor > 0 && performance.now() + remainingFloor < deadline) {
        await waitWithSignal(remainingFloor, signal);
    }
    return captures;
}
