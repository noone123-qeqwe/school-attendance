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

test('keeps one straight picture and one per requested turn, looking ahead in between', () => {
    const tracker = createTurnTracker(['left', 'right', 'left']);
    const steps = run(tracker, [0, 0, 15, 45, 45, 45, 0, -45, null, -45, 0, 45, 45]);
    assert.deepEqual(steps.map((s, i) => s.keep ? i : -1).filter(i => i >= 0), [1, 4, 9, 12]);
    assert.equal(steps[5].message, 'Look straight ahead again.');
    assert.equal(tracker.next().done, true);
});

test('never keeps the wrong side, a tilted photo, a turn that is too far, or a missing face', () => {
    const wrong = createTurnTracker(['left', 'right', 'left']);
    const steps = run(wrong, [0, 0, -45, -45, -45]);
    assert.equal(steps.filter(s => s.keep).length, 1);
    assert.match(steps.at(-1).message, /Other way/);
    assert.equal(run(createTurnTracker(['left']), [0, 0, 45, 45, 45, -45, -45], true).filter(s => s.keep).length, 1);
    const far = run(createTurnTracker(['left']), [0, 0, 65, 65]);
    assert.match(far.at(-1).message, /Too far/);
    assert.equal(run(createTurnTracker(['left']), [null, 0, null, 0]).some(s => s.keep), false);
});

test('needs exactly one face', () => {
    const marks = Array.from({ length: 478 }, () => ({ x: .5, y: .5 }));
    assert.equal(turnPoints({ faceLandmarks: [marks] }, 100, 200)[2].y, 100);
    assert.equal(turnPoints({ faceLandmarks: [marks, marks] }, 100, 200), null);
    assert.equal(turnPoints({ faceLandmarks: [] }, 100, 200), null);
});
