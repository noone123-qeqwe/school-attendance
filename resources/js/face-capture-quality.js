// Preview tuning and strict capture validation. The server independently validates every frame, PAD and identity.
export const ovalGeometry = Object.freeze({
    cx: 0.5,
    cy: 0.5,
    maxWidthFraction: 0.80,
    maxHeightFraction: 0.86,
    aspect: 1.28,
});

export const captureQuality = Object.freeze({
    minLongSide: 640, minShortSide: 480, maxLongSide: 1280,
    // BlazeFace and server YuNet have different confidence scales. Retain
    // weaker detections for the multiple-person veto, never as candidates.
    confidence: .85,
    minFacePx: 72,
    minOvalWidth: .38,
    minOvalHeight: .38,
    maxOvalWidth: .94,
    maxOvalHeight: .96,
    maxWidth: .82,
    maxHeight: .90,
    centerOffsetXRatio: .24,
    centerOffsetYRatio: .28,
    // BlazeFace tightly wraps eyes-to-lower-face; expand upward for forehead and slightly down for chin.
    foreheadExpand: .12,
    chinExpand: .04,
    yaw: 13, pitch: 14, roll: 10,
    yawProxy: .16, pitchMin: .34, pitchMax: .74,
    brightnessMin: 68, brightnessMax: 195,
    severeBrightnessMin: 48, severeBrightnessMax: 220,
    clipFraction: .02, severeClipFraction: .08,
    contrast: 15, severeContrast: 11,
    focusRaw: 26, focus: 20, severeFocus: 11,
    regionStdMin: 4.5, regionClipMax: .80,
    // Share of one eye area hidden by a reflection. Keep equal to the severe limit
    // in _has_specular_eye_glare() in match_profile_face.py.
    eyeGlareMax: .36,
    // Strict consecutive-frame stability: any failed frame resets the streak.
    window: 8, required: 6, sampleStreak: 3, steadyMs: 450,
    maxDrift: .038, maxSizeChange: .095,
    maxFrameStep: .024, maxFrameSizeStep: .065,
    countdownMs: 1000,
    allowNaturalBlink: false,
});

export function detectCameraQualityProfile({
    width = 0,
    height = 0,
    frameRate = null,
    fixedFocus = false,
    noiseRatio = 1,
    analysisMs = 0,
    performanceProfile = null,
    allowCompactResolution = false,
} = {}) {
    const longSide = Math.max(Number(width) || 0, Number(height) || 0);
    const shortSide = Math.min(Number(width) || 0, Number(height) || 0);
    const resolutionTier = longSide >= 1600 ? 'fhd'
        : longSide >= 960 ? 'hd'
        : (longSide >= 600 && shortSide >= 440) ? 'vga'
        : (longSide >= 360 && shortSide >= 240) ? 'sd' : 'unknown';
    const hasHighGrain = Number.isFinite(noiseRatio) && noiseRatio >= 2.8;
    const opticsTier = (fixedFocus === true || resolutionTier === 'sd' || resolutionTier === 'vga' || hasHighGrain)
        ? 'soft'
        : ((resolutionTier === 'fhd' || resolutionTier === 'hd') && (!Number.isFinite(noiseRatio) || noiseRatio < 2.4))
            ? 'crisp'
            : 'standard';
    const validFps = Number.isFinite(frameRate) && frameRate > 0 ? Number(frameRate) : null;
    let speedTier = 'baseline';
    if (performanceProfile !== null || analysisMs > 0 || validFps !== null) {
        if (performanceProfile === 'lightweight' || analysisMs >= 70 || (validFps !== null && validFps <= 16)) {
            speedTier = 'slow';
        } else if (performanceProfile === 'high'
            || (performanceProfile !== 'lightweight' && analysisMs > 0 && analysisMs <= 28 && (validFps === null || validFps >= 24))) {
            speedTier = 'fast';
        } else {
            speedTier = 'balanced';
        }
    }
    return Object.freeze({
        resolutionTier,
        opticsTier,
        speedTier,
        fixedFocus: Boolean(fixedFocus),
        frameRate: validFps,
        allowCompactResolution: Boolean(allowCompactResolution),
    });
}

export function resolveCaptureLimits(base = captureQuality, {
    livenessMode = false,
    lowLightBoost = 0,
    cameraProfile = null,
} = {}) {
    const boost = Number.isFinite(lowLightBoost) ? Math.max(0, lowLightBoost) : 0;
    const lowLightActive = boost >= 0.15;
    if (!livenessMode && !lowLightActive && !cameraProfile) return base;
    let resolved;
    if (!livenessMode) {
        resolved = lowLightActive ? {
            ...base,
            brightnessMin: 46,
            severeBrightnessMin: 34,
            clipFraction: .05,
            contrast: 12,
            focusRaw: 21,
            focus: 16.5,
        } : { ...base };
    } else {
        resolved = {
            ...base,
            minOvalWidth: .34,
            minOvalHeight: .34,
            yaw: 18,
            pitch: 18,
            roll: 18,
            yawProxy: .20,
            pitchMin: .30,
            pitchMax: .78,
            maxDrift: .090,
            maxSizeChange: .14,
            maxFrameStep: .055,
            maxFrameSizeStep: .095,
            allowNaturalBlink: true,
            foreheadExpand: .08,
            ovalContourTolerance: 1.07,
            confidence: lowLightActive ? .76 : .80,
            brightnessMin: lowLightActive ? 38 : 44,
            severeBrightnessMin: lowLightActive ? 28 : 32,
            clipFraction: .065,
            severeClipFraction: .18,
            contrast: lowLightActive ? 10.5 : 11.5,
            severeContrast: 8.5,
            focusRaw: lowLightActive ? 18 : 20,
            focus: lowLightActive ? 14.5 : 16,
            severeFocus: 9.5,
            regionStdMin: 3.4,
        };
    }

    if (cameraProfile) {
        if (livenessMode || cameraProfile.allowCompactResolution) {
            resolved.minLongSide = 360;
            resolved.minShortSide = 270;
            resolved.minFacePx = cameraProfile.resolutionTier === 'sd' ? 52 : 64;
            // Only compact captures can use a 768px long edge. A 16:9 review
            // frame would otherwise shrink below its required 480px short edge.
            if (cameraProfile.speedTier === 'slow') {
                resolved.maxLongSide = Math.min(resolved.maxLongSide, 768);
            } else if (cameraProfile.speedTier !== 'fast') {
                resolved.maxLongSide = Math.min(resolved.maxLongSide, 960);
            }
        }
        if (cameraProfile.opticsTier === 'soft') {
            resolved.focus = Math.max(resolved.severeFocus + 2.5, resolved.focus - 2.5);
            resolved.focusRaw = Math.max(resolved.severeFocus + 4.5, resolved.focusRaw - 3.0);
            resolved.contrast = Math.max(resolved.severeContrast + 1.0, resolved.contrast - 1.0);
            resolved.confidence = Math.max(0.72, Number((resolved.confidence - 0.03).toFixed(2)));
        }
        if (cameraProfile.speedTier === 'slow') {
            resolved.window = 6;
            resolved.required = 4;
            resolved.sampleStreak = 2;
            resolved.steadyMs = 420;
            resolved.maxFrameStep = Number((resolved.maxFrameStep + 0.010).toFixed(3));
        } else if (cameraProfile.speedTier === 'fast' && livenessMode) {
            resolved.window = 7;
            resolved.required = 5;
            resolved.sampleStreak = 2;
            resolved.steadyMs = 380;
        }
    }

    return Object.freeze(resolved);
}

