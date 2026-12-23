// Rounded corner brackets drawn around the detected face. They only show where the face was
// found and what the capture gate decided. They never take part in that decision.

// Room around the measured head, so the frame stays off the skin. The detector's box
// ends low on the forehead, so the frame also sits slightly higher.
const margin = { x: 1.14, y: 1.2, lift: .12 };
// The frame sits a little wider until the face is ready, then closes in.
const relaxed = 1.07;
const lostMs = 350;
const easeMs = 80;

/**
 * Where to draw the outline, in fractions of the camera frame, with the head tilt in radians.
 * `bounds` is the full head box (forehead to chin). `eyes` are the first two detector keypoints.
 */
export function measureOutline(bounds, eyes, width, height) {
    if (!bounds || ![bounds.cx, bounds.cy, bounds.rx, bounds.ry].every(Number.isFinite) || !(bounds.rx > 0) || !(bounds.ry > 0)) return null;
    let tilt = 0;
    const [a, b] = Array.isArray(eyes) ? eyes : [];
    if (a && b && [a.x, a.y, b.x, b.y].every(Number.isFinite)) {
        const [left, right] = a.x <= b.x ? [a, b] : [b, a];
        tilt = Math.atan2((right.y - left.y) * height, (right.x - left.x) * width);
        // Steeper than this is a bad eye reading, not a head tilt.
        if (Math.abs(tilt) > .7) tilt = 0;
    }
    return { cx: bounds.cx, cy: bounds.cy - bounds.ry * margin.lift, rx: bounds.rx * margin.x, ry: bounds.ry * margin.y, tilt };
}

// Position on the page, in pixels. The camera image is fitted inside the video element.
export function placeOutline(face, view, mirrored) {
    const scale = Math.min(view.clientWidth / view.videoWidth, view.clientHeight / view.videoHeight);
    const w = view.videoWidth * scale, h = view.videoHeight * scale;
    if (!Number.isFinite(w) || !Number.isFinite(h) || w <= 0 || h <= 0) return null;
    return {
        x: (view.offsetLeft || 0) + view.clientWidth / 2 + (face.cx - .5) * w * (mirrored ? -1 : 1),
        y: (view.offsetTop || 0) + view.clientHeight / 2 + (face.cy - .5) * h,
        rx: face.rx * w, ry: face.ry * h, tilt: mirrored ? -face.tilt : face.tilt,
    };
}

/**
 * Four rounded corners around the head, turned with it. `closed` (0 to 1) grows the arms
 * along the sides until they meet, so the finished frame shows a finished scan.
 */
export function bracketPath({ x, y, rx, ry, tilt }, closed = 0) {
    const cos = Math.cos(tilt), sin = Math.sin(tilt);
    const at = (u, v) => (x + u * cos - v * sin).toFixed(1) + ' ' + (y + u * sin + v * cos).toFixed(1);
    const corner = rx * .42;
    const done = Math.max(0, Math.min(1, closed));
    const armX = (rx - corner) * (.16 + .84 * done), armY = (ry - corner) * (.16 + .84 * done);
    return [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([h, v]) => 'M' + at(h * rx, v * (ry - corner - armY))
        + 'L' + at(h * rx, v * (ry - corner)) + 'Q' + at(h * rx, v * ry) + ' ' + at(h * (rx - corner), v * ry)
        + 'L' + at(h * (rx - corner - armX), v * ry)).join('');
}

export function createFaceOutline(video, mirrored) {
    const box = video.parentElement;
    const make = (name, className) => {
        const el = document.createElementNS('http://www.w3.org/2000/svg', name);
        el.setAttribute('class', className);
        return el;
    };
    const svg = make('svg', 'face-outline');
    svg.setAttribute('aria-hidden', 'true');
    const paths = ['face-outline-shade', 'face-outline-line'].map(name => make('path', name));
    svg.append(...paths);
    svg.dataset.state = 'invalid';
    box.append(svg);

    let face = null, shown = null, frame = 0, last = 0, seenAt = -Infinity, ready = false, closed = 0;
    // Glide between detections, which arrive far less often than screen frames.
    const draw = now => {
        frame = 0;
        const target = face && placeOutline(face, video, mirrored);
        if (!target) return;
        const room = ready ? 1 : relaxed;
        Object.assign(target, { rx: target.rx * room, ry: target.ry * room, closed });
        const step = shown ? 1 - Math.exp(-Math.min(100, Math.max(0, now - last)) / easeMs) : 1;
        last = now;
        let left = 0;
        const next = {};
        for (const key of ['x', 'y', 'rx', 'ry', 'tilt', 'closed']) {
            const from = shown ? shown[key] : target[key];
            next[key] = from + (target[key] - from) * step;
            left = Math.max(left, Math.abs(target[key] - next[key]) * (key === 'tilt' || key === 'closed' ? target.ry : 1));
        }
        shown = next;
        const d = bracketPath(shown, shown.closed);
        for (const path of paths) path.setAttribute('d', d);
        if (left > .2) frame = requestAnimationFrame(draw);
    };
    const redraw = () => {
        if (!face || frame) return;
        last = performance.now();
        frame = requestAnimationFrame(draw);
    };
    function track(next, now = performance.now()) {
        if (next) {
            // A face that was gone appears in place instead of sliding in from its old position.
            if (svg.dataset.visible !== '1') shown = null;
            face = next;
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
        face = null;
        svg.remove();
    }
    return { track, show, redraw, dispose };
}
