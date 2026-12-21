// Preview tuning only. The server separately validates every frame, PAD and identity.
export const captureQuality = Object.freeze({
    minLongSide: 640, minShortSide: 480, maxLongSide: 1280,
    // BlazeFace and server YuNet have different confidence scales. Retain
    // weaker detections for the multiple-person veto, never as candidates.
    confidence: .85, minWidth: .25, maxWidth: .70, minHeight: .30, maxHeight: .89,
    offsetX: .17, offsetY: .20, yaw: 15, pitch: 15, roll: 10,
    brightnessMin: 70, brightnessMax: 190, clipFraction: .02,
    contrast: 14, focus: 24, window: 10, required: 8, steadyMs: 500,
    maxDrift: .045, maxSizeChange: .12, countdownMs: 1000,
});

export function drawPreview(video, canvas, ctx, limits = captureQuality) {
    const { videoWidth: width, videoHeight: height } = video;
    const longest = Math.max(width, height);
    if (!Number.isFinite(longest) || longest < limits.minLongSide || Math.min(width, height) < limits.minShortSide) {
        throw new Error('This camera needs at least 640 × 480. Choose a higher resolution or another camera.');
    }
    // The browser delivers upright pixels. Mirror the display only. CSS size
    // and device orientation must never crop bystanders out of analysis.
    const scale = Math.min(1, limits.maxLongSide / longest);
    const w = Math.round(width * scale), h = Math.round(height * scale);
    if (Math.min(w, h) < limits.minShortSide) throw new Error('Choose a standard 4:3 or 16:9 camera view and retry.');
    if (canvas.width !== w || canvas.height !== h) {
        canvas.width = w;
        canvas.height = h;
    }
    ctx.drawImage(video, 0, 0, w, h);
}

function measureFace(ctx, x, y, w, h) {
    const { data } = ctx.getImageData(Math.floor(x), Math.floor(y), w, h);
    const stride = w * 4;
    const luminance = i => data[i] * .299 + data[i + 1] * .587 + data[i + 2] * .114;
    // An inner ellipse limits the effect of hair, clothes and backlighting.
    // Keep a similar Laplacian footprint as the camera resolution changes.
    const radius = Math.max(1, Math.round(Math.min(w, h) / 240));
    const step = Math.max(2, Math.floor(Math.min(w, h) / 72));
    const dx = radius * 4, dy = radius * stride;
    let n = 0, sum = 0, squared = 0, edges = 0, detail = 0, low = 0, high = 0;
    for (let row = radius; row < h - radius; row += step) {
        const vertical = ((row / h - .5) / .47) ** 2;
        for (let col = radius; col < w - radius; col += step) {
            if (vertical + ((col / w - .5) / .43) ** 2 > 1) continue;
            const i = row * stride + col * 4;
            const level = luminance(i);
            const edge = 4 * level - luminance(i - dx) - luminance(i + dx) - luminance(i - dy) - luminance(i + dy);
            n++;
            sum += level;
            squared += level * level;
            edges += edge;
            detail += edge * edge;
            if (level <= 8) low++;
            if (level >= 247) high++;
        }
    }
    const brightness = sum / n;
    return { brightness, dark: low / n, bright: high / n, focus: detail / n - (edges / n) ** 2,
        contrast: Math.sqrt(Math.max(0, squared / n - brightness ** 2)) };
}

const degrees = radians => radians * 180 / Math.PI;
const inFrame = p => p && Number.isFinite(p.x) && Number.isFinite(p.y) && p.x > 0 && p.x < 1 && p.y > 0 && p.y < 1;
const missingLandmarks = { code: 'LANDMARK_DETECTION_FAILED', message: 'Keep both eyes and the center of your face unobstructed.' };
const straight = { code: 'HEAD_POSITION_INVALID', message: 'Keep your head straight and look at the camera.' };

function poseFromEyes(keypoints, width, height) {
    if (!keypoints || keypoints.length < 4 || !keypoints.slice(0, 4).every(inFrame)) return missingLandmarks;
    const [first, second, nose, mouth] = keypoints;
    const [left, right] = first.x < second.x ? [first, second] : [second, first];
    const dx = (right.x - left.x) * width, dy = (right.y - left.y) * height;
    const distance = Math.hypot(dx, dy);
    const eyeX = (left.x + right.x) / 2, eyeY = (left.y + right.y) / 2;
    const perpendicular = point => ((point.y - eyeY) * height * dx - (point.x - eyeX) * width * dy) / distance;
    const mouthHeight = perpendicular(mouth);
    if (distance < 16 || mouthHeight < 12) return missingLandmarks;
    return {
        roll: degrees(Math.atan2(dy, dx)),
        yaw: ((nose.x - eyeX) * width * dx + (nose.y - eyeY) * height * dy) / distance ** 2,
        pitch: perpendicular(nose) / mouthHeight,
    };
}

