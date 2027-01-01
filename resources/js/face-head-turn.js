// Guided left and right head turns for sign-ins on an unrecognized device.
// The browser only helps the person make the turn. The server measures it again and decides.

// The same five points as the server's detector: right eye, left eye, nose tip, mouth corners.
const pairs = [[33, 133], [263, 362], [1, 1], [61, 61], [291, 291]];
export const turnRules = { reach: .40, started: .08, keep: 3, trust: 5, front: .10, turnMs: 12000,
    // Somebody still settling in gets a little more room for the first straight look.
    frontLater: .14, frontLaterMs: 1500,
    // From `nudge` on the page asks for a little more. From `begun` on the turn may take begunMs.
    // Nobody sees an arrow and turns this far within fastestMs, but a recording often does.
    nudge: .12, begun: .18, begunMs: 5000, fastestMs: 400,
    // Between turns: how straight counts as looking ahead, the random wait in ms, the time to react
    // to the arrow, and the mistakes allowed. Chosen on recorded head turns, see the docs.
    centre: .20, waitMin: 500, waitMax: 2500, reactMs: 2500, strikes: 1,
    // Checks this far apart are slow: one turned head then says as much as two quick ones.
    slowMs: 200,
    // Somebody may start to turn just as a late arrow goes away. That is no mistake.
    lateMs: 700 };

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

/**
 * Decides from one picture at a time what to say and which pictures to keep.
 * Before every turn the person looks straight ahead until the arrow appears, after a random wait.
 * A recording cannot know that moment, so it turns too early or to the wrong side. A few such
 * mistakes are allowed, because people make them too. Then the scan has `failed`.
 * Not turning in time is no mistake: the turn starts over with a new random wait. On simulated scans
 * that helps slow people a lot and recordings very little. A longer time to react helps recordings more.
 * Up to three pictures are kept as the head passes through a turn, and the server needs only one
 * good one. The face is often lost during a fast or wide turn, so pictures taken right after it
 * moved the right way are kept too.
 */
export function createTurnTracker(turns, rules = turnRules, random = Math.random) {
    let front = null, firstSeen = null, steady = 0, step = 0, strikes = 0;
    // While waiting: pictures in a row that look ahead, and when the arrow appears.
    let waiting = true, ahead = 0, arrowAt = null, away = 0;
    // During a turn.
    let previous = 0, lateAt = -Infinity, lateSide = null;
    let shownAt = 0, taken = 0, sure = 0, toward = null, best = 0, wrong = 0, flipped = false, across = 0;
    const wait = () => { waiting = true; ahead = away = 0; arrowAt = null; };
    const begin = now => { shownAt = now; waiting = flipped = false; taken = sure = best = wrong = across = 0; toward = null; };
    const again = (message, failed = false) => {
        wait();
        return { keep: false, turn: step, side: null, finished: false, amount: null, state: 'adjust', message, failed };
    };
    const strike = message => again(message, ++strikes > rules.strikes);
    return {
        done: () => step >= turns.length,
        /** A picture that was left out on purpose. The next one is then not taken for a slow check. */
        skip(now) { previous = now; },
        observe(points, now = 0) {
            const slow = now - previous >= rules.slowMs;
            previous = now;
            if (!front) {
                if (points) firstSeen ??= now;
                const limit = firstSeen !== null && now - firstSeen >= rules.frontLaterMs ? rules.frontLater : rules.front;
                steady = points && Math.abs(frontOffset(points)) <= limit ? steady + 1 : 0;
                if (steady >= 2) front = points;
                // A phone held to one side gets no further without knowing which way to turn.
                const crooked = !front && points && limit === rules.frontLater && Math.abs(frontOffset(points)) > limit;
                return { keep: Boolean(front), turn: -1, side: null, state: front ? 'valid' : points ? 'adjust' : 'invalid',
                    message: !points ? 'Keep your face in the picture.'
                        : crooked ? `Turn your face a little to the ${frontOffset(points) > 0 ? 'right' : 'left'}.`
                        : 'Look straight at the camera.' };
            }
            const turn = step, side = turns[step];
            // A crooked first picture makes one side need a larger turn. Swap it for a straighter one before the first arrow.
            const straighter = waiting && step === 0 && points && !(arrowAt !== null && now >= arrowAt)
                && Math.abs(frontOffset(points)) <= Math.abs(frontOffset(front)) - .03;
            if (straighter) front = points;
            const shift = points ? noseShift(front, points) : NaN;
            const seen = Number.isFinite(shift);
            if (waiting) {
                const straight = seen && Math.abs(shift) <= rules.centre;
                ahead = straight ? ahead + 1 : 0;
                if (ahead >= 2) arrowAt ??= now + rules.waitMin + random() * (rules.waitMax - rules.waitMin);
                away = arrowAt !== null && seen && Math.abs(shift) >= rules.reach ? away + 1 : 0;
                // Two in a row, so one bad reading is not a mistake.
                if (away >= 2 && now - lateAt <= rules.lateMs && (shift > 0) === (lateSide === 'left')) {
                    return again('No rush. Look straight and wait for the next arrow.');
                }
                if (away >= (slow ? 1 : 2)) return strike('Too early. Look straight and wait for the arrow.');
                if (straight && arrowAt !== null && now >= arrowAt) begin(now);
                else return { keep: Boolean(straighter), turn: straighter ? -1 : turn, side: null, finished: false, amount: null,
                    state: seen ? 'adjust' : 'invalid', message: seen ? 'Look straight and wait for the arrow.' : 'Come back into the picture.' };
            }
            if (seen) toward = side === 'left' ? shift : -shift;
            if (seen) best = Math.max(best, toward);
            wrong = seen && toward <= -rules.reach && best < rules.started * 2 ? wrong + 1 : 0;
            if (wrong >= 2) return strike('Other way. Look straight and wait for the arrow.');
            // Tracking can flip a turned face to the other side for a few pictures. A real head
            // passes the middle on its way there, or stays on the new side.
            if (seen && toward <= -rules.reach) { flipped = true; across = 0; }
            else if (seen && flipped) flipped = toward >= rules.reach && ++across < rules.trust;
            // Nobody starts over while the head is well on its way. Everybody else is late after reactMs.
            const passed = now - shownAt;
            const begun = toward !== null && toward >= rules.begun && !flipped && passed <= rules.begunMs;
            const late = best < rules.reach && !begun && passed > rules.reactMs * (taken ? 2 : 1);
            // The head came back before a usable picture was taken. Waiting longer would not bring one.
            const missed = taken > 0 && seen && toward < rules.started;
            if (!sure && (late || missed || passed > rules.turnMs)) {
                lateAt = now;
                lateSide = side;
                return again(missed ? 'Almost. Look straight and wait for the next arrow.' : 'No rush. Look straight and wait for the next arrow.');
            }
            const reached = seen && toward >= rules.reach && !flipped;
            if (reached && !taken && passed < rules.fastestMs) return strike('Too early. Look straight and wait for the arrow.');
            const lostInTurn = !seen && toward !== null && toward >= rules.started && !flipped;
            const keep = reached || (lostInTurn && taken < rules.keep);
            if (keep) { taken++; if (reached) sure++; }
            // The head already came back, or enough pictures were taken.
            const finished = taken >= rules.keep || (!keep && sure > 0);
            const moving = keep || taken > 0;
            const message = finished ? 'Good. Look straight again.' : moving ? 'Good.'
                : seen && toward >= rules.nudge && !flipped ? 'Turn a little more.'
                : seen ? `Turn your head to the ${side}.` : 'Come back into the picture.';
            const amount = !seen ? null : Math.max(0, Math.min(1, toward / rules.reach));
            if (finished) { step++; wait(); }
            return { keep, turn, side: finished ? null : side, finished, amount, state: moving ? 'valid' : seen ? 'adjust' : 'invalid', message };
        },
    };
}

