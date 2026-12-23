'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const CameraLighting = require('../../public/js/camera-lighting.js');
const { meterImageData, stepController, computeAllocation, createInitialController, constants } = CameraLighting._internals;

function makeBuffer(width, height, fillFn) {
    const data = new Uint8ClampedArray(width * height * 4);
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const [r, g, b] = fillFn(x, y);
            const idx = (y * width + x) * 4;
            data[idx] = r;
            data[idx + 1] = g;
            data[idx + 2] = b;
            data[idx + 3] = 255;
        }
    }
    return data;
}

function makeSolidRgb(luma) {
    const v = Math.max(0, Math.min(255, Math.round(luma)));
    return () => [v, v, v];
}

function createHarness(options = {}) {
    let now = options.startNow ?? 10_000;
    let nextTimerId = 1;
    const timers = new Map();
    const rafQueue = new Map();
    const winListeners = new Map();
    const docListeners = new Map();

    let currentFillFn = options.initialPixels || makeSolidRgb(125);
    const videos = [];
    const bodyChildren = [];

    function makeClassList() {
        const set = new Set();
        return {
            add(name) { set.add(name); },
            remove(name) { set.delete(name); },
            contains(name) { return set.has(name); },
        };
    }

    function makeElement(tagName) {
        const attrs = new Map();
        const styles = new Map();
        const el = {
            tagName: tagName.toUpperCase(),
            className: '',
            hidden: false,
            parentNode: null,
            children: [],
            classList: makeClassList(),
            style: {
                setProperty(name, value) { styles.set(name, String(value)); },
                getPropertyValue(name) { return styles.get(name) || ''; },
            },
            setAttribute(name, value) { attrs.set(name, String(value)); },
            getAttribute(name) { return attrs.has(name) ? attrs.get(name) : null; },
            appendChild(child) {
                child.parentNode = el;
                el.children.push(child);
                return child;
            },
            querySelector() { return null; },
            ownerDocument: null,
        };
        if (tagName === 'canvas') {
            el.width = 0;
            el.height = 0;
            el.getContext = () => ({
                drawImage() {},
                getImageData(x, y, w, h) {
                    return { width: w, height: h, data: makeBuffer(w, h, currentFillFn) };
                },
            });
        }
        return el;
    }

    const win = {
        Date: { now: () => now },
        AndroidDeviceBridge: options.nativeBridge || undefined,
        setTimeout(fn, delay) {
            const id = nextTimerId++;
            timers.set(id, { id, fn, at: now + Math.max(0, Number(delay) || 0) });
            return id;
        },
        clearTimeout(id) {
            timers.delete(id);
        },
        requestAnimationFrame(fn) {
            const id = nextTimerId++;
            rafQueue.set(id, fn);
            return id;
        },
        cancelAnimationFrame(id) {
            rafQueue.delete(id);
        },
        addEventListener(type, fn) {
            if (!winListeners.has(type)) winListeners.set(type, []);
            winListeners.get(type).push(fn);
        },
        dispatch(type) {
            for (const fn of (winListeners.get(type) || [])) fn();
        },
    };

    const body = makeElement('body');
    body.appendChild = child => {
        child.parentNode = body;
        bodyChildren.push(child);
        return child;
    };

    const doc = {
        defaultView: win,
        hidden: false,
        body,
        createElement(tag) {
            const el = makeElement(tag);
            el.ownerDocument = doc;
            return el;
        },
        querySelectorAll(selector) {
            if (selector === 'video') return videos.slice();
            return [];
        },
        addEventListener(type, fn) {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        dispatch(type) {
            for (const fn of (docListeners.get(type) || [])) fn();
        },
    };
    body.ownerDocument = doc;

    const root = doc.createElement('span');
    root.hidden = true;

    async function flushMicrotasks() {
        for (let i = 0; i < 8; i++) await Promise.resolve();
    }

    function flushRaf() {
        const pending = Array.from(rafQueue.entries());
        rafQueue.clear();
        for (const [, fn] of pending) fn(now);
    }

    async function advance(ms) {
        const target = now + ms;
        while (true) {
            let earliest = null;
            for (const entry of timers.values()) {
                if (entry.at <= target && (!earliest || entry.at < earliest.at || (entry.at === earliest.at && entry.id < earliest.id))) {
                    earliest = entry;
                }
            }
            if (!earliest) break;
            timers.delete(earliest.id);
            now = earliest.at;
            earliest.fn();
            flushRaf();
            await flushMicrotasks();
        }
        now = target;
        flushRaf();
        await flushMicrotasks();
    }

    function setScene(lumaOrFn) {
        currentFillFn = typeof lumaOrFn === 'function' ? lumaOrFn : makeSolidRgb(lumaOrFn);
    }

    function makeTrack(cfg = {}) {
        const listeners = new Map();
        const currentSettings = { ...(cfg.settings || {}) };
        const appliedHistory = [];
        const track = {
            kind: 'video',
            readyState: 'live',
            getCapabilities() { return cfg.capabilities || {}; },
            getConstraints() { return cfg.constraints || { facingMode: 'user' }; },
            getSettings() { return { ...currentSettings }; },
            applyConstraints: cfg.applyConstraints === false ? undefined : async next => {
                appliedHistory.push(next);
                if (typeof cfg.onApply === 'function') {
                    await cfg.onApply(next, currentSettings);
                    return;
                }
                const adv = Array.isArray(next.advanced) ? next.advanced : [];
                const last = adv[adv.length - 1] || {};
                if (typeof last.exposureCompensation === 'number') currentSettings.exposureCompensation = last.exposureCompensation;
                if (typeof last.brightness === 'number') currentSettings.brightness = last.brightness;
                if (typeof last.exposureMode === 'string') currentSettings.exposureMode = last.exposureMode;
            },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            end() {
                track.readyState = 'ended';
                for (const fn of (listeners.get('ended') || [])) fn();
            },
            appliedHistory,
            currentSettings,
        };
        return track;
    }

    function makeStream(track) {
        return {
            getVideoTracks: () => (track ? [track] : []),
            getTracks: () => (track ? [track] : []),
        };
    }

    function attachVideo(stream, overrides = {}) {
        const video = {
            srcObject: stream,
            readyState: 4,
            videoWidth: 640,
            videoHeight: 480,
            currentTime: 0,
            ended: false,
            ...overrides,
        };
        videos.push(video);
        return video;
    }

    return {
        win,
        doc,
        root,
        bodyChildren,
        setScene,
        advance,
        flushRaf,
        flushMicrotasks,
        makeTrack,
        makeStream,
        attachVideo,
        getFill() { return bodyChildren.find(el => el.getAttribute('data-light-fill') === ''); },
        getNow() { return now; },
    };
}

test('meterImageData weights center face oval over bright surround and flags highlights', () => {
    const backlit = makeBuffer(64, 48, (x, y) => {
        const dx = (x - 32) / (64 * 0.22);
        const dy = (y - 48 * 0.44) / (48 * 0.30);
        return (dx * dx + dy * dy) <= 1 ? [40, 40, 40] : [220, 220, 220];
    });
    const m = meterImageData(backlit, 64, 48);
    assert.ok(m.faceLuma < 45);
    assert.ok(m.surroundLuma > 210);
    // 0.78 * 40 + 0.22 * 220 = 79.6 -> stays below ACTIVATE_LUMA so backlit dark face gets boosted.
    assert.ok(m.luma < constants.ACTIVATE_LUMA, `expected weighted luma < 92, got ${m.luma}`);
    assert.equal(m.highlightRatio, 0);
    assert.equal(m.isBlank, false);

    const clipped = makeBuffer(64, 48, makeSolidRgb(250));
    const cm = meterImageData(clipped, 64, 48);
    assert.equal(cm.highlightRatio, 1);

    const blank = makeBuffer(64, 48, makeSolidRgb(0));
    assert.equal(meterImageData(blank, 64, 48).isBlank, true);
});

test('stepController stays idle in normal light, resists oscillation, and ramps smoothly', () => {
    let s = createInitialController();
    for (let i = 0; i < 6; i++) {
        s = stepController(s, { luma: 120, highlightRatio: 0 });
    }
    assert.equal(s.boost, 0);

    // Flickering slightly around neutral target remains steady inside deadband.
    s = { ...createInitialController(), boost: 0.4, smoothedLuma: 122 };
    for (const luma of [102, 145, 100, 147, 105, 142]) {
        s = stepController(s, { luma, highlightRatio: 0 });
    }
    assert.equal(s.boost, 0.4);

    // Sudden darkness steps smoothly without jumping straight to 1.0 in a single tick.
    s = createInitialController();
    s = stepController(s, { luma: 15, highlightRatio: 0 });
    assert.ok(s.boost > 0 && s.boost <= 0.16, `expected gentle first step, got ${s.boost}`);

    // Reversal dwell blocks a single-tick minor dip right after ramping up.
    s = { ...createInitialController(), boost: 0.4, smoothedLuma: 146, lastDirection: 1 };
    const afterOne = stepController(s, { luma: 150, highlightRatio: 0 });
    assert.equal(afterOne.boost, 0.4);
    const afterTwo = stepController(afterOne, { luma: 155, highlightRatio: 0 });
    assert.ok(afterTwo.boost < 0.4);

    // Highlight clipping pulls active boost back even when mean luma is inside deadband.
    s = { ...createInitialController(), boost: 0.6, smoothedLuma: 125, smoothedHighlights: 0.10 };
    const trimmed = stepController(s, { luma: 125, highlightRatio: 0.12 });
    assert.ok(trimmed.boost < 0.6);

    // Severe overexposure at boost 0 trims EV slightly negative.
    s = { ...createInitialController(), boost: 0, smoothedLuma: 215, smoothedHighlights: 0.20 };
    const neg = stepController(s, { luma: 215, highlightRatio: 0.20 });
    assert.ok(neg.boost < 0);
});

test('computeAllocation leads with exposure when supported, screen fill immediately when unsupported', () => {
    const withExp = computeAllocation(0.20, {
        exposureRange: { min: -2, max: 2, step: 0.25, span: 4 },
        baseExposure: 0,
        brightnessRange: null,
        baseBrightness: 0,
        nativeBrightness: false,
        nativeBrightnessActive: false,
    });
    assert.ok(withExp.exposureTarget > 0);
    assert.equal(withExp.screenFill, 0);

    const withoutExp = computeAllocation(0.20, {
        exposureRange: null,
        baseExposure: 0,
        brightnessRange: null,
        baseBrightness: 0,
        nativeBrightness: false,
        nativeBrightnessActive: false,
    });
    assert.equal(withoutExp.exposureTarget, null);
    assert.ok(withoutExp.screenFill > 0);

    // Negative EV trim never turns on screen fill or native brightness.
    const negAlloc = computeAllocation(-0.25, {
        exposureRange: { min: -2, max: 2, step: 0.25, span: 4 },
        baseExposure: 0,
        brightnessRange: null,
        baseBrightness: 0,
        nativeBrightness: true,
        nativeBrightnessActive: false,
    });
    assert.equal(negAlloc.exposureTarget, -1);
    assert.equal(negAlloc.screenFill, 0);
    assert.equal(negAlloc.nativeBrightness, null);
});

test('automatically adjusts exposure, screen fill, and native brightness in dark scenes and turns off in bright scenes', async () => {
    const nativeCalls = [];
    let nativeCleared = 0;
    const h = createHarness({
        initialPixels: makeSolidRgb(18),
        nativeBridge: {
            setScreenBrightness(level) { nativeCalls.push(level); return true; },
            clearScreenBrightness() { nativeCleared++; },
        },
    });
    const track = h.makeTrack({
        capabilities: {
            exposureMode: ['continuous', 'manual'],
            exposureCompensation: { min: -2, max: 2, step: 0.25 },
            brightness: { min: 0, max: 255, step: 5 },
        },
        settings: { exposureCompensation: 0, brightness: 128 },
    });
    const stream = h.makeStream(track);
    h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    assert.equal(CameraLighting.mount(h.root), api, 'mount should be idempotent per anchor');
    api.start(stream);
    assert.equal(h.root.hidden, true, 'anchor must remain permanently hidden');

    // Step through dark scene ticks.
    await h.advance(3500);
    const darkState = api.getState();
    assert.equal(darkState.active, true);
    assert.ok(darkState.boost >= 0.8, `expected high boost in dark scene, got ${darkState.boost}`);
    assert.ok(darkState.exposureCompensation > 1.0, `expected positive EV, got ${darkState.exposureCompensation}`);
    assert.ok(darkState.screenFill > 0.6, `expected active screen fill, got ${darkState.screenFill}`);
    assert.ok(nativeCalls.length > 0 && darkState.nativeScreenBrightness >= 0.55);
    const fill = h.getFill();
    assert.equal(fill.hidden, false);
    assert.ok(Number(fill.style.getPropertyValue('--camera-fill-opacity')) > 0.6);

    // Ensure exposureMode: continuous was preserved in constraints.
    assert.ok(track.appliedHistory.some(c => c.advanced?.some(a => a.exposureMode === 'continuous')));

    // Switch to bright room lighting -> smoothly disables screen fill, restores native brightness & exposure.
    h.setScene(195);
    await h.advance(8000);
    const brightState = api.getState();
    assert.equal(brightState.screenFill, 0);
    assert.equal(brightState.nativeScreenBrightness, null);
    assert.ok(nativeCleared >= 1);
    assert.equal(fill.hidden, true);
    assert.ok(brightState.exposureCompensation <= 0);
    api.stop();
});

test('face metering responds to a dim face in front of a bright window and protects highlights', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(215) });
    const stream = h.makeStream(h.makeTrack());
    h.attachVideo(stream);
    const api = CameraLighting.mount(h.root);
    api.start(stream);
    await h.advance(120);
    assert.ok(api.getState().boost < 0);

    api.observeFace(36, 0);
    await h.advance(320);
    assert.equal(api.getState().luminance, 36);
    api.observeFace(36, 0);
    await h.advance(320);
    assert.ok(api.getState().boost > 0);
    const previous = api.getState().boost;
    api.observeFace(70, .32);
    await h.advance(180);
    assert.ok(api.getState().boost < previous, 'clipped highlights must back off fill');
    api.stop();
});

