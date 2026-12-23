// Rounded corner brackets drawn around the detected face. They only show where the face was
// found and what the capture gate decided. They never take part in that decision.

// Room around the measured head, so the frame stays off the skin. The detector's box
// ends low on the forehead, so the frame also sits slightly higher.
const margin = { x: 1.14, y: 1.2, lift: .12 };
// The frame sits a little wider until the face is ready, then closes in.
const relaxed = 1.07;
// A fast turn often hides the face for a moment. Wait it out instead of blinking.
const lostMs = 500;
const glideMs = 18;
const settleMs = 150;
// The frame arrives slightly large and closes in, so the eye catches where the face was found.
const arriving = 1.2;

const tracked = ['cx', 'cy', 'rx', 'ry', 'tilt', 'turn'];

/**
 * Estimates where the face is between detections, which arrive far less often than screen
 * frames. Small misses are mostly detector noise and barely move it, so the frame rests on a
 * still face. Large misses are real movement: it catches up and learns the speed.
 * Tuned on recorded head turns, see docs/biometric-face-architecture.md.
 */
export function createFaceFollower({ rest = .12, chase = 1, chaseAt = .08, learn = .15, maxAheadMs = 70 } = {}) {
    let at = null, speed = null, time = 0;
    // Miss sizes are compared with the face, so near and far faces behave the same.
    const unit = key => key === 'cx' || key === 'rx' ? at.rx : key === 'cy' || key === 'ry' ? at.ry : 1;
    return {
        see(face, now) {
            if (!at) {
                at = { ...face };
                speed = Object.fromEntries(tracked.map(key => [key, 0]));
            } else {
                const dt = Math.max(1, Math.min(250, now - time)), next = {};
                for (const key of tracked) {
                    const guess = at[key] + speed[key] * dt, miss = face[key] - guess;
                    const real = Math.min(1, Math.abs(miss) / unit(key) / chaseAt) ** 1.6;
                    next[key] = guess + miss * (rest + (chase - rest) * real);
                    speed[key] = speed[key] * .8 + miss / dt * real * learn * Math.max(1, Math.min(3, dt / 33));
                }
                at = next;
            }
            time = now;
        },
        where(now) {
            if (!at) return null;
            const ahead = Math.max(0, Math.min(maxAheadMs, now - time));
            return Object.fromEntries(tracked.map(key => [key, at[key] + speed[key] * ahead]));
        },
        // True while the estimate itself is still moving, by more than 2% of the face per second.
        moving: now => Boolean(at) && now - time < maxAheadMs
            && tracked.some(key => Math.abs(speed[key]) * 1000 > unit(key) * .02),
        reset() { at = null; },
    };
}

/**
 * Where to draw the frame, in fractions of the camera picture, with the head tilt in radians.
 * `bounds` is the full head box (forehead to chin). `points` are the detector keypoints: both
 * eyes, then the nose. `turn` is how far the nose points to the side, from -1 to 1.
 */
export function measureOutline(bounds, points, width, height) {
    if (!bounds || ![bounds.cx, bounds.cy, bounds.rx, bounds.ry].every(Number.isFinite) || !(bounds.rx > 0) || !(bounds.ry > 0)) return null;
    let tilt = 0, turn = 0;
    const [a, b, nose] = Array.isArray(points) ? points : [];
    if (a && b && [a.x, a.y, b.x, b.y].every(Number.isFinite)) {
        const [left, right] = a.x <= b.x ? [a, b] : [b, a];
        const dx = (right.x - left.x) * width, dy = (right.y - left.y) * height;
        tilt = Math.atan2(dy, dx);
        // Steeper than this is a bad eye reading, not a head tilt.
        if (Math.abs(tilt) > .7) tilt = 0;
        else if (nose && Number.isFinite(nose.x) && Number.isFinite(nose.y) && dx > 0) {
            // Nose position along the eye line, from the middle, in eye distances.
            const side = ((nose.x - (left.x + right.x) / 2) * width * dx + (nose.y - (left.y + right.y) / 2) * height * dy)
                / (dx * dx + dy * dy);
            turn = Math.max(-1, Math.min(1, side * 2));
            // Seen from the side the eyes are close together, which exaggerates their slope.
            tilt *= 1 - .8 * turn * turn;
        }
    }
    return { cx: bounds.cx, cy: bounds.cy - bounds.ry * margin.lift, rx: bounds.rx * margin.x, ry: bounds.ry * margin.y, tilt, turn };
}