/** Keeps a note such as "Other way" on screen long enough to read. A new arrow always comes first. */
export function createNoteHolder(holdMs = 1800) {
    let note = '', until = -Infinity;
    return (step, now) => {
        if (step.failed === false || step.finished) {
            note = step.message;
            until = now + holdMs;
        }
        return !step.side && step.state !== 'invalid' && now < until ? note : step.message;
    };
}

/**
 * The last turn counts while the head is still turned, and compressing the pictures then holds up the page.
 * Take the outline and arrow away first, or they stay frozen beside the face.
 */
export async function endTurns({ arrow, sampler, outline, onGuide, paint }) {
    arrow.point(null);
    sampler.dispose();
    outline?.dispose();
    onGuide?.('All turns done. You can move now.', 'valid', true);
    await paint();
}

export function isMirroredPreview(video) {
    return typeof getComputedStyle === 'function' && /^matrix(3d)?\(\s*-/.test(getComputedStyle(video).transform || '');
}

/**
 * Where the turn arrow goes, in pixels: beside the face, at its height, in the middle of the free space.
 * It never leaves the visible picture, so it covers a little of a face that fills it. Some pages cut
 * off the sides or the top of the picture with a smaller box around it.
 */
export function placeArrow(face, view, onLeft, size = 56, gap = 8) {
    const box = view.parentElement, x0 = view.offsetLeft || 0, y0 = view.offsetTop || 0;
    const left = Math.max(0, x0), right = Math.min(box?.clientWidth || Infinity, x0 + view.clientWidth);
    const top = Math.max(0, y0), bottom = Math.min(box?.clientHeight || Infinity, y0 + view.clientHeight);
    const known = face && [face.x, face.y, face.rx].every(Number.isFinite);
    const near = left + gap + size / 2, far = right - gap - size / 2;
    const beside = !known ? (onLeft ? near : far)
        : onLeft ? (left + face.x - face.rx) / 2 : (face.x + face.rx + right) / 2;
    const middle = known ? face.y : (top + bottom) / 2;
    return {
        x: Math.max(near, Math.min(far, beside)),
        y: Math.max(top + gap + size / 2, Math.min(bottom - gap - size / 2, middle)),
    };
}

/** A large arrow beside the face, on the side the person should turn to. */
export function createTurnArrow(video, mirrored) {
    const arrow = document.createElement('div');
    arrow.setAttribute('aria-hidden', 'true');
    Object.assign(arrow.style, {
        position: 'absolute', left: '0', top: '0', zIndex: '6', width: '56px', height: '56px', margin: '-28px 0 0 -28px',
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
    let shown = null;
    return {
        point(side, face) {
            // It stays where it appeared: an arrow that moves with the head is hard to follow.
            if (side === shown) return;
            shown = side;
            arrow.style.display = side ? 'flex' : 'none';
            if (!side) return;
            const onLeft = (side === 'left') === mirrored;
            const { x, y } = placeArrow(face, video, onLeft);
            arrow.style.left = x.toFixed(1) + 'px';
            arrow.style.top = y.toFixed(1) + 'px';
            svg.style.transform = onLeft ? '' : 'scaleX(-1)';
        },
        dispose() { arrow.remove(); },
    };
}