test('a dim preview ramps up early and only fresh, valid face readings override the scene meter', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(32) });
    const stream = h.makeStream(h.makeTrack());
    const video = h.attachVideo(stream);
    const api = CameraLighting.mount(h.root);
    api.start(stream);
    await h.advance(500);
    assert.ok(api.getState().boost >= .4, 'dark startup should take three readings by 500 ms');

    h.setScene(115);
    api.start(stream);
    video.currentTime = 1;
    await h.advance(120);
    api.observeFace(22, 0);
    await h.advance(600); // frozen video must never keep driving the controller
    video.currentTime = 2;
    await h.advance(40);
    assert.equal(api.getState().luminance, 115);
    for (const values of [[], [NaN, 0], [300, 0], [30, 1.1]]) {
        video.currentTime++;
        api.observeFace(22, 0);
        api.observeFace(...values);
        await h.advance(320);
        assert.equal(api.getState().boost, 0);
    }
    api.observeFace(22, 0);
    api.stop();
    api.start(stream);
    await h.advance(120);
    assert.equal(api.getState().luminance, 115);
    api.stop();
});

test('ignores initial solid-black camera warmup frames so a bright room does not flash', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(0) });
    const track = h.makeTrack();
    const stream = h.makeStream(track);
    h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    api.start(stream);

    await h.advance(500);
    assert.equal(api.getState().boost, 0);
    assert.equal(h.getFill().hidden, true);

    h.setScene(130);
    await h.advance(1000);
    assert.equal(api.getState().boost, 0);
    assert.equal(h.getFill().hidden, true);
    api.stop();
});