// Position on the page, in pixels. The camera image is fitted inside the video element.
export function placeOutline(face, view, mirrored) {
    const scale = Math.min(view.clientWidth / view.videoWidth, view.clientHeight / view.videoHeight);
    const w = view.videoWidth * scale, h = view.videoHeight * scale;
    if (!Number.isFinite(w) || !Number.isFinite(h) || w <= 0 || h <= 0) return null;
    const turn = (mirrored ? -1 : 1) * (face.turn || 0);
    return {
        // The detector finds the front of the face. On a turned head the rest of it is behind that.
        x: (view.offsetLeft || 0) + view.clientWidth / 2 + (face.cx - .5) * w * (mirrored ? -1 : 1) - turn * face.rx * w * .16,
        y: (view.offsetTop || 0) + view.clientHeight / 2 + (face.cy - .5) * h,
        rx: face.rx * w, ry: face.ry * h, tilt: mirrored ? -face.tilt : face.tilt,
        turn,
    };
}

/**
 * Four rounded corners around the head. They lean with it. As it turns, the frame gets narrower
 * and the side turned away shorter, like a card held in front of the face. `closed` (0 to 1) grows the arms along the
 * sides until they meet.
 */
export function bracketPath({ x, y, rx, ry, tilt, turn = 0 }, closed = 0) {
    const cos = Math.cos(tilt), sin = Math.sin(tilt);
    const side3d = Math.max(-1, Math.min(1, turn));
    const lean = side3d * .15, narrow = 1 - .06 * side3d * side3d;
    const at = (along, side) => {
        const u = along * narrow, v = side * (1 - lean * along / rx);
        return (x + u * cos - v * sin).toFixed(1) + ' ' + (y + u * sin + v * cos).toFixed(1);
    };
    const corner = rx * .42, bend = corner * .45;
    const done = Math.max(0, Math.min(1, closed));
    const armX = (rx - corner) * (.16 + .84 * done), armY = (ry - corner) * (.16 + .84 * done);
    return [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([h, v]) => 'M' + at(h * rx, v * (ry - corner - armY))
        + 'L' + at(h * rx, v * (ry - corner))
        + 'C' + [at(h * rx, v * (ry - bend)), at(h * (rx - bend), v * ry), at(h * (rx - corner), v * ry)].join(' ')
        + 'L' + at(h * (rx - corner - armX), v * ry)).join('');
}

// Older WebViews cannot hide the page's own oval, so they keep it instead of the outline.
export function canShowOutline() {
    return typeof CSS !== 'undefined' && Boolean(CSS.supports?.('translate', '1px 1px'));
}

/**
 * Keeps the outline on the face between the slower quality checks. It runs the face detector on a
 * small copy of the picture, about 30 times a second, and only moves the outline: nothing it finds
 * reaches the checks. It stops by itself on a device where a look takes too long.
 */
export function createOutlineSampler({ video, outline, detect, measure, wait, tooSlowMs = 28, stepMs = 33 }) {
    const view = document.createElement('canvas');
    const ctx = view.getContext('2d');
    let cost = 8, looks = 0, off = !outline || !ctx, lastTime = -1;
    function look() {
        if (off || video.readyState < 2 || video.currentTime === lastTime) return;
        lastTime = video.currentTime;
        const { videoWidth: w, videoHeight: h } = video, scale = 320 / Math.max(w, h);
        if (!(scale > 0) || !Number.isFinite(scale)) return;
        const width = Math.round(w * scale), height = Math.round(h * scale);
        if (view.width !== width || view.height !== height) { view.width = width; view.height = height; }
        const started = performance.now();
        try {
            ctx.drawImage(video, 0, 0, width, height);
            const found = detect(view);
            // A miss here is not proof that the face left. The full check decides that.
            if (found?.length === 1) outline.track(measure(found[0], width, height), started);
        } catch (_) { off = true; return; }
        // The first look includes one-time setup.
        if (looks++) cost += (performance.now() - started - cost) * .2;
        if (looks > 5 && cost > tooSlowMs) off = true;
    }
    return {
        look,
        /** Waits like `wait(ms)`, and keeps the outline moving meanwhile. */
        async rest(ms, signal) {
            const end = performance.now() + ms;
            for (;;) {
                const left = end - performance.now();
                if (off || left < stepMs + cost) return wait(Math.max(0, left), signal);
                await wait(stepMs - Math.min(cost, stepMs / 2), signal);
                look();
            }
        },
        dispose() { off = true; view.width = 0; },
    };
}

