// Guided left and right head turns for sign-ins on an unrecognized device.
// The browser only helps the person make the turn. The server measures it again and decides.

// The same five points as the server's detector: right eye, left eye, nose tip, mouth corners.
const pairs = [[33, 133], [263, 362], [1, 1], [61, 61], [291, 291]];
export const turnRules = { reach: .40, limit: .75, front: .10, settle: .16, turnMs: 12000, recenterFor: .15 };

export function turnPoints(result, width, height) {
    if (result?.faceLandmarks?.length !== 1) return null;
    const marks = result.faceLandmarks[0];
    const points = pairs.map(([a, b]) => marks[a] && marks[b]
        ? { x: (marks[a].x + marks[b].x) / 2 * width, y: (marks[a].y + marks[b].y) / 2 * height } : null);
    return points.every(p => p && Number.isFinite(p.x) && Number.isFinite(p.y)) ? points : null;
}

export function frontOffset([a, b, nose]) {
    const dx = b.x - a.x, dy = b.y - a.y;
    return ((nose.x - (a.x + b.x) / 2) * dx + (nose.y - (a.y + b.y) / 2) * dy) / (dx * dx + dy * dy);
}

// Least-squares fit of one output coordinate: value = p*x + q*y + r over the eyes and mouth corners.
function fitPlane(front, values) {
    const n = 4;
    const mean = list => list.reduce((sum, v) => sum + v, 0) / n;
    const flat = [front[0], front[1], front[3], front[4]];
    const mx = mean(flat.map(p => p.x)), my = mean(flat.map(p => p.y)), mv = mean(values);
    let xx = 0, xy = 0, yy = 0, xv = 0, yv = 0;
    flat.forEach((p, i) => {
        const x = p.x - mx, y = p.y - my, v = values[i] - mv;
        xx += x * x; xy += x * y; yy += y * y; xv += x * v; yv += y * v;
    });
    const det = xx * yy - xy * xy;
    if (!(Math.abs(det) > 1e-6)) return null;
    const p = (xv * yy - yv * xy) / det, q = (yv * xx - xv * xy) / det;
    return point => mv + p * (point.x - mx) + q * (point.y - my);
}

/** Sideways nose movement in eye distances. Positive is the person's own left. */
export function noseShift(front, turned) {
    const plane = [turned[0], turned[1], turned[3], turned[4]];
    const fitX = fitPlane(front, plane.map(p => p.x)), fitY = fitPlane(front, plane.map(p => p.y));
    if (!fitX || !fitY) return NaN;
    const dx = turned[1].x - turned[0].x, dy = turned[1].y - turned[0].y;
    return ((turned[2].x - fitX(front[2])) * dx + (turned[2].y - fitY(front[2])) * dy) / (dx * dx + dy * dy);
}

/** Decides from one picture at a time what to say and when to keep the picture. */
export function createTurnTracker(turns, rules = turnRules) {
    let front = null, step = 0, centered = true, previous = null, held = 0;
    const next = () => ({ side: turns[step], done: step >= turns.length });
    return {
        next,
        observe(points) {
            // The face is often lost for a moment while the head moves. That does not restart the turn.
            if (!points) {
                if (!front) held = 0;
                return front && centered
                    ? { keep: false, side: turns[step], state: 'invalid', message: `Turn slowly to the ${turns[step]}, not too far.` }
                    : { keep: false, state: 'invalid', message: front ? 'Look straight ahead again.' : 'Keep your face in the picture.' };
            }
            if (!front) {
                const steady = Math.abs(frontOffset(points)) <= rules.front;
                held = steady ? held + 1 : 0;
                if (held < 2) return { keep: false, state: 'adjust', message: 'Look straight at the camera.' };
                front = points;
                held = 0;
                return { keep: true, state: 'valid', message: 'Look straight at the camera.' };
            }
            const shift = noseShift(front, points), side = turns[step];
            if (!Number.isFinite(shift)) return { keep: false, state: 'invalid', message: 'Keep your face in the picture.' };
            if (!centered) {
                if (Math.abs(shift) > rules.recenterFor) return { keep: false, side: null, state: 'adjust', message: 'Look straight ahead again.' };
                centered = true;
            }
            const toward = side === 'left' ? shift : -shift;
            const message = `Turn your head to the ${side}.`;
            const change = previous === null ? Infinity : Math.abs(toward - previous);
            previous = toward;
            if (toward < rules.reach) {
                held = 0;
                return { keep: false, side, state: 'adjust', message: toward < -rules.reach ? `Other way. Turn to the ${side}.` : message };
            }
            if (toward > rules.limit) { held = 0; return { keep: false, side, state: 'adjust', message: 'Too far. Turn back a little.' }; }
            held++;
            // A picture taken mid-turn is blurry, so wait for the head to slow down, but not for long.
            if (change > rules.settle && held < 4) return { keep: false, side, state: 'valid', message: 'Good. Hold it there.' };
            step++;
            centered = false;
            previous = null;
            held = 0;
            return { keep: true, side, state: 'valid', message: 'Good. Hold it there.' };
        },
    };
}

export function isMirroredPreview(video) {
    return typeof getComputedStyle === 'function' && /^matrix(3d)?\(\s*-/.test(getComputedStyle(video).transform || '');
}

/** A large arrow on the side of the preview the person should turn to. */
export function createTurnArrow(video, mirrored) {
    const arrow = document.createElement('div');
    arrow.setAttribute('aria-hidden', 'true');
    Object.assign(arrow.style, {
        position: 'absolute', top: '50%', zIndex: '6', width: '56px', height: '56px', marginTop: '-28px',
        borderRadius: '50%', background: 'rgba(12,10,12,.78)', color: '#fff', display: 'none',
        alignItems: 'center', justifyContent: 'center', pointerEvents: 'none',
    });
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '32');
    svg.setAttribute('height', '32');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', 'M20 12H5M11 5l-7 7 7 7');
    path.setAttribute('fill', 'none');
    path.setAttribute('stroke', 'currentColor');
    path.setAttribute('stroke-width', '2.6');
    path.setAttribute('stroke-linecap', 'round');
    path.setAttribute('stroke-linejoin', 'round');
    svg.append(path);
    arrow.append(svg);
    video.parentElement?.append(arrow);
    return {
        point(side) {
            arrow.style.display = side ? 'flex' : 'none';
            if (!side) return;
            const onLeft = (side === 'left') === mirrored;
            arrow.style.left = onLeft ? '10px' : 'auto';
            arrow.style.right = onLeft ? 'auto' : '10px';
            svg.style.transform = onLeft ? '' : 'scaleX(-1)';
        },
        dispose() { arrow.remove(); },
    };
}
