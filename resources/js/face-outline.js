// A line drawn around the edge of the detected face. It only shows where the face was found and
// what the capture gate decided. It never takes part in that decision.

// Room around the detector's box, which ends low on the forehead. Only used without face points.
const margin = { x: 1.06, y: 1.12, lift: .06 };
// Room around the traced face, so the line stays off the skin. The points end below the hairline.
const traced = { x: 1.06, y: 1.08, lift: .04 };
// The line sits a little wider until the face is ready, then closes in.
const relaxed = 1.03;
// A fast turn often hides the face for a moment. Wait it out instead of blinking.
const lostMs = 500;
const glideMs = 18;
const settleMs = 150;
const reshapeMs = 60;
// The line arrives slightly large and closes in, so the eye catches where the face was found.
const arriving = 1.12;
// The shape is stored as distances from the middle of the face in this many directions, clockwise
// from the right, as a share of its half width and half height. Must be a multiple of 4.
const spokes = 32;
const directions = Array.from({ length: spokes }, (_, i) => {
    const angle = i / spokes * Math.PI * 2;
    return [Math.cos(angle), Math.sin(angle)];
});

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
            } else if (now < time && time - now < 1000) {
                // A slow check of an older frame. A newer one has been seen already.
                return;
            } else {
                // The same frame can be read twice. That corrects the position but says nothing about speed.
                const fresh = now > time;
                const dt = fresh ? Math.max(12, Math.min(250, now - time)) : 0, next = {};
                for (const key of tracked) {
                    const guess = at[key] + speed[key] * dt, miss = face[key] - guess;
                    const real = Math.min(1, Math.abs(miss) / unit(key) / chaseAt) ** 1.6;
                    next[key] = guess + miss * (rest + (chase - rest) * real);
                    if (fresh) speed[key] = speed[key] * .8 + miss / dt * real * learn * Math.max(1, Math.min(3, dt / 33));
                }
                at = { ...next, shape: face.shape };
            }
            time = now;
        },
        where(now) {
            if (!at) return null;
            const ahead = Math.max(0, Math.min(maxAheadMs, now - time));
            return { ...Object.fromEntries(tracked.map(key => [key, at[key] + speed[key] * ahead])), shape: at.shape };
        },
        // True while the estimate itself is still moving, by more than 2% of the face per second.
        moving: now => Boolean(at) && now - time < maxAheadMs
            && tracked.some(key => Math.abs(speed[key]) * 1000 > unit(key) * .02),
        reset() { at = null; },
    };
}

/** A plain head shape for when only the detector's box is known: rounded, with a narrower chin. */
export function headShape(turn = 0) {
    return directions.map(([c, s]) => {
        const round = (Math.abs(c) ** 2.3 + Math.abs(s) ** 2.3) ** (-1 / 2.3);
        return round * (1 - (s > 0 ? .24 * s * Math.abs(c) : 0)) * (1 - .06 * turn * turn * Math.abs(c));
    });
}

// Outer points only, in order. A turned nose or cheekbone is then part of the edge.
function convexHull(points) {
    const sorted = [...points].sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const half = list => {
        const chain = [];
        for (const p of list) {
            while (chain.length > 1) {
                const [ax, ay] = chain[chain.length - 2], [bx, by] = chain[chain.length - 1];
                if ((bx - ax) * (p[1] - ay) - (by - ay) * (p[0] - ax) > 0) break;
                chain.pop();
            }
            chain.push(p);
        }
        return chain.slice(0, -1);
    };
    return [...half(sorted), ...half(sorted.reverse())];
}

/**
 * Follows the real edge of the face, from the detailed face points (fractions of the picture).
 * Works at any head tilt and through turns. Null when there is not exactly one face.
 */
