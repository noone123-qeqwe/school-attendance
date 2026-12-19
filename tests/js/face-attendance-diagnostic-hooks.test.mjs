import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/qr-verify.js', import.meta.url), 'utf8');
const start = source.indexOf('async function submitAttendance(');
const end = source.indexOf('function startBiometric()', start);
assert.ok(start >= 0 && end > start);

async function submit() {
    let request;
    const elements = new Map();
    const element = id => {
        if (!elements.has(id)) elements.set(id, { textContent: '', style: {}, value: '' });
        return elements.get(id);
    };
    class Request {
        constructor() { request = this; }
        open() {}
        setRequestHeader() {}
        send() {}
    }
    const noop = () => {};
    const context = {
        XMLHttpRequest: Request, GPS_VERIFICATION_ENABLED: false, RADIUS_METERS: 0,
        QR_TOKEN: 'fixture', __QR_CFG__: { routes: {} },
        document: { getElementById: element },
        window: { getOrCreateDeviceKey: () => '', location: {} },
        sessionStorage: { removeItem: noop }, getVerifyCsrfToken: () => 'fixture',
        setCameraStatus: noop, setStep: noop, showMsg: noop, stopCamera: noop,
        handleFaceError: noop, showFpError: noop, setTimeout: noop,
    };
    const run = runInNewContext(source.slice(start, end) + '\nsubmitAttendance', context);
    const outcomes = [];
    await run({ biometric_method: 'face', face_challenge: 'fixture', live_frames: [] },
        undefined, outcome => outcomes.push(outcome));
    return { request, outcomes };
}

test('attendance records the server outcome without changing the request flow', async () => {
    for (const [status, body, expected] of [
        [200, { success: true, face_verified: true }, 'verified'],
        [200, { success: true, face_verified: false }, 'already_recorded'],
        [422, { success: false }, 'rejected'],
        [503, { success: false }, 'error'],
    ]) {
        const { request, outcomes } = await submit();
        request.status = status;
        request.responseText = JSON.stringify(body);
        request.onload();
        assert.deepEqual(outcomes, [expected]);
    }
});

test('attendance records malformed responses, network failure and cancellation', async () => {
    const malformed = await submit();
    malformed.request.status = 200;
    malformed.request.responseText = '{';
    malformed.request.onload();
    assert.deepEqual(malformed.outcomes, ['error']);
    const network = await submit();
    network.request.onerror();
    assert.deepEqual(network.outcomes, ['error']);
    const aborted = await submit();
    aborted.request.onabort();
    assert.deepEqual(aborted.outcomes, ['cancelled']);
});