test('handles unsupported devices and rejected or ignored hardware constraints gracefully', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(25) });
    const track = h.makeTrack({
        capabilities: {
            exposureMode: ['continuous'],
            exposureCompensation: { min: -2, max: 2, step: 0.25 },
            brightness: { min: 0, max: 100, step: 5 },
        },
        settings: { exposureCompensation: 0, brightness: 50 },
        async onApply(next, settings) {
            const last = next.advanced[next.advanced.length - 1];
            if ('exposureMode' in last || 'brightness' in last) {
                throw new Error('NotSupportedError');
            }
            // Silently ignore exposureCompensation changes (driver leaves it at 0).
            void settings;
        },
    });
    const stream = h.makeStream(track);
    h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    api.start(stream);

    await h.advance(3500);
    const state = api.getState();
    assert.equal(state.capabilities.exposureCompensation, false, 'ignored exposure must be disabled');
    assert.equal(state.exposureCompensation, null, 'must not claim hardware exposure changed');
    assert.equal(state.brightness, 50, 'must report the unchanged brightness');
    assert.ok(!track.appliedHistory.some(c => c.advanced?.some(a => 'brightness' in a)), 'darkness must not touch it');
    assert.equal(state.capabilities.nativeScreenBrightness, false);
    assert.ok(state.screenFill > 0.5, 'must fall back cleanly to screen fill');
    api.stop();
});