export const captureMessages = Object.freeze({
    showFace: 'Show your face to the camera.',
    insideFrame: 'Move your face to the middle of the picture.',
    centerFace: 'Center your face.',
    moveCloser: 'Move closer to the camera.',
    moveFarther: 'Move farther away.',
    lookStraight: 'Look straight ahead.',
    improveLighting: 'Improve the lighting.',
    holdStill: 'Hold still.',
    blurry: 'Image is blurry. Please adjust your position.',
    obstructed: 'Keep your eyes, nose, and mouth clearly visible.',
    multipleFaces: 'Keep only one face in view.',
    glare: 'Glare on your glasses. Tilt your chin down slightly.',
});

// Single canonical oval definition shared 1:1 by the CSS guide, frontend validation, and Python backend.
export function getOvalBounds(width, height, geometry = ovalGeometry) {
    const safeW = Number(width), safeH = Number(height);
    if (!Number.isFinite(safeW) || !Number.isFinite(safeH) || safeW <= 0 || safeH <= 0) {
        return { cx: geometry.cx, cy: geometry.cy, rx: .34, ry: .43, widthPx: 0, heightPx: 0 };
    }
    const maxOvalW = safeW * geometry.maxWidthFraction;
    const maxOvalH = safeH * geometry.maxHeightFraction;
    const heightPx = Math.min(maxOvalH, maxOvalW * geometry.aspect);
    const widthPx = heightPx / geometry.aspect;
    return {
        cx: geometry.cx,
        cy: geometry.cy,
        rx: (widthPx / 2) / safeW,
        ry: (heightPx / 2) / safeH,
        widthPx,
        heightPx,
    };
}

export function ellipseDistance(u, v, oval) {
    return ((u - oval.cx) / oval.rx) ** 2 + ((v - oval.cy) / oval.ry) ** 2;
}

export function faceBoundsInOval(fullBox, oval, keypoints = null, tolerance = 1.0) {
    const { cx, cy, rx, ry } = fullBox;
    // Check 16 perimeter points of the full face ellipse (forehead, chin, cheeks, temples, jawline).
    for (let i = 0; i < 16; i++) {
        const angle = (i * Math.PI) / 8;
        const u = cx + rx * Math.cos(angle);
        const v = cy + ry * Math.sin(angle);
        if (ellipseDistance(u, v, oval) > tolerance) return false;
    }
    if (Array.isArray(keypoints)) {
        for (const point of keypoints) {
            if (!point || !Number.isFinite(point.x) || !Number.isFinite(point.y)) continue;
            if (ellipseDistance(point.x, point.y, oval) > tolerance) return false;
        }
    }
    return true;
}

// The guide follows the face inside this range. The Python verifier applies the
// same rule with a small allowance for its own detector, so keep both in step.
export const guideRange = Object.freeze({ travelX: .24, travelY: .14, minScale: .5, fill: .70, frameMargin: .01 });

const clamp = (value, min, max) => min > max ? (min + max) / 2 : Math.max(min, Math.min(max, value));

// Full head outline in normalized coordinates, including the forehead and chin.
export function fullFaceBox({ originX: x, originY: y, width: w, height: h }, width, height, limits) {
    const nh = h / height;
    const top = y / height - nh * limits.foreheadExpand;
    const bottom = (y + h) / height + nh * limits.chinExpand;
    const left = x / width, right = (x + w) / width;
    return { left, right, top, bottom, cx: (left + right) / 2, cy: (top + bottom) / 2, rx: (right - left) / 2, ry: (bottom - top) / 2 };
}

/**
 * Fit the checked area to the user instead of asking the user to fit a fixed oval.
 * Users never see this area. They see the outline from face-outline.js.
 * Distance limits still use the full-size oval, so a face that is too small for
 * reliable recognition is never accepted because its guide shrank with it.
 * Detector jitter stays inside a dead band, which keeps the area still.
 */
export function createGuideTracker({ range = guideRange, lostMs = 700 } = {}) {
    let current = null, tracking = false, moving = false, lostAt = null, frame = '';
    function observe(box, width, height, limits = captureQuality, now = 0) {
        const base = getOvalBounds(width, height);
        // A new camera shape makes the previous normalized guide meaningless.
        if (frame !== width / height) { frame = width / height; current = null; tracking = moving = false; }
        current ||= { ...base, scale: 1 };
        const usable = box && [box.originX, box.originY, box.width, box.height].every(Number.isFinite)
            && box.width > 0 && box.height > 0;
        if (!usable) {
            lostAt ??= now;
            if (tracking && now - lostAt >= lostMs) {
                current = { ...base, scale: 1 };
                tracking = moving = false;
            }
            return current;
        }
        lostAt = null;
        const face = fullFaceBox(box, width, height, limits);
        const scale = clamp(Math.max(face.rx / base.rx, face.ry / base.ry) / range.fill, range.minScale, 1);
        const rx = base.rx * scale, ry = base.ry * scale;
        const cx = clamp(face.cx, Math.max(base.cx - range.travelX, rx + range.frameMargin),
            Math.min(base.cx + range.travelX, 1 - rx - range.frameMargin));
        const cy = clamp(face.cy, Math.max(base.cy - range.travelY, ry + range.frameMargin),
            Math.min(base.cy + range.travelY, 1 - ry - range.frameMargin));
        const shift = Math.hypot((cx - current.cx) / current.rx, (cy - current.cy) / current.ry);
        const resize = Math.abs(scale / current.scale - 1);
        if (!tracking) moving = true;
        else if (shift > .10 || resize > .09) moving = true;
        else if (shift < .03 && resize < .03) moving = false;
        if (!moving) return current;
        // Snap to a newly found face. Afterwards approach it, so one odd box cannot jerk the guide.
        const step = tracking ? .6 : 1;
        tracking = true;
        const mix = (from, to) => from + (to - from) * step;
        const next = mix(current.scale, scale);
        current = {
            cx: mix(current.cx, cx), cy: mix(current.cy, cy), scale: next,
            rx: base.rx * next, ry: base.ry * next, widthPx: base.widthPx * next, heightPx: base.heightPx * next,
        };
        return current;
    }
    return { observe };
}