export function traceOutline(result, width, height) {
    const marks = result?.faceLandmarks?.length === 1 ? result.faceLandmarks[0] : null;
    const top = marks?.[10], chin = marks?.[152];
    if (!top || !chin || !marks.every(p => Number.isFinite(p.x) && Number.isFinite(p.y))) return null;
    const dx = (chin.x - top.x) * width, dy = (chin.y - top.y) * height;
    if (!(Math.hypot(dx, dy) > 1)) return null;
    const tilt = Math.atan2(-dx, dy), cos = Math.cos(tilt), sin = Math.sin(tilt);
    // Straighten the head first, then measure it.
    const hull = convexHull(marks.map(p => {
        const x = p.x * width, y = p.y * height;
        return [x * cos + y * sin, y * cos - x * sin];
    }));
    const us = hull.map(p => p[0]), vs = hull.map(p => p[1]);
    const left = Math.min(...us), right = Math.max(...us), high = Math.min(...vs), low = Math.max(...vs);
    const u = (left + right) / 2, v = (high + low) / 2, rx = (right - left) / 2, ry = (low - high) / 2;
    if (!(rx > 0) || !(ry > 0)) return null;
    const edge = hull.map(p => [(p[0] - u) / rx, (p[1] - v) / ry]);
    const reach = directions.map(([c, s]) => {
        let far = 0;
        edge.forEach(([ax, ay], i) => {
            const [bx, by] = edge[(i + 1) % edge.length], ex = bx - ax, ey = by - ay, det = ex * s - ey * c;
            if (Math.abs(det) < 1e-9) return;
            const along = (ay * c - ax * s) / det;
            if (along >= -1e-6 && along <= 1 + 1e-6) far = Math.max(far, (ex * ay - ey * ax) / det);
        });
        return far;
    });
    if (!reach.every(r => r > .3 && r < 2)) return null;
    // Round off the corners between single points.
    const shape = reach.map((r, i) => (reach.at(i - 1) + 2 * r + reach[(i + 1) % spokes]) / 4);
    const lifted = v - ry * traced.lift;
    return {
        cx: (u * cos - lifted * sin) / width, cy: (u * sin + lifted * cos) / height,
        rx: rx * traced.x / width, ry: ry * traced.y / height, tilt, turn: 0, shape,
    };
}

/**
 * Where to draw the line, in fractions of the camera picture, with the head tilt in radians.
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
    return { cx: bounds.cx, cy: bounds.cy - bounds.ry * margin.lift, rx: bounds.rx * margin.x, ry: bounds.ry * margin.y, tilt, turn, shape: headShape(turn) };
}

// Position on the page, in pixels. The camera image is fitted inside the video element.
export function placeOutline(face, view, mirrored) {
    const scale = Math.min(view.clientWidth / view.videoWidth, view.clientHeight / view.videoHeight);
    const w = view.videoWidth * scale, h = view.videoHeight * scale;
    if (!Number.isFinite(w) || !Number.isFinite(h) || w <= 0 || h <= 0) return null;
    const shape = face.shape || headShape(face.turn);
    return {
        x: (view.offsetLeft || 0) + view.clientWidth / 2 + (face.cx - .5) * w * (mirrored ? -1 : 1),
        y: (view.offsetTop || 0) + view.clientHeight / 2 + (face.cy - .5) * h,
        rx: face.rx * w, ry: face.ry * h, tilt: mirrored ? -face.tilt : face.tilt,
        // Swap left and right for a mirrored picture.
        shape: mirrored ? shape.map((_, i) => shape[(spokes + spokes / 2 - i) % spokes]) : shape,
    };
}

/** One smooth closed line around the face. */
export function outlinePath({ x, y, rx, ry, tilt, shape }) {
    const cos = Math.cos(tilt), sin = Math.sin(tilt);
    const points = directions.map(([c, s], i) => {
        const u = c * shape[i] * rx, v = s * shape[i] * ry;
        return [x + u * cos - v * sin, y + u * sin + v * cos];
    });
    const at = i => points[(i + spokes) % spokes], text = p => p[0].toFixed(1) + ' ' + p[1].toFixed(1);
    return 'M' + text(points[0]) + points.map((p, i) => {
        const before = at(i - 1), next = at(i + 1), after = at(i + 2);
        return 'C' + [[p[0] + (next[0] - before[0]) / 6, p[1] + (next[1] - before[1]) / 6],
            [next[0] - (after[0] - p[0]) / 6, next[1] - (after[1] - p[1]) / 6], next].map(text).join(' ');
    }).join('') + 'Z';
}

/**
 * Dashes for a line whose length counts as 100: four arcs, over the temples and along the jaw,
 * that grow with `closed` (0 to 1) until they meet.
 */
export function outlineDashes(closed = 0) {
    const arc = 13 + 12 * Math.max(0, Math.min(1, closed));
    return arc >= 25 ? { array: 'none', offset: '0' }
        : { array: arc.toFixed(2) + ' ' + (25 - arc).toFixed(2), offset: (arc / 2 - 12.5).toFixed(2) };
}

// Older WebViews cannot hide the page's own oval, so they keep it instead of the outline.
export function canShowOutline() {
    return typeof CSS !== 'undefined' && Boolean(CSS.supports?.('translate', '1px 1px'));
}

/**
 * Moves a traced face to where the detector sees it now. `from` and `to` are the detector's points
 * (eyes, nose, mouth) at both moments. Finds the shift, turn and size change that fit them best.
 */