test('preserves exposure when brightness fails individually and keeps working exposure', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(250) });
    const track = h.makeTrack({
        capabilities: {
            exposureCompensation: { min: -2, max: 2, step: 0.5 },
            brightness: { min: 0, max: 100, step: 10 },
        },
        settings: { exposureCompensation: 0, brightness: 100 },
        async onApply(next, settings) {
            const last = next.advanced[next.advanced.length - 1];
            if ('brightness' in last) throw new Error('brightness unsupported');
            if (typeof last.exposureCompensation === 'number') settings.exposureCompensation = last.exposureCompensation;
        },
    });
    const stream = h.makeStream(track);
    h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    api.start(stream);

    await h.advance(5000);
    const state = api.getState();
    assert.equal(state.capabilities.exposureCompensation, true);
    assert.equal(state.capabilities.brightness, false);
    assert.ok(state.exposureCompensation <= -0.5);
    api.stop();
});

test('lock freezes updates, settle awaits in-flight hardware work, and stop restores state cleanly', async () => {
    let resolveApply;
    const nativeCleared = [];
    const h = createHarness({
        initialPixels: makeSolidRgb(20),
        nativeBridge: {
            setScreenBrightness: () => true,
            clearScreenBrightness: () => nativeCleared.push(true),
        },
    });
    let applyCount = 0;
    const track = h.makeTrack({
        capabilities: { exposureCompensation: { min: -2, max: 2, step: 0.25 } },
        settings: { exposureCompensation: 0 },
        async onApply(next, settings) {
            applyCount++;
            if (applyCount === 1) {
                await new Promise(r => { resolveApply = r; });
            }
            const last = next.advanced[next.advanced.length - 1];
            if (typeof last.exposureCompensation === 'number') settings.exposureCompensation = last.exposureCompensation;
        },
    });
    const stream = h.makeStream(track);
    h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    api.start(stream);
    await h.advance(200);
    api.lock(true);
    const lockedBoost = api.getState().boost;
    assert.ok(resolveApply, 'expected first hardware applyConstraints in flight');

    let settled = false;
    const settlePromise = api.settle().then(() => { settled = true; });
    await h.flushMicrotasks();
    assert.equal(settled, false);
    resolveApply();
    await h.flushMicrotasks();
    h.flushRaf();
    await h.flushMicrotasks();
    h.flushRaf();
    await settlePromise;
    assert.equal(settled, true);

    await h.advance(1000);
    assert.equal(api.getState().boost, lockedBoost, 'boost must remain frozen while locked');

    api.lock(false);
    await h.advance(1200);
    assert.ok(api.getState().boost > lockedBoost);

    // Visibility hide suspends fill & native brightness; returning resumes.
    h.doc.hidden = true;
    h.doc.dispatch('visibilitychange');
    assert.equal(h.getFill().hidden, true);
    assert.equal(api.getState().suspended, true);

    h.doc.hidden = false;
    h.doc.dispatch('visibilitychange');
    assert.equal(api.getState().suspended, false);

    // Stop restores exposure baseline and clears active state.
    api.stop();
    await h.flushMicrotasks();
    assert.equal(api.getState().active, false);
    assert.equal(h.getFill().hidden, true);
    assert.equal(track.currentSettings.exposureCompensation, 0);
    assert.ok(nativeCleared.length >= 1);
});