/** Mean brightness around the face, from a small RGBA thumbnail. Needed to recognise backlighting. */
export function measureSurroundings(data, columns, rows, box) {
    const left = (box.left ?? 0) - .06, right = (box.right ?? 1) + .06;
    let sum = 0, count = 0;
    for (let y = 0; y < rows; y++) {
        const v = (y + .5) / rows;
        for (let x = 0; x < columns; x++) {
            const u = (x + .5) / columns;
            // Skip the face, and the neck and clothing below it.
            if (u > left && u < right && v > (box.top ?? 0) - .06) continue;
            const i = (y * columns + x) * 4;
            sum += data[i] * .299 + data[i + 1] * .587 + data[i + 2] * .114;
            count++;
        }
    }
    return count >= 12 ? sum / count : null;
}

const LIGHT_CODES = new Set(['INSUFFICIENT_LIGHTING', 'OVEREXPOSED_IMAGE', 'LOW_CONTRAST']);
export const isLightIssue = code => LIGHT_CODES.has(code);

/**
 * Explain why a frame failed its lighting check. This only chooses the advice.
 * inspectFace() alone decides whether a frame is good enough to use.
 */
// A background this much brighter than the face means the light is behind the person.
const backlitBy = 45;

export function describeLighting(sample, surroundings = null) {
    if (!isLightIssue(sample?.code)) return null;
    if (sample.code === 'OVEREXPOSED_IMAGE') return { issue: 'bright', message: 'Too bright. Move away from direct glare.' };
    const face = Number.isFinite(sample.faceLuma) ? sample.faceLuma : sample.brightness;
    if (Number.isFinite(surroundings) && Number.isFinite(face) && surroundings - face >= backlitBy) {
        return { issue: 'backlit', message: 'Bright light behind you. Turn to face it.' };
    }
    if (sample.sideDifference > 55) return { issue: 'uneven', message: 'Turn toward the light to even out the shadows.' };
    if (sample.code === 'LOW_CONTRAST') return { issue: 'flat', message: 'Improve your lighting. Face a lamp or window.' };
    return { issue: 'dark', message: 'Too dark. Move toward a light.' };
}

/**
 * How much of the picture the head fills, as the server measures it. The live-person check looks
 * at the face with its surroundings, so the tighter side of the picture decides. The factors turn
 * the browser detector's square box into the server's taller, narrower one.
 */
export const pictureShare = ({ width, height }) => Math.max(height * 1.19, width * .92);

// The live-person check is most reliable when the head fills about half of the picture. Too close
// hides the surroundings it needs, and laptop webcams also leave it unsure when the face is far away
// or dim. Ask for a better picture first, for a few seconds per scan in all. This never blocks a scan.
export function createBestPictureHold({
    // Phones show less around the face, so they ask for more room (see docs/biometric-face-architecture.md).
    // After a refusal phones also ask for light.
    minOvalShare = .66, closeOnly = false, careful = false,
    maxPictureShare = closeOnly ? (careful ? .55 : .60) : .68, minBrightness = closeOnly ? 90 : 115, maxMs = 10000,
} = {}) {
    let since = null;
    return {
        apply(sample, now, lightChanging = false, surroundings = null) {
            if (!sample || sample.code || sample.state !== 'valid') return false;
            const close = pictureShare(sample) > maxPictureShare;
            const far = !closeOnly && sample.width < sample.ovalRx * 2 * minOvalShare;
            const dim = (!closeOnly || careful) && sample.brightness < minBrightness;
            const face = Number.isFinite(sample.faceLuma) ? sample.faceLuma : sample.brightness;
            // A bright wall is fine. Only a face that is dark in the picture as well needs to turn.
            const backlit = Number.isFinite(surroundings) && face < 80 && surroundings - face >= backlitBy;
            if (!close && !far && !dim && !backlit && (closeOnly || !lightChanging)) return false;
            since ??= now;
            if (now - since >= maxMs) return false;
            Object.assign(sample, { state: 'adjust' }, close
                ? { code: 'FACE_TOO_CLOSE', message: 'Move back a little.' }
                : far
                ? { code: 'FACE_TOO_SMALL', message: 'Move a little closer.' }
                : backlit
                ? { code: 'INSUFFICIENT_LIGHTING', message: 'Bright light behind you. Turn to face it.' }
                : { code: 'INSUFFICIENT_LIGHTING', message: lightChanging
                    ? 'Adjusting to your lighting…' : 'Add light in front of you for a better scan.' });
            return true;
        },
    };
}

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

// BlazeFace reads a 128px input without antialiasing, so grain from a weak sensor
// aliases into it and hides the face. Averaging the frame down first removes the
// grain. Halve in steps: one large drawImage reduction skips source pixels.
export function createDetectionView(longSide = 160) {
    const steps = [];
    return {
        render(source) {
            let input = source, w = source.width, h = source.height;
            for (let i = 0; Math.max(w, h) > longSide; i++) {
                const scale = Math.max(.5, longSide / Math.max(w, h));
                w = Math.max(1, Math.round(w * scale));
                h = Math.max(1, Math.round(h * scale));
                const step = steps[i] ||= document.createElement('canvas');
                if (step.width !== w || step.height !== h) { step.width = w; step.height = h; }
                const ctx = step.getContext('2d');
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
                ctx.drawImage(input, 0, 0, w, h);
                input = step;
            }
            return input;
        },
        dispose() {
            for (const step of steps) step.width = step.height = 0;
            steps.length = 0;
        },
    };
}

// Retry weak or missing detections on the clean view. Only the face location is
// reused: exposure, focus and visibility are still measured on the camera pixels.
// More than one face in either image is kept, so the bystander veto still applies.
export function retryDetectionClean(original, detect, canvas, view, trusted = captureQuality.confidence) {
    const found = original.detections || [];
    if (found.length > 1 || found[0]?.categories?.[0]?.score >= trusted) return original;
    const small = view.render(canvas);
    if (small === canvas) return original;
    const cleaned = detect(small).detections || [];
    if (!cleaned.length) return original;
    if (cleaned.length === 1 && found.length && !(cleaned[0].categories?.[0]?.score > found[0].categories?.[0]?.score)) {
        return original;
    }
    const sx = canvas.width / small.width, sy = canvas.height / small.height;
    // Keypoints are already normalized to the image; boxes are in pixels.
    return { ...original, detections: cleaned.map(face => ({ ...face, boundingBox: {
        ...face.boundingBox,
        originX: face.boundingBox.originX * sx, originY: face.boundingBox.originY * sy,
        width: face.boundingBox.width * sx, height: face.boundingBox.height * sy,
    } })) };
}