export function carryOutline(face, from, to, width, height) {
    const pairs = [0, 1, 2, 3].map(i => [from?.[i], to?.[i]]);
    if (!pairs.every(pair => pair.every(p => p && Number.isFinite(p.x) && Number.isFinite(p.y)))) return null;
    const mean = (side, key) => pairs.reduce((sum, pair) => sum + pair[side][key], 0) / 4;
    const ax = mean(0, 'x') * width, ay = mean(0, 'y') * height, bx = mean(1, 'x') * width, by = mean(1, 'y') * height;
    let along = 0, across = 0, size = 0;
    for (const [a, b] of pairs) {
        const px = a.x * width - ax, py = a.y * height - ay, qx = b.x * width - bx, qy = b.y * height - by;
        along += px * qx + py * qy;
        across += px * qy - py * qx;
        size += px * px + py * py;
    }
    if (!(size > 1)) return null;
    const p = along / size, q = across / size, scale = Math.hypot(p, q);
    // More than this between two looks is a bad reading, not a movement.
    if (!(scale > .6 && scale < 1.6)) return null;
    const x = face.cx * width - ax, y = face.cy * height - ay;
    return {
        ...face, cx: (bx + p * x - q * y) / width, cy: (by + q * x + p * y) / height,
        rx: face.rx * scale, ry: face.ry * scale, tilt: face.tilt + Math.atan2(q, p),
    };
}

/**
 * Keeps the outline on the face between the slower quality checks. It runs the face detector on a
 * small copy of the picture, about 30 times a second, and only moves the outline: nothing it finds
 * reaches the checks. It stops by itself on a device where a look takes too long.
 *
 * `trace` finds the edge of the face. It is slower, so it runs a few times a second and the
 * detector carries its line along in between. Without it, `measure` gives a plain head shape.
 */