export function inspectFace(canvas, ctx, detection, limits = captureQuality) {
    const { width, height } = canvas;
    const { originX: x, originY: y, width: w, height: h } = detection.boundingBox || {};
    const confidence = detection.categories?.[0]?.score;
    const cx = (x + w / 2) / width, cy = (y + h / 2) / height;
    const metrics = { cx, cy, width: w / width, height: h / height, confidence };
    const fail = (code, message) => ({ ...metrics, code, message });
    if (![x, y, w, h, cx, cy].every(Number.isFinite)) return fail('FACE_NOT_DETECTED', 'Center your face in the oval.');
    if (w < Math.max(72, width * limits.minWidth) || h < Math.max(72, height * limits.minHeight)) {
        return fail('FACE_TOO_SMALL', 'Move a little closer.');
    }
    if (x < 0 || y < 0 || x + w > width || y + h > height || metrics.width > limits.maxWidth || metrics.height > limits.maxHeight) {
        return fail('FACE_TOO_CLOSE', 'Move back slightly so your full face stays in view.');
    }
    if (Math.abs(cx - .5) > limits.offsetX || Math.abs(cy - .5) > limits.offsetY) {
        return fail('FACE_NOT_CENTERED', 'Center your face in the oval.');
    }
    if (!Number.isFinite(confidence) || confidence < limits.confidence || confidence > 1) {
        return fail('LOW_DETECTION_CONFIDENCE', 'Face the light and keep your whole face visible.');
    }
    const pose = poseFromEyes(detection.keypoints, width, height);
    Object.assign(metrics, pose);
    if (pose.message) return metrics;
    if (Math.abs(pose.roll) > limits.roll) return fail(straight.code, straight.message);
    if (Math.abs(pose.yaw) > .18) {
        return fail('HEAD_POSITION_INVALID', pose.yaw > 0 ? 'Turn slightly to your right.' : 'Turn slightly to your left.');
    }
    if (pose.pitch < .32 || pose.pitch > .76) return fail('HEAD_POSITION_INVALID', 'Look straight at the camera.');
    metrics.positioned = true;
    Object.assign(metrics, measureFace(ctx, x, y, Math.floor(w), Math.floor(h)));
    if (metrics.brightness < limits.brightnessMin || metrics.dark >= limits.clipFraction) {
        return fail('INSUFFICIENT_LIGHTING', 'Add light in front of your face.');
    }
    if (metrics.brightness > limits.brightnessMax || metrics.bright >= limits.clipFraction) {
        return fail('OVEREXPOSED_IMAGE', 'Reduce the light on your face.');
    }
    if (!(metrics.contrast >= limits.contrast)) return fail('LOW_CONTRAST', 'Use even light from the front.');
    metrics.lit = true;
    if (!(metrics.focus >= limits.focus)) return fail('IMAGE_TOO_BLURRY', 'Hold still and let the camera focus.');
    metrics.quality = Math.log1p(metrics.focus) - Math.abs(metrics.brightness - 130) / 100
        - Math.hypot(cx - .5, cy - .5) - Math.abs(pose.yaw) + confidence;
    return metrics;
}

// Check detailed anatomy on the selected pixels, not on every preview tick.
// The MediaPipe face transform is a column-major 4x4 rigid transform.
export function inspectLandmarks(result, limits = captureQuality) {
    if (result.faceLandmarks?.length > 1) return { code: 'MULTIPLE_FACES', message: 'Only one person should be visible.' };
    const points = result.faceLandmarks?.[0], m = result.facialTransformationMatrixes?.[0]?.data;
    const required = [70, 300, 33, 133, 159, 145, 362, 263, 386, 374, 1, 61, 291, 152, 172, 397];
    if (!points || !required.every(i => inFrame(points[i])) || m?.length !== 16 || !m.every(Number.isFinite)) return missingLandmarks;
    const angles = { yawDeg: degrees(Math.atan2(-m[2], Math.hypot(m[0], m[1]))),
        pitchDeg: degrees(Math.atan2(m[6], m[10])), rollDeg: degrees(Math.atan2(m[1], m[0])) };
    if (Math.abs(angles.yawDeg) > limits.yaw || Math.abs(angles.pitchDeg) > limits.pitch ||
        Math.abs(angles.rollDeg) > limits.roll) return { ...angles, ...straight };
    if (points[159].y >= points[145].y || points[386].y >= points[374].y ||
        points[70].y >= points[145].y || points[300].y >= points[374].y ||
        points[152].y <= Math.max(points[61].y, points[291].y, points[1].y)) return missingLandmarks;
    return angles;
}

export function createStabilityWindow(limits = captureQuality) {
    const history = [];
    const clear = () => { history.length = 0; };
    function observe(sample, time) {
        const anchor = history.find(Boolean);
        if (anchor && !sample.message && (Math.hypot(sample.cx - anchor.cx, sample.cy - anchor.cy) > limits.maxDrift ||
            Math.abs(sample.width / anchor.width - 1) > limits.maxSizeChange)) clear();
        history.push(sample.message ? null : { cx: sample.cx, cy: sample.cy, width: sample.width, time });
        if (history.length > limits.window) history.shift();
        const good = history.filter(Boolean);
        const span = good.length ? time - good[0].time : 0;
        return { good: good.length, span, ready: !sample.message && good.length >= limits.required && span >= limits.steadyMs };
    }
    return { observe, clear };
}
