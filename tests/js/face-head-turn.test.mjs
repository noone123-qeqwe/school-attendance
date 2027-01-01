import test from 'node:test';
import assert from 'node:assert/strict';
import { createNoteHolder, createTurnTracker, endTurns, noseShift, turnPoints, turnRules } from '../../resources/js/face-head-turn.js';

const head = [[-32, -35, 0], [32, -35, 0], [0, 0, 32], [-25, 35, 2], [25, 35, 2]];
function seen(yaw, flat = false) {
    const a = yaw * Math.PI / 180;
    return head.map(([x, y, depth]) => {
        const z0 = flat ? 0 : depth;
        const d = 600 - (z0 * Math.cos(a) - x * Math.sin(a));
        return { x: 320 + 1100 * (x * Math.cos(a) + z0 * Math.sin(a)) / d, y: 240 + 1100 * y / d };
    });
}
// One picture every 100 ms. The random wait before each arrow is always 1500 ms here.
const middle = () => .5;
const start = (turns = ['left', 'right', 'left']) => {
    const tracker = createTurnTracker(turns, turnRules, middle);
    let now = 0;
    const look = (yaw, flat) => tracker.observe(yaw === null ? null : seen(yaw, flat), now += 100);
    const show = (yaws, flat) => yaws.map(yaw => look(yaw, flat));
    // Looks ahead until the arrow appears, and then needs a moment to react to it.
    const arrow = (react = 4) => {
        for (let i = 0; i < 60; i++) { const s = look(0); if (s.side) { show(Array(react).fill(0)); return s; } }
        throw new Error('no arrow');
    };
    show([0, 0]);
    return { tracker, look, show, arrow };
};
const kept = steps => steps.map(s => s.keep);

test('a turned head shifts the nose and a tilted photo does not', () => {
    assert.ok(noseShift(seen(0), seen(45)) > .40);
    assert.ok(noseShift(seen(0), seen(-45)) < -.40);
    for (let yaw = -60; yaw <= 60; yaw += 5) assert.ok(Math.abs(noseShift(seen(0, true), seen(yaw, true))) < .15);
});

test('shows each arrow only after a random wait, and finishes in the given order', () => {
    const { tracker, look, show, arrow } = start(['left', 'left', 'right']);
    const waits = show(Array(15).fill(0));
    assert.ok(waits.every(s => s.side === null && !s.keep && /wait for the arrow/.test(s.message)), 'the next side stays hidden');
    assert.equal(arrow().side, 'left');
    assert.deepEqual(kept(show([20, 45, 50, 45])), [false, true, true, true]);
    assert.equal(look(45).side, null, 'the arrow goes away between turns');
    // The head may take its time to come back.
    show([40, 30, 15]);
    assert.equal(arrow().side, 'left');
    show([45, 45, 45, 0]);
    assert.equal(tracker.done(), false);
    assert.equal(arrow().side, 'right');
    assert.equal(show([-45, -45, -45]).at(-1).finished, true);
    assert.equal(tracker.done(), true);

    const waitFor = random => {
        const tracker = createTurnTracker(['left'], turnRules, () => random);
        for (let now = 0; ; now += 50) if (tracker.observe(seen(0), now).side) return now;
    };
    assert.ok(waitFor(.99) - waitFor(0) > 1500);
});

test('a second turn that comes too early or to the wrong side stops the scan', () => {
    const early = [45, 45], wrong = [-45, -45];
    for (const mistake of [early, wrong]) {
        const { tracker, show, arrow } = start();
        const again = () => {
            if (mistake === early) show([0, 0, 0]);
            else arrow();
            const last = show(mistake).findLast(s => 'failed' in s);
            show([0, 0]);
            return last;
        };
        const first = again();
        assert.equal(first.failed, false, 'one mistake is forgiven');
        assert.match(first.message, /wait for the arrow/);
        assert.equal(again().failed, true);
        assert.equal(tracker.done(), false);
    }
});

test('somebody who is not ready for the arrow gets another one, as often as needed', () => {
    const { tracker, show, arrow } = start(['left', 'right']);
    for (let i = 0; i < 5; i++) {
        arrow();
        const late = show(Array(27).fill(0)).find(s => 'failed' in s);
        assert.equal(late.failed, false);
        assert.equal(late.side, null, 'the arrow goes away and a new wait begins');
        assert.match(late.message, /No rush/);
    }
    // Late turns do not use up the one mistake.
    arrow();
    assert.equal(show([-45, -45]).findLast(s => 'failed' in s).failed, false);
    // A turn that began and then stopped starts over too, instead of hanging.
    arrow();
    assert.equal(show([20, null, ...Array(55).fill(0)]).some(s => s.failed === false), true);
    arrow();
    show([45, 45, 45, 0]);
    arrow();
    show([-45, -45, -45]);
    assert.equal(tracker.done(), true);
});

