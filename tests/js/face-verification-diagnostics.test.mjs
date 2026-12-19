import test from 'node:test';
import assert from 'node:assert/strict';
import { createFaceVerificationDiagnostics } from '../../resources/js/face-guidance-diagnostics.js';

test('verification diagnostics are opt-in, bounded and record each attempt once', () => {
    assert.equal(createFaceVerificationDiagnostics().snapshot(), null);
    let time = 100;
    const diagnostics = createFaceVerificationDiagnostics(true, () => time);
    const first = diagnostics.begin('login', 50);
    first('verified');
    first('error');
    for (let i = 0; i < 60; i++) {
        const finish = diagnostics.begin('login', time - 10);
        time++;
        finish(i % 2 ? 'verified' : 'rejected');
    }
    diagnostics.begin('attendance', time - 20)('cancelled');
    diagnostics.begin('unknown', 0)('verified');
    diagnostics.begin('login', NaN)('verified');
    const snapshot = diagnostics.snapshot();
    assert.equal(snapshot.login_subsequent.count, 49);
    assert.equal(snapshot.login_subsequent.medianMs, 11);
    assert.equal(snapshot.login_subsequent.outcomes.verified + snapshot.login_subsequent.outcomes.rejected, 49);
    assert.equal(snapshot.attendance_first_observed.outcomes.cancelled, 1);
    assert.equal(snapshot.attendance_first_observed.p95Ms, 20);
    diagnostics.clear();
    assert.deepEqual(diagnostics.snapshot(), {});
    diagnostics.begin('login', time - 2)('error');
    assert.equal(diagnostics.snapshot().login_first_observed.count, 1);
});

test('invalid outcomes and clocks do not add biometric or timing records', () => {
    const diagnostics = createFaceVerificationDiagnostics(true, () => 10);
    const finish = diagnostics.begin('login', 5);
    finish('unexpected');
    finish('verified');
    diagnostics.begin('attendance', 20)('error');
    assert.deepEqual(Object.keys(diagnostics.snapshot()), ['login_first_observed']);
    assert.equal(diagnostics.snapshot().login_first_observed.medianMs, 5);
});
