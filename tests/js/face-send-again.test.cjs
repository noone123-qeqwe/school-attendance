const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// The part of the check-in page that decides what happens with a finished face check that was not accepted yet.
const source = readFileSync(path.join(__dirname, '../../public/js/qr-verify.js'), 'utf8');
const part = (from, to) => source.slice(source.indexOf(from), source.indexOf(to, source.indexOf(from)));
const code = part('// A finished face check that has not been', 'function closeFaceStream()')
    + part('function resetFaceSubmission()', "window.addEventListener('pagehide'")
    + part('function scanAgainLink(', 'function showFaceInstead(');

function page() {
    const elements = {}, shown = [], sent = [];
    const context = {
        clock: 0, performance: { now: () => context.clock }, AbortController,
        document: {
            getElementById: id => elements[id] ||= { id, style: {}, dataset: {}, hidden: false },
            querySelectorAll: () => [],
        },
        __QR_CFG__: { routes: { scan: '/scan' } }, faceGuidanceModulePromise: null, faceAttempt: null, faceSubmitting: false,
        stopCamera() {}, revealStatusHeader() {}, setIcon() {}, hideMsg() {}, setCameraStatus() {},
        showMsg: (type, text, icon, link) => shown.push({ text, link }),
        submitAttendance: async payload => { sent.push(payload); },
    };
    vm.createContext(context);
    vm.runInContext(code, context);
    context.unsentFaceCheck = { until: 100000, payload: { face_challenge: 'finished' } };
    return { context, elements, shown, sent };
}

test('a finished face check is kept when the internet drops, and can be sent again', async () => {
    const { context, elements, sent } = page();
    context.handleFaceError('No internet.', null, true);
    assert.equal(elements.vTitle.textContent, 'Not Sent Yet');
    assert.match(elements.retryFpBtn.innerHTML, /Send again/);
    await elements.retryFpBtn.onclick();
    assert.deepEqual(sent, [{ face_challenge: 'finished' }]);
});

test('after too long only a new scan is offered', async () => {
    const { context, elements, shown, sent } = page();
    context.handleFaceError('No internet.', null, true);
    context.clock = 100001;
    elements.retryFpBtn.onclick();
    assert.equal(sent.length, 0);
    assert.match(shown.at(-1).text, /new scan/);
    assert.equal(elements.btnRetryFace.hidden, false);
});

test('a refused check is never sent again', () => {
    const { context, elements } = page();
    context.handleFaceError('Face did not match.', 'BIOMETRIC_MISMATCH');
    assert.equal(context.canSendAgain(), false);
    assert.equal(elements.btnRetryFace.hidden, false);
});

test('the camera is not offered when it cannot help', () => {
    for (const code of ['SCAN_EXPIRED', 'CLASS_ENDED', 'FACE_ATTEMPTS_EXHAUSTED']) {
        const { context, elements, shown } = page();
        context.handleFaceError('Reason.', code);
        assert.equal(elements.btnRetryFace.hidden, true, code);
        assert.equal(shown.at(-1).link?.href, code === 'SCAN_EXPIRED' ? '/scan' : undefined);
    }
});