test('a crooked first picture is swapped for a straighter one, but only before the first arrow', () => {
    const tracker = createTurnTracker(['left', 'right'], turnRules, middle);
    let now = 0;
    const look = yaw => tracker.observe(seen(yaw), now += 100);
    look(8);
    assert.equal(look(8).keep, true);
    const swapped = look(0);
    assert.equal(swapped.keep, true);
    assert.equal(swapped.turn, -1);
    assert.equal(look(0).keep, false, 'the same picture is not taken again');
    let step;
    do step = look(0); while (!step.side);
    for (const yaw of [0, 0, 0, 0, 30, 45, 45, 45]) step = look(yaw);
    assert.equal(step.finished, true);
    for (let i = 0; i < 10; i++) assert.notEqual(look(0).turn, -1);
});

test('somebody who turns too little is asked for more and is not stopped meanwhile', () => {
    const { tracker, show, arrow } = start(['left', 'right']);
    arrow();
    const steps = show([10, 20, ...Array(30).fill(28)]);
    assert.ok(steps.slice(1).every(s => s.message === 'Turn a little more.' && s.side === 'left' && s.failed === undefined));
    show([35, 45, 45, 45]);
    // But not forever.
    arrow();
    assert.ok(show(Array(60).fill(-28)).some(s => s.failed === false && /No rush/.test(s.message)));
    arrow();
    show([-20, -35, -45, -45, -45]);
    assert.equal(tracker.done(), true);
});

test('a turn that is finished faster than anybody can see the arrow counts as too early', () => {
    const { look, arrow } = start();
    arrow(0);
    const step = look(45);
    assert.equal(step.failed, false);
    assert.equal(step.keep, false);
    assert.match(step.message, /Too early/);
});

test('the first straight look gets more room after a moment, but never a turned head', () => {
    const first = (yaw, at) => {
        const tracker = createTurnTracker(['left']);
        for (let now = 0; now <= 10000; now += 100) if (tracker.observe(seen(yaw), now).keep) return now;
        return null;
    };
    assert.ok(first(5) <= 100);
    const later = first(12);
    assert.ok(later >= turnRules.frontLaterMs && later <= turnRules.frontLaterMs + 200, String(later));
    assert.equal(first(16), null);
});