export function createFaceOutline(video, mirrored) {
    const stage = video.parentElement;
    const make = (name, className) => {
        const el = document.createElementNS('http://www.w3.org/2000/svg', name);
        el.setAttribute('class', className);
        return el;
    };
    const svg = make('svg', 'face-outline');
    svg.setAttribute('aria-hidden', 'true');
    const paths = ['face-outline-guide', 'face-outline-shade', 'face-outline-glow', 'face-outline-line'].map(name => make('path', name));
    svg.append(...paths);
    svg.dataset.state = 'invalid';
    stage.append(svg);

    const still = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
    const follower = createFaceFollower();
    let shown = null, frame = 0, last = 0, seenAt = -Infinity, ready = false, closed = 0;
    const draw = now => {
        frame = 0;
        const face = follower.where(now);
        const target = face && placeOutline(face, video, mirrored);
        if (!target) return;
        const dt = Math.min(100, Math.max(0, now - last));
        last = now;
        target.room = ready ? 1 : relaxed;
        target.closed = closed;
        shown ||= { ...target, room: still ? target.room : arriving, closed: 0 };
        const size = target.ry, next = {};
        const glide = 1 - Math.exp(-dt / glideMs), settle = 1 - Math.exp(-dt / settleMs);
        let left = 0;
        for (const key of ['x', 'y', 'rx', 'ry', 'tilt', 'turn', 'room', 'closed']) {
            next[key] = shown[key] + (target[key] - shown[key]) * (key === 'room' || key === 'closed' ? settle : glide);
            left = Math.max(left, Math.abs(target[key] - next[key]) * (['x', 'y', 'rx', 'ry'].includes(key) ? 1 : size));
        }
        shown = next;
        const box = { ...shown, rx: shown.rx * shown.room, ry: shown.ry * shown.room };
        const d = bracketPath(box, shown.closed);
        paths[0].setAttribute('d', bracketPath(box, 1));
        for (const path of paths.slice(1)) path.setAttribute('d', d);
        // Lines keep their weight on a small far face and on a large near one.
        svg.style.setProperty('--face-outline-width', Math.max(2.5, Math.min(4.5, box.rx * .045)).toFixed(2) + 'px');
        if (left > .2 || follower.moving(now)) frame = requestAnimationFrame(draw);
    };
    const redraw = () => {
        if (frame || svg.dataset.visible !== '1') return;
        last = performance.now();
        frame = requestAnimationFrame(draw);
    };
    function track(next, now = performance.now()) {
        if (next) {
            // A face that was gone appears in place instead of sliding in from its old position.
            if (svg.dataset.visible !== '1') {
                shown = null;
                follower.reset();
            }
            follower.see(next, now);
            seenAt = now;
            svg.dataset.visible = '1';
            redraw();
        } else if (now - seenAt >= lostMs) {
            svg.dataset.visible = '0';
        }
    }
    function show(state, progress = 0) {
        svg.dataset.state = state;
        ready = state === 'valid' || state === 'review';
        closed = state === 'valid' && Number.isFinite(progress) ? Math.max(0, Math.min(1, progress)) : 0;
        redraw();
    }
    function dispose() {
        if (frame) cancelAnimationFrame(frame);
        svg.dataset.visible = '0';
        svg.remove();
    }
    return { track, show, redraw, dispose };
}