test('track ended and pagehide stop lighting without leaking fill or native brightness', async () => {
    let cleared = 0;
    const h = createHarness({
        initialPixels: makeSolidRgb(15),
        nativeBridge: {
            setScreenBrightness: () => true,
            clearScreenBrightness: () => { cleared++; },
        },
    });
    const track = h.makeTrack({ applyConstraints: false });
    const stream = h.makeStream(track);
    h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    api.start(stream);
    await h.advance(1500);
    assert.equal(h.getFill().hidden, false);

    track.end();
    assert.equal(api.getState().active, false);
    assert.equal(h.getFill().hidden, true);
    assert.ok(cleared >= 1);

    const track2 = h.makeTrack({ applyConstraints: false });
    const stream2 = h.makeStream(track2);
    h.attachVideo(stream2);
    api.start(stream2);
    await h.advance(1500);
    assert.equal(h.getFill().hidden, false);

    h.win.dispatch('pagehide');
    assert.equal(api.getState().active, false);
    assert.equal(h.getFill().hidden, true);
});

test('scopes fill light strictly to camera preview bezel and caps maximum glare opacity', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(15) });
    const docAttrs = new Map();
    h.doc.documentElement = {
        setAttribute(k, v) { docAttrs.set(k, String(v)); },
        removeAttribute(k) { docAttrs.delete(k); },
        getAttribute(k) { return docAttrs.get(k) ?? null; },
    };
    const stageAttrs = new Map();
    const stage = {
        getBoundingClientRect: () => ({ top: 64, left: 16, width: 340, height: 260 }),
        setAttribute(k, v) { stageAttrs.set(k, String(v)); },
        removeAttribute(k) { stageAttrs.delete(k); },
    };
    const track = h.makeTrack({ applyConstraints: false });
    const stream = h.makeStream(track);
    const video = h.attachVideo(stream);

    const api = CameraLighting.mount(h.root);
    api.start(stream, { video, stage });
    await h.advance(4500);

    const state = api.getState();
    const fill = h.getFill();
    assert.ok(state.screenFill > 0.5 && state.screenFill <= constants.MAX_SCREEN_FILL,
        `expected capped screenFill <= ${constants.MAX_SCREEN_FILL}, got ${state.screenFill}`);
    assert.equal(fill.classList.contains('is-stage-bezel'), true);
    assert.equal(fill.style.getPropertyValue('--camera-fill-top'), '64px');
    assert.equal(fill.style.getPropertyValue('--camera-fill-width'), '340px');
    assert.equal(docAttrs.get('data-camera-fill-active'), '1');
    assert.equal(stageAttrs.get('data-camera-fill-active'), '1');

    api.stop();
    assert.equal(docAttrs.has('data-camera-fill-active'), false);
    assert.equal(stageAttrs.has('data-camera-fill-active'), false);
    assert.equal(fill.classList.contains('is-stage-bezel'), false);
});