// Landmarks need more detail than the detector. Their coordinates are normalized.
export function retryLandmarksClean(original, detect, canvas, view) {
    if (original.faceLandmarks?.length) return original;
    const small = view.render(canvas);
    return small === canvas ? original : detect(small);
}

function measureRegion(grid, gridSize, u0, v0, u1, v1) {
    const c0 = Math.max(0, Math.min(gridSize - 1, Math.floor(u0 * gridSize)));
    const c1 = Math.max(c0 + 1, Math.min(gridSize, Math.ceil(u1 * gridSize)));
    const r0 = Math.max(0, Math.min(gridSize - 1, Math.floor(v0 * gridSize)));
    const r1 = Math.max(r0 + 1, Math.min(gridSize, Math.ceil(v1 * gridSize)));
    let n = 0, sum = 0, sq = 0, clipped = 0;
    for (let r = r0; r < r1; r++) {
        const rowOffset = r * gridSize;
        for (let c = c0; c < c1; c++) {
            const val = grid[rowOffset + c];
            n++;
            sum += val;
            sq += val * val;
            if (val <= 8 || val >= 247) clipped++;
        }
    }
    if (!n) return { mean: 0, std: 0, clipped: 1 };
    const mean = sum / n;
    return { mean, std: Math.sqrt(Math.max(0, sq / n - mean * mean)), clipped: clipped / n };
}

// Score detail close to the landmarks. The broader visibility patches can
// include the edge of bangs or the temples, even when both eyes are visible.
function featureSharpness(smooth, size, { u, v }) {
    const x0 = Math.max(2, Math.round((u - .07) * size));
    const x1 = Math.min(size - 2, Math.round((u + .07) * size));
    const y0 = Math.max(2, Math.round((v - .02) * size));
    const y1 = Math.min(size - 2, Math.round((v + .05) * size));
    let detail = 0, count = 0;
    for (let y = y0; y < y1; y++) {
        for (let x = x0; x < x1; x++) {
            const i = y * size + x;
            const edge = 4 * smooth[i] - smooth[i - 1] - smooth[i + 1] - smooth[i - size] - smooth[i + size];
            detail += edge * edge;
            count++;
        }
    }
    return count ? Math.log1p(detail / count) : 0;
}

/**
 * Largest share of either eye area that is blown out by a reflection, usually on
 * glasses. Uses the same areas and limits as the server, measured in eye distances,
 * so users hear about glare before an upload instead of after a failed check.
 * A bright scene is not glare: the lens must stand out from the lower face.
 */
function measureEyeGlare(smooth, size, eyes) {
    const [a, b] = eyes.map(({ u, v }) => ({ x: u * size, y: v * size }));
    const unit = Math.hypot(b.x - a.x, b.y - a.y);
    if (!(unit >= 12)) return 0;
    const area = (x0, y0, x1, y1) => {
        const values = [];
        for (let y = Math.max(1, Math.round(y0)); y < Math.min(size - 1, y1); y++) {
            for (let x = Math.max(1, Math.round(x0)); x < Math.min(size - 1, x1); x++) values.push(smooth[y * size + x]);
        }
        return values.sort((first, second) => first - second);
    };
    const midX = (a.x + b.x) / 2, midY = (a.y + b.y) / 2;
    const lower = area(midX - .74 * unit, midY + .35 * unit, midX + .74 * unit, midY + 1.25 * unit);
    if (!lower.length) return 0;
    const skin = lower[lower.length >> 1];
    if (skin >= 205) return 0;
    let worst = 0;
    for (const eye of [a, b]) {
        const values = area(eye.x - .4 * unit, eye.y - .23 * unit, eye.x + .4 * unit, eye.y + .23 * unit);
        if (!values.length || values[Math.floor(values.length * .95)] - skin < 75) continue;
        worst = Math.max(worst, values.filter(value => value >= 238).length / values.length);
    }
    return worst;
}