test('the page asks for a turn only while an arrow shows', async () => {
    const { readFileSync } = await import('node:fs');
    const read = file => readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
    assert.match(read('resources/js/attendance-face-guidance.js'), /onGuide\?\.\(readable\(step, now\), step\.state, false, step\.side\)/);
    for (const file of ['public/js/qr-verify.js', 'public/js/device-authorization.js', 'resources/views/auth/login.blade.php']) {
        assert.match(read(file), /done \? '[^']+' : side \? 'Turn [^']+' : 'Look straight/, file);
    }
});

test('the attendance page scans as quickly as sign-in and waits for the ticket', async () => {
    const { readFileSync } = await import('node:fs');
    const page = readFileSync(new URL('../../public/js/qr-verify.js', import.meta.url), 'utf8');
    const scan = page.slice(page.indexOf('guidance.captureSequence({'), page.indexOf('guidance.captureHeadTurns({'));
    for (const option of ['livenessMode: true', 'quickCapture: true', 'allowManual: false', 'confirmReview: false', 'getReadyMs: 3000']) {
        assert.ok(scan.includes(option), option);
    }
    assert.match(page, /buildFaceLoginPayload\(\{[^}]*startedAt: optionsIssuedAt, minElapsedMs: challenge\.min_elapsed_ms/);
});

test('a recording of turns that ignores the arrows does not get through', () => {
    // Left and right again and again, at many speeds and starting points. A real wait is random.
    // The guard may not get weaker on a slow phone, where fewer pictures are looked at.
    const share = (every, scans) => {
    let seed = 7, passed = 0;
    const random = () => (seed = seed * 16807 % 2147483647) / 2147483647;
    for (let i = 0; i < scans; i++) {
        const mix = 1 + Math.floor(random() * 6), length = 900 + random() * 2600, offset = random() * 4 * length;
        const tracker = createTurnTracker([0, 1, 2].map(n => (mix >> n) & 1 ? 'left' : 'right'), turnRules, random);
        for (let now = 0; now < 60000 && !tracker.done(); now += every) {
            const p = (now + offset) % (4 * length) / length;
            const yaw = p < 1 || (p >= 2 && p < 3) ? 0 : Math.sin((p % 1) * Math.PI) * (p < 2 ? 45 : -45);
            if (tracker.observe(seen(yaw), now).failed) break;
        }
        passed += tracker.done();
    }
    return passed / scans;
    };
    const quick = share(70, 4000), slow = share(400, 4000);
    assert.ok(quick < .28, quick + ' passed');
    assert.ok(slow < .30, slow + ' passed on a slow phone');
});

test('keeps pictures when a fast turn hides the face, and accepts a short turn that is already over', () => {
    const lost = start();
    lost.arrow();
    assert.deepEqual(kept(lost.show([20, null, null, null, null])), [false, true, true, true, false]);
    const short = start();
    short.arrow();
    assert.deepEqual(kept(short.show([45, 5])), [true, false]);
    assert.equal(short.arrow().side, 'right');
});

test('never keeps the wrong side, a tilted photo, a missing face or a short tracking flip', () => {
    const turn = (yaws, flat) => { const t = start(); t.arrow(); return kept(t.show(yaws, flat)); };
    const none = list => assert.ok(!list.includes(true), String(list));
    none(turn([-45, -45, null, null, -45]));
    none(turn([50, 50, -50, null, null], true));
    none(turn([null, null, null, null]));
    // Tracking flips a turned face to the other side for a moment. That is no mistake and no picture.
    const flip = start();
    flip.arrow();
    const steps = flip.show([20, -55, -55, -55, 45, null]);
    none(kept(steps));
    assert.ok(!steps.some(s => s.failed !== undefined));
    assert.deepEqual(kept([null, 0, null, 0].map(yaw => createTurnTracker(['left']).observe(yaw === null ? null : seen(yaw)))), [false, false, false, false]);
});

test('needs exactly one face', () => {
    const marks = Array.from({ length: 478 }, () => ({ x: .5, y: .5 }));
    assert.equal(turnPoints({ faceLandmarks: [marks] }, 100, 200)[2].y, 100);
    assert.equal(turnPoints({ faceLandmarks: [marks, marks] }, 100, 200), null);
    assert.equal(turnPoints({ faceLandmarks: [] }, 100, 200), null);
});

test('after the last turn nothing is left beside the face while the pictures are compressed', async () => {
    const log = [];
    await endTurns({
        arrow: { point: side => log.push(['arrow', side]) },
        sampler: { dispose: () => log.push(['sampler']) },
        outline: { dispose: () => log.push(['outline']) },
        onGuide: (message, state, done) => log.push(['guide', message, state, done]),
        paint: async () => { log.push(['paint']); },
    });
    assert.deepEqual(log, [['arrow', null], ['sampler'], ['outline'],
        ['guide', 'All turns done. You can move now.', 'valid', true], ['paint']]);
    // Phones without the outline finish the same way.
    await endTurns({ arrow: { point() {} }, sampler: { dispose() {} }, outline: null, paint: async () => {} });
});

test('the turns end before the first picture is compressed', async () => {
    const { readFileSync } = await import('node:fs');
    const source = readFileSync(new URL('../../resources/js/attendance-face-guidance.js', import.meta.url), 'utf8');
    const turns = source.slice(source.indexOf('export async function captureHeadTurns'));
    assert.ok(turns.indexOf('await endTurns(') > 0);
    assert.ok(turns.indexOf('await endTurns(') < turns.indexOf('encodeFrame('));
});

test('a note about a mistake stays long enough to read, but never hides a new arrow', () => {
    const { show, arrow } = start();
    const readable = createNoteHolder(1800);
    arrow();
    const mistake = show([-45, -45]).findLast(s => 'failed' in s);
    assert.match(readable(mistake, 1000), /^Other way/);
    const waiting = { side: null, state: 'adjust', message: 'Look straight and wait for the arrow.' };
    assert.match(readable(waiting, 2700), /^Other way/);
    assert.equal(readable({ side: 'left', state: 'adjust', message: 'Turn your head to the left.' }, 2710), 'Turn your head to the left.');
    assert.equal(readable({ side: null, state: 'invalid', message: 'Come back into the picture.' }, 2720), 'Come back into the picture.');
    assert.equal(readable(waiting, 2801), waiting.message);
});

test('somebody who holds the phone to one side hears which way to turn', () => {
    const words = yaw => {
        const tracker = createTurnTracker(['left']);
        let step;
        for (let now = 0; now <= 3000; now += 100) step = tracker.observe(seen(yaw), now);
        return step.message;
    };
    // Positive is the person's own left.
    assert.equal(words(20), 'Turn your face a little to the right.');
    assert.equal(words(-20), 'Turn your face a little to the left.');
});

test('starting to turn just as a late arrow goes away is no mistake', () => {
    const late = toward => {
        const { show, arrow } = start(['left', 'right']);
        arrow();
        const steps = show(Array(22).fill(0));
        assert.equal(steps.at(-1).failed, false);
        // Straight for two pictures, then on the way to the arrow that was there.
        return show([0, 0, toward, toward]).findLast(s => 'failed' in s).message;
    };
    assert.match(late(45), /^No rush/);
    assert.match(late(-45), /^Too early/);
});

test('pictures left out because of a second person do not make the check stricter', () => {
    const mistakes = skip => {
        const tracker = createTurnTracker(['left'], turnRules, middle);
        for (let now = 0; now <= 600; now += 100) tracker.observe(seen(0), now);
        if (skip) for (let now = 700; now <= 1000; now += 100) tracker.skip(now);
        return tracker.observe(seen(45), 1100).failed;
    };
    assert.equal(mistakes(true), undefined);
    assert.equal(mistakes(false), false, 'after half a second without a check one picture is enough');
});

test('a turn whose pictures were all missed starts over at once', () => {
    const { show, arrow } = start(['left', 'right']);
    arrow();
    const steps = show([20, null, 0]);
    assert.equal(steps.at(-1).failed, false);
    assert.match(steps.at(-1).message, /^Almost/);
});