// One physical camera: every track and clone changes the same settings, which outlast the page.
function makeSharedCamera(h, settings) {
    const open = [];
    const makeOne = () => {
        const track = h.makeTrack({
            capabilities: { brightness: { min: -64, max: 64, step: 1 } },
            settings: { deviceId: 'cam-1' },
            onApply(next) {
                if (track.readyState === 'ended') throw new Error('InvalidStateError');
                const last = next.advanced[next.advanced.length - 1];
                if (typeof last.brightness === 'number') settings.brightness = last.brightness;
            },
        });
        track.getSettings = () => ({ deviceId: 'cam-1', ...settings });
        track.stop = () => { track.readyState = 'ended'; };
        track.clone = () => makeOne();
        open.push(track);
        return track;
    };
    return { open: makeOne, live: () => open.filter(track => track.readyState === 'live').length };
}

test('a dark room never raises the camera brightness, which only washes the picture out', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(20) });
    const settings = { brightness: 0 };
    const camera = makeSharedCamera(h, settings);
    const api = CameraLighting.mount(h.root);
    const track = camera.open();
    const stream = h.makeStream(track);
    h.attachVideo(stream);
    api.start(stream);
    await h.advance(5000);
    assert.equal(settings.brightness, 0);
    assert.ok(api.getState().screenFill > 0.5, 'the screen must light the face instead');
    api.stop();
    for (const boost of [0.3, 0.7, 1]) {
        for (const exposureRange of [null, { min: -2, max: 2, step: 0.25, span: 4 }]) {
            const { brightnessTarget } = computeAllocation(boost, {
                exposureRange, baseExposure: 0, brightnessRange: { min: -64, max: 64, step: 1, span: 128 }, baseBrightness: 0,
            });
            assert.equal(brightnessTarget, 0);
        }
    }
});

test('a brightness left raised by an earlier version is put back during the scan and stays back', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(20) });
    const saved = new Map([['camera-light-baseline:cam-1', JSON.stringify({ brightness: 5 })]]);
    h.win.localStorage = {
        getItem: key => (saved.has(key) ? saved.get(key) : null),
        setItem: (key, value) => saved.set(key, String(value)),
        removeItem: key => saved.delete(key),
    };
    const settings = { brightness: 25 };
    const camera = makeSharedCamera(h, settings);
    const api = CameraLighting.mount(h.root);
    const track = camera.open();
    const stream = h.makeStream(track);
    h.attachVideo(stream);
    api.start(stream);
    await h.advance(4000);
    assert.equal(settings.brightness, 5, 'the scan itself must not use the washed-out setting');
    api.stop();
    track.stop();
    await h.flushMicrotasks();
    await h.advance(2000);
    assert.equal(settings.brightness, 5);
    assert.equal(camera.live(), 0, 'the camera must be fully off');
});