function measureFace(ctx, x, y, w, h, keypoints, canvasWidth, canvasHeight) {
    const ix = Math.max(0, Math.floor(x));
    const iy = Math.max(0, Math.floor(y));
    const iw = Math.max(1, Math.min(canvasWidth - ix, Math.floor(w)));
    const ih = Math.max(1, Math.min(canvasHeight - iy, Math.floor(h)));
    const { data } = ctx.getImageData(ix, iy, iw, ih);

    // Downsample to a canonical 112x112 grayscale grid (matching SFace aligned resolution)
    // so blur variance and regional visibility are resolution-invariant across cameras.
    const gridSize = Math.min(112, Math.max(48, Math.min(iw, ih)));
    const grid = new Float32Array(gridSize * gridSize);
    for (let r = 0; r < gridSize; r++) {
        const sy0 = Math.floor((r * ih) / gridSize);
        const sy1 = Math.max(sy0 + 1, Math.floor(((r + 1) * ih) / gridSize));
        const stepY = (sy1 - sy0) >= 4 ? 2 : 1;
        for (let c = 0; c < gridSize; c++) {
            const sx0 = Math.floor((c * iw) / gridSize);
            const sx1 = Math.max(sx0 + 1, Math.floor(((c + 1) * iw) / gridSize));
            const stepX = (sx1 - sx0) >= 4 ? 2 : 1;
            let acc = 0, cnt = 0;
            for (let sy = sy0; sy < sy1; sy += stepY) {
                const rowBase = sy * iw * 4;
                for (let sx = sx0; sx < sx1; sx += stepX) {
                    const idx = rowBase + sx * 4;
                    acc += data[idx] * .299 + data[idx + 1] * .587 + data[idx + 2] * .114;
                    cnt++;
                }
            }
            grid[r * gridSize + c] = cnt ? acc / cnt : 0;
        }
    }

    // 3x3 Gaussian blur suppresses single-pixel ISO noise and JPEG ringing before Laplacian focus check.
    const smooth = new Float32Array(gridSize * gridSize);
    for (let r = 1; r < gridSize - 1; r++) {
        const rUp = (r - 1) * gridSize, rMid = r * gridSize, rDn = (r + 1) * gridSize;
        for (let c = 1; c < gridSize - 1; c++) {
            smooth[rMid + c] = (
                grid[rUp + c - 1] + 2 * grid[rUp + c] + grid[rUp + c + 1] +
                2 * grid[rMid + c - 1] + 4 * grid[rMid + c] + 2 * grid[rMid + c + 1] +
                grid[rDn + c - 1] + 2 * grid[rDn + c] + grid[rDn + c + 1]
            ) / 16;
        }
    }

    let n = 0, sum = 0, squared = 0, low = 0, high = 0;
    let dn = 0, dSum = 0, dSquared = 0;
    let rawEdges = 0, rawDetail = 0, denEdges = 0, denDetail = 0, lapN = 0;
    for (let r = 1; r < gridSize - 1; r++) {
        const verticalDetail = ((r / gridSize - .5) / .45) ** 2;
        const verticalTone = ((r / gridSize - .54) / .32) ** 2;
        const rUp = (r - 1) * gridSize, rMid = r * gridSize, rDn = (r + 1) * gridSize;
        for (let c = 1; c < gridSize - 1; c++) {
            const inDetail = verticalDetail + ((c / gridSize - .5) / .42) ** 2 <= 1;
            if (!inDetail) continue;
            const level = grid[rMid + c];
            dn++;
            dSum += level;
            dSquared += level * level;
            const inToneCore = verticalTone + ((c / gridSize - .50) / .32) ** 2 <= 1;
            if (inToneCore) {
                n++;
                sum += level;
                squared += level * level;
                if (level <= 8) low++;
                if (level >= 247) high++;
            }
            if (r >= 2 && r < gridSize - 2 && c >= 2 && c < gridSize - 2) {
                const rawEdge = 4 * level - grid[rMid + c - 1] - grid[rMid + c + 1] - grid[rUp + c] - grid[rDn + c];
                const denEdge = 4 * smooth[rMid + c] - smooth[rMid + c - 1] - smooth[rMid + c + 1]
                    - smooth[rUp + c] - smooth[rDn + c];
                rawEdges += rawEdge;
                rawDetail += rawEdge * rawEdge;
                denEdges += denEdge;
                denDetail += denEdge * denEdge;
                lapN++;
            }
        }
    }

    const brightness = n ? sum / n : 0;
    const coreContrast = n ? Math.sqrt(Math.max(0, squared / n - brightness ** 2)) : 0;
    const detailMean = dn ? dSum / dn : 0;
    const detailContrast = dn ? Math.sqrt(Math.max(0, dSquared / dn - detailMean ** 2)) : 0;
    const contrast = Math.max(coreContrast, detailContrast);
    const rawFocusVal = lapN ? rawDetail / lapN - (rawEdges / lapN) ** 2 : 0;
    const denFocusVal = lapN ? denDetail / lapN - (denEdges / lapN) ** 2 : 0;
    const faceMinPx = Math.min(iw, ih);
    const noiseRatio = denFocusVal > 0.5 ? rawFocusVal / denFocusVal : 1;
    const focusGain = (brightness >= 28 && brightness < 96) ? Math.min(2.6, Math.pow(96 / brightness, 1.35)) : 1;
    const scaleGain = (faceMinPx >= 48 && faceMinPx < 112 && denFocusVal >= 3.8)
        ? Math.min(1.55, Math.pow(112 / faceMinPx, 0.75))
        : 1;
    const focus = denFocusVal * focusGain * scaleGain;
    const focusRaw = ((brightness >= 28 && brightness < 96 && denFocusVal >= 4.5)
        ? rawFocusVal * Math.min(2.2, Math.pow(96 / brightness, 1.15))
        : rawFocusVal) * scaleGain;

    // Check eye and mouth patches anchored to detected keypoints for masks, hands, or severe glare obstruction.
    let minRegionStd = Infinity;
    let maxRegionClip = 0;
    let featureDetail = 0;
    let faceLuma = brightness;
    let sideDifference = 0;
    let eyeGlare = 0;
    if (Array.isArray(keypoints) && keypoints.length >= 4) {
        const toRel = p => ({ u: (p.x * canvasWidth - ix) / iw, v: (p.y * canvasHeight - iy) / ih });
        const [e1, e2, nose, mouth] = keypoints.slice(0, 4).map(toRel);
        // Meter below the eyes, away from the hairline, glasses and background.
        // Reuse the raw grid so lighting never requires an extra full-frame read.
        const cheek = eye => {
            const u = .8 * eye.u + .2 * nose.u;
            const v = .5 * (eye.v + mouth.v);
            return measureRegion(grid, gridSize, u - .07, v - .055, u + .07, v + .055).mean;
        };
        for (const point of [e1, e2, nose, mouth]) {
            featureDetail += featureSharpness(smooth, gridSize, point) / 4;
        }
        eyeGlare = measureEyeGlare(smooth, gridSize, [e1, e2]);
        const left = cheek(e1), right = cheek(e2);
        faceLuma = (left + right) / 2;
        sideDifference = Math.abs(left - right);
        const patches = [
            [e1.u - .13, e1.v - .08, e1.u + .13, e1.v + .08],
            [e2.u - .13, e2.v - .08, e2.u + .13, e2.v + .08],
            [mouth.u - .18, mouth.v - .09, mouth.u + .18, mouth.v + .09],
        ];
        for (const [u0, v0, u1, v1] of patches) {
            const stats = measureRegion(grid, gridSize, u0, v0, u1, v1);
            if (stats.std < minRegionStd) minRegionStd = stats.std;
            if (stats.clipped > maxRegionClip) maxRegionClip = stats.clipped;
        }
    }

    return {
        brightness,
        faceLuma, sideDifference, featureDetail, eyeGlare,
        dark: n ? low / n : 1,
        bright: n ? high / n : 0,
        focusRaw,
        focus,
        contrast,
        noiseRatio,
        faceMinPx,
        minRegionStd: Number.isFinite(minRegionStd) ? minRegionStd : contrast,
        maxRegionClip,
    };
}

const degrees = radians => radians * 180 / Math.PI;
const inFrame = p => p && Number.isFinite(p.x) && Number.isFinite(p.y) && p.x > 0 && p.x < 1 && p.y > 0 && p.y < 1;
const missingLandmarks = { code: 'LANDMARK_DETECTION_FAILED', state: 'invalid', message: captureMessages.obstructed };
const straight = { code: 'HEAD_POSITION_INVALID', state: 'adjust', message: captureMessages.lookStraight };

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

