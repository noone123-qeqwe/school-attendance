import test from 'node:test';
import assert from 'node:assert/strict';
import { createTurnTracker, noseShift, turnPoints } from '../../resources/js/face-head-turn.js';

const head = [[-32, -35, 0], [32, -35, 0], [0, 0, 32], [-25, 35, 2], [25, 35, 2]];
function seen(yaw, flat = false) {
    const a = yaw * Math.PI / 180;
    return head.map(([x, y, depth]) => {
        const z0 = flat ? 0 : depth;
        const d = 600 - (z0 * Math.cos(a) - x * Math.sin(a));
        return { x: 320 + 1100 * (x * Math.cos(a) + z0 * Math.sin(a)) / d, y: 240 + 1100 * y / d };
    });
}
const run = (tracker, yaws, flat) => yaws.map(yaw => tracker.observe(yaw === null ? null : seen(yaw, flat)));

test('a turned head shifts the nose and a tilted photo does not', () => {
    assert.ok(noseShift(seen(0), seen(45)) > .40);
    assert.ok(noseShift(seen(0), seen(-45)) < -.40);
    for (let yaw = -60; yaw <= 60; yaw += 5) assert.ok(Math.abs(noseShift(seen(0, true), seen(yaw, true))) < .15);
});

const kept = steps => steps.map((s, i) => s.keep ? i : -1).filter(i => i >= 0);

test('follows a fast turn straight through to the other side without stopping', () => {
    const tracker = createTurnTracker(['left', 'right']);
    const steps = run(tracker, [0, 0, 30, 45, 50, 40, 10, -20, -45, -50, -45]);
    assert.deepEqual(kept(steps), [1, 3, 4, 5, 8, 9, 10]);
    assert.deepEqual(steps.filter(s => s.keep).map(s => s.turn), [-1, 0, 0, 0, 1, 1, 1]);
    assert.equal(tracker.done(), true);
});

test('keeps pictures when a fast turn hides the face, and accepts a short turn that is already over', () => {
    const lost = createTurnTracker(['left', 'right']);
    assert.deepEqual(kept(run(lost, [0, 0, 20, null, null, null, null])), [1, 3, 4, 5]);
    const short = createTurnTracker(['left', 'right']);
    const steps = run(short, [0, 0, 45, 5, -45, 0]);
    assert.deepEqual(kept(steps), [1, 2, 4]);
    assert.equal(short.done(), true);
});

test('never keeps the wrong side, a tilted photo, a missing face or a short tracking flip', () => {
    const wrong = run(createTurnTracker(['left', 'right']), [0, 0, -45, -45, null, null, -45]);
    assert.deepEqual(kept(wrong), [1]);
    assert.match(wrong.at(-1).message, /Other way/);
    assert.deepEqual(kept(run(createTurnTracker(['left', 'right']), [0, 0, 50, 50, -50, null, null], true)), [1]);
    assert.deepEqual(kept(run(createTurnTracker(['left', 'right']), [0, 0, null, null, null, null])), [1]);
    assert.deepEqual(kept(run(createTurnTracker(['left', 'right']), [null, 0, null, 0])), []);
    const flip = run(createTurnTracker(['left', 'right']), [0, 0, 45, 45, 45, 45, -55, -55, -55, 45, null, null]);
    assert.deepEqual(kept(flip), [1, 2, 3, 4]);
    const atOnce = run(createTurnTracker(['left', 'right']), [0, 0, 45, 45, 45, -55, -55, null]);
    assert.deepEqual(kept(atOnce), [1, 2, 3, 4]);
    const stays = run(createTurnTracker(['left', 'right']), [0, 0, 45, 45, 45, 45, null, -45, -45, -45, -45, -45]);
    assert.deepEqual(kept(stays), [1, 2, 3, 4, 11]);
});

test('needs exactly one face', () => {
    const marks = Array.from({ length: 478 }, () => ({ x: .5, y: .5 }));
    assert.equal(turnPoints({ faceLandmarks: [marks] }, 100, 200)[2].y, 100);
    assert.equal(turnPoints({ faceLandmarks: [marks, marks] }, 100, 200), null);
    assert.equal(turnPoints({ faceLandmarks: [] }, 100, 200), null);
});