test('the camera gets its own brightness back even when the page closes it straight after a scan', async () => {
    const h = createHarness({ initialPixels: makeSolidRgb(250) });
    const settings = { brightness: 40 };
    const camera = makeSharedCamera(h, settings);
    const api = CameraLighting.mount(h.root);
    for (let scan = 0; scan < 3; scan++) {
        const track = camera.open();
        const stream = h.makeStream(track);
        h.attachVideo(stream);
        api.start(stream);
        await h.advance(6000);
        assert.ok(settings.brightness < 40, 'a glaring scene must still trim the brightness');
        api.stop();
        track.stop();
        await h.flushMicrotasks();
        await h.flushMicrotasks();
        await h.advance(2000);
        assert.equal(settings.brightness, 40, 'scan ' + (scan + 1) + ' must not leave the camera changed');
        assert.equal(camera.live(), 0, 'the camera must be fully off');
    }
});

function roomLightScan(luma, { fine = true, width = 1440, surround = true } = {}) {
    const h = createHarness({ initialPixels: makeSolidRgb(luma) });
    const page = new Map();
    h.doc.documentElement = { setAttribute: (k, v) => page.set(k, v), removeAttribute: k => page.delete(k) };
    h.win.matchMedia = query => ({ matches: query === '(pointer: fine)' && fine });
    h.win.innerWidth = width;
    const api = CameraLighting.mount(h.root);
    const stream = h.makeStream(h.makeTrack());
    h.attachVideo(stream);
    const start = () => api.start(stream, surround
        ? { surround: { getBoundingClientRect: () => ({ top: 90, left: 480, width: 480, height: 700 }) } } : undefined);
    start();
    return { h, api, start, lit: () => page.has('data-camera-room-light') };
}

test('a computer lights the page around the scan window before the picture gets too dim', async () => {
    const { h, api, lit } = roomLightScan(92);
    await h.advance(1000);
    assert.equal(api.getState().roomLight, true);
    assert.equal(lit(), true);
    const light = h.bodyChildren.find(el => el.className === 'camera-room-light');
    assert.equal(light.style.getPropertyValue('--room-light-left'), '480px');
    h.setScene(150);
    await h.advance(3000);
    assert.equal(lit(), true, 'the light stays on once it is working');
    api.stop();
    assert.equal(lit(), false, 'the page goes back to normal when the camera closes');
});

test('the page light stays off in good light, on phones and small windows, and on pages that do not ask for it', async () => {
    for (const [luma, options] of [[140, {}], [92, { fine: false }], [92, { width: 700 }], [92, { surround: false }]]) {
        const { h, api, lit } = roomLightScan(luma, options);
        await h.advance(3000);
        assert.equal(lit(), false, JSON.stringify([luma, options]));
        api.stop();
    }
});

test('the page light stays on while the webcam adapts to it', async () => {
    // A recorded scan: the face glared for under a second before the camera lowered its exposure.
    const { h, api, lit } = roomLightScan(62);
    await h.advance(700);
    assert.equal(lit(), true);
    assert.equal(api.getState().roomLightSettling, true);
    h.setScene(250);
    await h.advance(1000);
    assert.equal(lit(), true, 'a moment of glare must not switch the light off');
    h.setScene(140);
    await h.advance(4000);
    assert.equal(lit(), true);
    assert.equal(api.getState().roomLightLevel, 1);
    assert.equal(api.getState().roomLightSettling, false);
    api.stop();
});

test('a page light that keeps glaring gets softer first, then switches off until the next scan', async () => {
    const { h, api, start, lit } = roomLightScan(92);
    await h.advance(1000);
    h.setScene(250);
    await h.advance(2400);
    assert.equal(lit(), true);
    assert.equal(api.getState().roomLightLevel, 0.6);
    const light = h.bodyChildren.find(el => el.className === 'camera-room-light');
    assert.equal(light.style.getPropertyValue('--room-light-level'), '0.6');
    await h.advance(6000);
    assert.equal(lit(), false);
    h.setScene(80);
    await h.advance(4000);
    assert.equal(lit(), false);
    start();
    await h.advance(1000);
    assert.equal(lit(), true);
    assert.equal(api.getState().roomLightLevel, 1);
    api.stop();
});