export function inspectFace(canvas, ctx, detection, limits = captureQuality, holdState = null, guide = null) {
    const { width, height } = canvas;
    const oval = getOvalBounds(width, height);
    const zone = guide || oval;
    const { originX: x, originY: y, width: w, height: h } = detection.boundingBox || {};
    const confidence = detection.categories?.[0]?.score;
    const cx = (x + w / 2) / width, cy = (y + h / 2) / height;
    const nw = w / width, nh = h / height;
    const metrics = { cx, cy, width: nw, height: nh, confidence, ovalRx: oval.rx, ovalRy: oval.ry };
    const fail = (code, message, state = 'invalid') => ({ ...metrics, code, state, message });

    if (![x, y, w, h, cx, cy].every(Number.isFinite) || w <= 0 || h <= 0) {
        return fail('FACE_NOT_DETECTED', captureMessages.showFace, 'invalid');
    }

    // Full-head silhouette including forehead and chin for strict oval containment.
    const fullBox = fullFaceBox(detection.boundingBox, width, height, limits);
    const { top, bottom, left, right } = fullBox;
    metrics.bounds = { top, bottom, left, right };
    const ovalW = oval.rx * 2;
    const ovalH = oval.ry * 2;
    const fullW = fullBox.rx * 2;
    const fullH = fullBox.ry * 2;

    // 1. Distance: too close (larger than permitted oval or overflowing frame).
    if (fullW > ovalW * limits.maxOvalWidth || fullH > ovalH * limits.maxOvalHeight
        || nw > limits.maxWidth || nh > limits.maxHeight) {
        return fail('FACE_TOO_CLOSE', captureMessages.moveFarther, 'invalid');
    }

    // 2. Strict full-face oval containment: forehead, chin, left/right cheeks, and keypoints must stay inside oval.
    const primaryKeypoints = Array.isArray(detection.keypoints) ? detection.keypoints.slice(0, 4) : null;
    const frameClipped = left < 0.005 || right > 0.995 || top < 0.005 || bottom > 0.995;
    const offCenterTopClipped = zone !== oval && !faceBoundsInOval(fullBox, oval, primaryKeypoints, 1.04) && (y - 0.12 * h) < 0;
    if (frameClipped || offCenterTopClipped || !faceBoundsInOval(fullBox, zone, primaryKeypoints, 1.0)) {
        return fail('FACE_OUTSIDE_OVAL', captureMessages.insideFrame, 'invalid');
    }

    // 3. Detection confidence check.
    if (!Number.isFinite(confidence) || confidence < limits.confidence || confidence > 1) {
        return fail('LOW_DETECTION_CONFIDENCE', captureMessages.obstructed, 'invalid');
    }

    // 4. Resolution and distance: too far away for reliable recognition.
    if (w < limits.minFacePx || h < limits.minFacePx
        || fullW < ovalW * limits.minOvalWidth || fullH < ovalH * limits.minOvalHeight) {
        return fail('FACE_TOO_SMALL', captureMessages.moveCloser, 'adjust');
    }

    // 5. Centering inside the oval (with gentle hysteresis deadband once already positioned).
    const holdPos = Boolean(holdState?.positioned);
    const centerXLimit = holdPos ? limits.centerOffsetXRatio * 1.22 : limits.centerOffsetXRatio;
    const centerYLimit = holdPos ? limits.centerOffsetYRatio * 1.20 : limits.centerOffsetYRatio;
    if (Math.abs(fullBox.cx - zone.cx) > zone.rx * centerXLimit
        || Math.abs(fullBox.cy - zone.cy) > zone.ry * centerYLimit) {
        return fail('FACE_NOT_CENTERED', captureMessages.centerFace, 'adjust');
    }

    // 6. Keypoint visibility and straight-ahead head pose (strictly bounded within server pose limits).
    const pose = poseFromEyes(detection.keypoints, width, height);
    Object.assign(metrics, pose);
    if (pose.message) return metrics;
    const rollLimit = Math.min(22.5, holdPos ? limits.roll + 3 : limits.roll);
    const yawLimit = Math.min(0.225, holdPos ? limits.yawProxy + 0.03 : limits.yawProxy);
    const pitchMinLimit = Math.max(0.285, holdPos ? limits.pitchMin - 0.03 : limits.pitchMin);
    const pitchMaxLimit = Math.min(0.795, holdPos ? limits.pitchMax + 0.03 : limits.pitchMax);
    if (Math.abs(pose.roll) > rollLimit || Math.abs(pose.yaw) > yawLimit
        || pose.pitch < pitchMinLimit || pose.pitch > pitchMaxLimit) {
        return fail(straight.code, straight.message, straight.state);
    }
    metrics.positioned = true;

    // 7. Face pixels: lighting, noise-resistant focus, and eye/mouth obstruction checks.
    Object.assign(metrics, measureFace(ctx, x, y, w, h, detection.keypoints, width, height));
    // Name glasses glare before general lighting, which would give the wrong advice.
    if (metrics.eyeGlare >= limits.eyeGlareMax) return fail('FACE_GLARE', captureMessages.glare, 'adjust');
    const holdLit = Boolean(holdState?.lit);
    const briMin = holdLit ? Math.max(limits.severeBrightnessMin + 4, limits.brightnessMin - 10) : limits.brightnessMin;
    const briMax = holdLit ? Math.min(limits.severeBrightnessMax - 4, limits.brightnessMax + 13) : limits.brightnessMax;
    const clipMax = holdLit ? Math.min(limits.severeClipFraction - 0.01, limits.clipFraction + 0.03) : limits.clipFraction;
    const contrastMin = holdLit ? Math.max(limits.severeContrast + 1, limits.contrast - 2.5) : limits.contrast;
    const effectiveBrightness = Number.isFinite(metrics.faceLuma)
        ? Math.max(metrics.brightness, metrics.faceLuma * 0.94)
        : metrics.brightness;
    const cheeksWellLit = Number.isFinite(metrics.faceLuma) && metrics.faceLuma >= briMin + 18 && metrics.dark < 0.55;
    if (effectiveBrightness < briMin || (!cheeksWellLit && metrics.dark >= clipMax)) {
        const severe = effectiveBrightness < limits.severeBrightnessMin || (!cheeksWellLit && metrics.dark >= limits.severeClipFraction);
        return fail('INSUFFICIENT_LIGHTING', captureMessages.improveLighting, severe ? 'invalid' : 'adjust');
    }
    if (metrics.brightness > briMax || metrics.bright >= clipMax) {
        const severe = metrics.brightness > limits.severeBrightnessMax || metrics.bright >= limits.severeClipFraction;
        return fail('OVEREXPOSED_IMAGE', captureMessages.improveLighting, severe ? 'invalid' : 'adjust');
    }
    if (!(metrics.contrast >= contrastMin)) {
        const severe = metrics.contrast < limits.severeContrast;
        return fail('LOW_CONTRAST', captureMessages.improveLighting, severe ? 'invalid' : 'adjust');
    }
    metrics.lit = true;

    const holdSharp = Boolean(holdState?.sharp);
    const focusMin = holdSharp ? Math.max(limits.severeFocus + 2, limits.focus - 4.5) : limits.focus;
    const focusRawMin = holdSharp ? Math.max(limits.severeFocus + 4, limits.focusRaw - 6) : limits.focusRaw;
    if (!(metrics.focus >= focusMin) || !(metrics.focusRaw >= focusRawMin)) {
        const severe = metrics.focus < limits.severeFocus;
        return fail('IMAGE_TOO_BLURRY', captureMessages.blurry, severe ? 'invalid' : 'adjust');
    }
    metrics.sharp = true;

    if (metrics.minRegionStd < limits.regionStdMin || metrics.maxRegionClip > limits.regionClipMax) {
        metrics.positioned = false;
        return fail('FACE_OBSTRUCTED', captureMessages.obstructed, 'invalid');
    }
    metrics.state = 'valid';
    // Rank only frames that already passed all exposure, focus and visibility checks.
    metrics.quality = metrics.featureDetail - Math.abs(metrics.faceLuma - 130) / 100 - metrics.sideDifference / 160
        - Math.hypot(fullBox.cx - zone.cx, fullBox.cy - zone.cy) - Math.abs(pose.yaw) + confidence
        - metrics.eyeGlare * 2;
    return metrics;
}

