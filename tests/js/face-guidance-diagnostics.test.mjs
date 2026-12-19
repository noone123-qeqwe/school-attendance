import test from 'node:test';
import assert from 'node:assert/strict';
import { createFaceDiagnostics } from '../../resources/js/face-guidance-diagnostics.js';

test('diagnostics are disabled unless explicitly enabled', () => {
    const diagnostics = createFaceDiagnostics();
    diagnostics.record({ completed: true, cameraMs: 12 });
    assert.equal(diagnostics.snapshot(), null);
});

test('local summaries are bounded and exclude unrelated data', () => {
    const diagnostics = createFaceDiagnostics(true);
    for (let i = 0; i < 55; i++) {
        diagnostics.record({ completed: i % 2 === 0, cameraMs: i, analysisMs: [1, NaN, -2, 3],
            captureMs: 20, encodeMs: [2], identifier: 'excluded', frame: 'excluded' });
    }
    const snapshot = diagnostics.snapshot();
    assert.equal(snapshot.attempts, 50);
    assert.equal(snapshot.cameraMs.medianMs, 29.5);
    assert.equal(snapshot.analysisMs.count, 100);
    assert.equal(snapshot.analysisMs.p95Ms, 3);
    assert.equal(JSON.stringify(snapshot).includes('excluded'), false);
    diagnostics.clear();
    assert.equal(diagnostics.snapshot().attempts, 0);
});