export function createOutlineSampler({ video, outline, detect, measure, trace, wait, tooSlowMs = 28, stepMs = 33, traceTooSlowMs = 110, askTooSlowMs = 700, patientMs = 150 }) {
    const view = document.createElement('canvas');
    const ctx = view.getContext('2d');
    let cost = 8, looks = 0, off = !outline || !ctx, slow = false, lastTime = -1;
    let tracing = Boolean(trace), traceCost = 0, traces = 0, triedAt = -Infinity, anchor = null, asking = false;

    // An answer from beside the page may take longer: it does not hold anything up.
    const traced = (edge, took, limit = traceTooSlowMs) => {
        // The first trace includes one-time setup.
        if (edge && traces++) traceCost += (took - traceCost) * (traces > 2 ? .3 : 1);
        if (traceCost > limit) tracing = false;
    };
    const keep = (edge, face, width, height, now) => {
        anchor = { edge, points: face.keypoints, at: now, turn: measure(face, width, height)?.turn || 0 };
    };
    // Returns how long tracing took.
    function follow(found, image, width, height, now) {
        const [face] = found, started = performance.now();
        // While samples are taken the last line is moved along instead of traced again, so the scan stays fast.
        const resting = outline.ready && anchor;
        if (tracing && !asking && !resting && (now < triedAt || now - triedAt >= Math.max(200, traceCost * 6))) {
            triedAt = now;
            let edge = null;
            try { edge = trace(image, width, height); } catch (_) { tracing = false; }
            if (typeof edge?.then === 'function') {
                // Traced beside the page. The detector has already moved on, and carries the edge along.
                asking = true;
                const { width: w, height: h } = image;
                edge.then(found => {
                    if (found && !off) keep(found, face, w, h, now);
                    traced(found, performance.now() - started, askTooSlowMs);
                }, () => { tracing = false; }).finally(() => { asking = false; });
            } else {
                if (edge) keep(edge, face, image.width, image.height, now);
                traced(edge, performance.now() - started);
            }
        }
        const plain = measure(face, width, height);
        // The detector's points keep an older line in place far better than a plain head shape would,
        // until the head turns: then its edge is a different one.
        const age = anchor ? Math.abs(now - anchor.at) : Infinity;
        const turned = anchor && Math.abs((plain?.turn || 0) - anchor.turn) > .15;
        const carried = age < 700 || ((resting || age < 3000) && !turned)
            ? carryOutline(anchor.edge, anchor.points, face.keypoints, width, height) : null;
        outline.track(carried || plain, now);
        return performance.now() - started;
    }
    // `patient`: the scan is waiting anyway, so a slow look does not hold it up.
    function look(patient = false) {
        if (off || (slow && !(patient && cost < patientMs)) || video.readyState < 2 || video.currentTime === lastTime) return;
        lastTime = video.currentTime;
        const { videoWidth: w, videoHeight: h } = video, shot = video.currentTime * 1000, scale = 320 / Math.max(w, h);
        if (!(scale > 0) || !Number.isFinite(scale)) return;
        const width = Math.round(w * scale), height = Math.round(h * scale);
        if (view.width !== width || view.height !== height) { view.width = width; view.height = height; }
        const started = performance.now();
        let extra = 0;
        try {
            ctx.drawImage(video, 0, 0, width, height);
            const found = detect(view);
            // A miss here is not proof that the face left. The full check decides that.
            if (found?.length === 1) extra = follow(found, view, width, height, shot);
        } catch (_) { off = true; return; }
        // The first look includes one-time setup.
        if (looks++) cost += (performance.now() - started - extra - cost) * .2;
        if (!slow && looks > 5 && cost > tooSlowMs) {
            // Keep following the face for as long as possible: give up the finer line first.
            if (tracing) { tracing = false; cost = 8; looks = 0; }
            else slow = true;
        }
    }
    return {
        look: () => look(),
        /** A look only where it is quick, for moments when the scan itself is waiting for camera frames. */
        glance() { if (cost < 15 && !slow) look(); },
        /** Reuses the detailed points of a check, which slow devices cannot look for separately. */
        learn(edge, face, now) {
            if (outline && edge && face) keep(edge, face, video.videoWidth, video.videoHeight, now);
        },
        /** Takes the faces found by a full check of `image`. */
        checked(found, image, now) {
            if (!outline) return;
            if (found.length === 1) follow(found, image, image.width, image.height, now);
            else { anchor = null; outline.track(null, now); }
        },
        /** Waits like `wait(ms)`, and keeps the outline moving meanwhile. */
        async rest(ms, signal) {
            const end = performance.now() + ms;
            for (;;) {
                const left = end - performance.now();
                if (off || slow || left < stepMs + cost) return wait(Math.max(0, left), signal);
                await wait(stepMs - Math.min(cost, stepMs / 2), signal);
                look();
            }
        },
        /** Waits for `job`, and from `after` ms on keeps the outline moving meanwhile. */
        async during(job, signal, after = 0) {
            const started = performance.now();
            let busy = true;
            const settled = job.then(() => { busy = false; }, () => { busy = false; });
            while (busy) {
                // Leaves the page as much time as the looks take.
                await Promise.race([settled, wait(Math.max(stepMs / 2, Math.min(cost, stepMs * 2)), signal)]);
                if (busy && performance.now() - started >= after) look(true);
            }
            return job;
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
    for (const path of paths) path.setAttribute('pathLength', '100');
    svg.append(...paths);
    svg.dataset.state = 'invalid';
    stage.append(svg);

    const still = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
    const follower = createFaceFollower();
    let shown = null, frame = 0, last = 0, seenAt = -Infinity, ready = false, closed = 0;
    const draw = now => {
        frame = 0;
        // Aim at the frame on screen, not at the present: the picture itself lags behind the clock.
        const face = follower.where(video.currentTime * 1000);
        const target = face && placeOutline(face, video, mirrored);
        if (!target) return;
        const dt = Math.min(100, Math.max(0, now - last));
        last = now;
        target.room = ready ? 1 : relaxed;
        target.closed = closed;
        shown ||= { ...target, room: still ? target.room : arriving, closed: 0 };
        const size = target.ry, next = {};
        const glide = 1 - Math.exp(-dt / glideMs), settle = 1 - Math.exp(-dt / settleMs);
        const reshape = 1 - Math.exp(-dt / reshapeMs);
        let left = 0;
        for (const key of ['x', 'y', 'rx', 'ry', 'tilt', 'room', 'closed']) {
            next[key] = shown[key] + (target[key] - shown[key]) * (key === 'room' || key === 'closed' ? settle : glide);
            left = Math.max(left, Math.abs(target[key] - next[key]) * (['x', 'y', 'rx', 'ry'].includes(key) ? 1 : size));
        }
        next.shape = shown.shape.map((r, i) => {
            const mixed = r + (target.shape[i] - r) * reshape;
            left = Math.max(left, Math.abs(target.shape[i] - mixed) * size);
            return mixed;
        });
        shown = next;
        const box = { ...shown, rx: shown.rx * shown.room, ry: shown.ry * shown.room };
        const d = outlinePath(box), dashes = outlineDashes(shown.closed);
        paths.forEach((path, i) => {
            path.setAttribute('d', d);
            // The first path is the faint full line.
            if (!i) return;
            path.setAttribute('stroke-dasharray', dashes.array);
            path.setAttribute('stroke-dashoffset', dashes.offset);
        });
        // Lines keep their weight on a small far face and on a large near one.
        svg.style.setProperty('--face-outline-width', Math.max(2.5, Math.min(4.5, box.rx * .045)).toFixed(2) + 'px');
        if (left > .2 || follower.moving(video.currentTime * 1000)) frame = requestAnimationFrame(draw);
    };
    const redraw = () => {
        if (frame || svg.dataset.visible !== '1') return;
        last = performance.now();
        frame = requestAnimationFrame(draw);
    };
    /** `now` is the video time of the picture the face was found in, in milliseconds. */
    function track(next, now = video.currentTime * 1000) {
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
    return { track, show, redraw, dispose, get ready() { return ready; } };
}