// MediaPipe FaceMesh outer face-oval landmarks (forehead #10, chin #152, cheeks #234/#454, temples & jawline).
const FACE_OVAL_CONTOUR = [
    10, 338, 297, 332, 284, 251, 389, 356, 454, 323, 361, 288,
    397, 365, 379, 378, 400, 377, 152, 148, 176, 149, 150, 136,
    172, 58, 132, 93, 234, 127, 162, 21, 54, 103, 67, 109,
];

// Check detailed anatomy, 3D head angles, and full contour oval containment on selected pixels.
export function inspectLandmarks(result, width = 640, height = 640, limits = captureQuality, guide = null) {
    if (result.faceLandmarks?.length > 1) {
        return { code: 'MULTIPLE_FACES', state: 'invalid', message: captureMessages.multipleFaces };
    }
    const points = result.faceLandmarks?.[0], m = result.facialTransformationMatrixes?.[0]?.data;
    const required = [70, 300, 33, 133, 159, 145, 362, 263, 386, 374, 1, 61, 291, 152, 172, 397];
    if (!points || !required.every(i => inFrame(points[i])) || m?.length !== 16 || !m.every(Number.isFinite)) {
        return missingLandmarks;
    }
    const oval = guide || getOvalBounds(width, height);
    const contourTolerance = Number.isFinite(limits?.ovalContourTolerance) ? limits.ovalContourTolerance : 1.02;
    for (const i of FACE_OVAL_CONTOUR) {
        const p = points[i];
        if (!p || !Number.isFinite(p.x) || !Number.isFinite(p.y)) continue;
        if (!inFrame(p) || ellipseDistance(p.x, p.y, oval) > contourTolerance) {
            return { code: 'FACE_OUTSIDE_OVAL', state: 'invalid', message: captureMessages.insideFrame };
        }
    }
    for (const i of required) {
        if (ellipseDistance(points[i].x, points[i].y, oval) > 1.0) {
            return { code: 'FACE_OUTSIDE_OVAL', state: 'invalid', message: captureMessages.insideFrame };
        }
    }
    const angles = {
        yawDeg: degrees(Math.atan2(-m[2], Math.hypot(m[0], m[1]))),
        pitchDeg: degrees(Math.atan2(m[6], m[10])),
        rollDeg: degrees(Math.atan2(m[1], m[0])),
    };
    if (Math.abs(angles.yawDeg) > limits.yaw || Math.abs(angles.pitchDeg) > limits.pitch
        || Math.abs(angles.rollDeg) > limits.roll) {
        return { ...angles, ...straight };
    }
    const eyelidsClosed = points[159].y >= points[145].y || points[386].y >= points[374].y;
    if ((!limits.allowNaturalBlink && eyelidsClosed)
        || points[70].y >= points[145].y || points[300].y >= points[374].y
        || points[152].y <= Math.max(points[61].y, points[291].y, points[1].y)) {
        return missingLandmarks;
    }
    return angles;
}

const HARD_INVALID_CODES = new Set([
    'FACE_NOT_DETECTED',
    'MULTIPLE_FACES',
    'FACE_OUTSIDE_OVAL',
    'FACE_TOO_CLOSE',
    'FACE_OBSTRUCTED',
    'LOW_DETECTION_CONFIDENCE',
    'LANDMARK_DETECTION_FAILED',
]);

/**
 * Debounces brief (<= graceMs) soft "adjust" fluctuations in Position, Light, Focus,
 * and Steady once acquired, while immediately failing hard safety violations (0ms).
 */
export function createQualityHysteresis({ graceMs = 420, livenessMode = false } = {}) {
    const hardStepLimit = livenessMode ? 0.085 : 0.038;
    let wasGateSatisfied = false;
    let dipStartedAt = null;
    let lastGoodPose = null;
    const holdState = { positioned: false, lit: false, sharp: false };

    function clear() {
        wasGateSatisfied = false;
        dipStartedAt = null;
        lastGoodPose = null;
        holdState.positioned = false;
        holdState.lit = false;
        holdState.sharp = false;
    }

    function observe(sample, gateSatisfied, now) {
        const hardFail = !sample
            || sample.state === 'invalid'
            || HARD_INVALID_CODES.has(sample.code);
        if (hardFail) {
            clear();
            return { sample, gateSatisfied: false, isGraceHold: false, holdState: { ...holdState } };
        }

        const step = (lastGoodPose && Number.isFinite(sample.cx) && Number.isFinite(sample.cy))
            ? Math.hypot(sample.cx - lastGoodPose.cx, sample.cy - lastGoodPose.cy)
            : 0;
        if (step > hardStepLimit) {
            clear();
            return { sample, gateSatisfied: false, isGraceHold: false, holdState: { ...holdState } };
        }

        if (gateSatisfied && !sample.message) {
            wasGateSatisfied = true;
            dipStartedAt = null;
            holdState.positioned = true;
            holdState.lit = true;
            holdState.sharp = true;
            if (Number.isFinite(sample.cx) && Number.isFinite(sample.cy)) {
                lastGoodPose = { cx: sample.cx, cy: sample.cy };
            }
            return { sample, gateSatisfied: true, isGraceHold: false, holdState: { ...holdState } };
        }

        if (!wasGateSatisfied) {
            // Track individual acquired checks cleanly for hysteresis deadbands while ramping up.
            holdState.positioned = Boolean(sample.positioned);
            holdState.lit = Boolean(sample.lit);
            holdState.sharp = Boolean(sample.sharp);
            if (!sample.message && Number.isFinite(sample.cx) && Number.isFinite(sample.cy)) {
                lastGoodPose = { cx: sample.cx, cy: sample.cy };
            }
            return { sample, gateSatisfied: false, isGraceHold: false, holdState: { ...holdState } };
        }

        // Gate was previously satisfied and we encountered a soft "adjust" / minor tremor dip.
        if (dipStartedAt === null) dipStartedAt = now;
        if ((now - dipStartedAt) <= graceMs) {
            return {
                sample: {
                    ...sample,
                    positioned: true,
                    lit: true,
                    sharp: true,
                    state: 'valid',
                    isGraceHold: true,
                },
                gateSatisfied: true,
                isGraceHold: true,
                holdState: { ...holdState },
            };
        }

        clear();
        return { sample, gateSatisfied: false, isGraceHold: false, holdState: { ...holdState } };
    }

    return {
        observe,
        clear,
        get holdState() { return { ...holdState }; },
    };
}

export function buildAdaptiveCaption(sample, {
    livenessMode = false,
    lowLightBoost = 0,
    cameraProfile = null,
    elapsedMs = 1000,
    allowWarmup = true,
    correctingLight = false,
} = {}) {
    const code = sample?.code || null;
    // Give exposure and screen light a moment to work before asking the user to move.
    if (correctingLight && isLightIssue(code)) {
        return {
            message: 'Adjusting to your lighting…',
            direction: 'Adjusting to your lighting…',
            state: 'adjust',
            isWarmup: elapsedMs < 650,
        };
    }
    if (allowWarmup && elapsedMs >= 0 && elapsedMs < 650
        && ['INSUFFICIENT_LIGHTING', 'OVEREXPOSED_IMAGE', 'LOW_CONTRAST', 'IMAGE_TOO_BLURRY'].includes(code)) {
        return {
            message: 'Adjusting to your camera…',
            direction: 'Hold steady while camera focus and lighting settle.',
            state: 'adjust',
            isWarmup: true,
        };
    }
    if (code === 'IMAGE_TOO_BLURRY' && cameraProfile?.fixedFocus && Number(sample?.width) > 0.52) {
        return {
            message: sample.message,
            direction: 'Fixed-focus camera — hold steady slightly farther back for a clearer image.',
            state: sample.state || 'adjust',
            isWarmup: false,
        };
    }
    if (code === 'IMAGE_TOO_BLURRY' && cameraProfile?.opticsTier === 'soft') {
        return {
            message: sample.message,
            direction: 'Hold your device steady so the camera can capture a clear frame.',
            state: sample.state || 'adjust',
            isWarmup: false,
        };
    }
    if ((code === 'INSUFFICIENT_LIGHTING' || code === 'LOW_CONTRAST') && Number(lowLightBoost) >= 0.15) {
        return {
            message: sample.message,
            direction: 'Low light detected — hold steady while screen fill light adjusts.',
            state: sample.state || 'adjust',
            isWarmup: false,
        };
    }
    const defaultSteady = livenessMode
        ? 'Hold steady and blink naturally.'
        : captureMessages.holdStill;
    if (!sample?.message) {
        if (cameraProfile?.speedTier === 'slow') {
            return {
                message: defaultSteady,
                direction: livenessMode
                    ? 'Low frame rate detected — keep steady and blink naturally.'
                    : 'Low frame rate detected — hold steady a moment longer.',
                state: 'adjust',
                isWarmup: false,
            };
        }
        return {
            message: defaultSteady,
            direction: defaultSteady,
            state: 'adjust',
            isWarmup: false,
        };
    }
    return {
        message: sample.message,
        direction: sample.message,
        state: sample.state || 'invalid',
        isWarmup: false,
    };
}

// Strict consecutive-frame stability gate: any failing frame or excessive movement immediately clears progress.
/**
 * Some places never let a person hold still, such as a moving bus or a shaky hand. After a few
 * seconds without a steady moment, allow more movement. Blur is still refused, and the server's own
 * limit on movement between samples (.16) stays well above this.
 */
export function easeMovement(limits, strugglingMs) {
    const ease = 1 + .5 * Math.max(0, Math.min(1, (strugglingMs - 4000) / 4000));
    if (!(ease > 1)) return limits;
    return Object.freeze({ ...limits, maxDrift: limits.maxDrift * ease, maxSizeChange: limits.maxSizeChange * ease,
        maxFrameStep: limits.maxFrameStep * ease, maxFrameSizeStep: limits.maxFrameSizeStep * ease });
}

// One dark or soft sample refuses a whole scan, and the first one was often taken while the camera
// was still adjusting. Wait for the picture to settle too, but never for long.
export const settleRules = Object.freeze({ maxLightChange: .08, minFocusShare: .5, maxMs: 1500 });

function pictureSettled(history) {
    const latest = history[history.length - 1];
    const light = history.map(item => item.light).filter(Number.isFinite);
    const focus = history.map(item => item.focus).filter(Number.isFinite);
    const lightest = Math.max(...light), sharpest = Math.max(...focus);
    return !(light.length > 1 && (lightest - Math.min(...light)) / lightest > settleRules.maxLightChange)
        && !(focus.length > 1 && latest.focus < sharpest * settleRules.minFocusShare);
}

export function createStabilityWindow(limits = captureQuality) {
    const history = [];
    let settlingSince = null;
    const clear = () => { history.length = 0; settlingSince = null; };
    function observe(sample, time, activeLimits = limits) {
        const eff = activeLimits || limits;
        if (!sample || sample.message) {
            clear();
            return { good: 0, span: 0, moving: false, progress: 0, ready: false, sampleReady: false };
        }
        let moving = false;
        const prev = history.length ? history[history.length - 1] : null;
        const anchor = history.length ? history[0] : null;
        if (prev && (Math.hypot(sample.cx - prev.cx, sample.cy - prev.cy) > eff.maxFrameStep
            || Math.abs(sample.width / prev.width - 1) > eff.maxFrameSizeStep)) {
            moving = true;
            clear();
        } else if (anchor && (Math.hypot(sample.cx - anchor.cx, sample.cy - anchor.cy) > eff.maxDrift
            || Math.abs(sample.width / anchor.width - 1) > eff.maxSizeChange)) {
            moving = true;
            clear();
        }
        history.push({ cx: sample.cx, cy: sample.cy, width: sample.width, light: sample.faceLuma, focus: sample.focus, time });
        // Keep enough history to cover the steady time, or quick looks could never reach it.
        while (history.length > eff.window && time - history[1].time >= eff.steadyMs) history.shift();
        const good = history.length;
        const span = good > 1 ? time - history[0].time : 0;
        const sampleReady = !moving && good >= eff.sampleStreak;
        const steady = !moving && good >= eff.required && span >= eff.steadyMs;
        if (steady) settlingSince ??= time;
        const ready = steady && (pictureSettled(history) || time - settlingSince >= settleRules.maxMs);
        return {
            good,
            span,
            moving,
            progress: Math.min(1, good / eff.required),
            ready,
            sampleReady,
        };
    }
    return { observe, clear };
}
