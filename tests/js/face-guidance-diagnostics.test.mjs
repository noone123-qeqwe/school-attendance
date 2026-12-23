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

test('execution diagnostics retain only bounded profile and fallback counts', () => {
    const diagnostics = createFaceDiagnostics(true);
    diagnostics.record({ completed: true, execution: { profiles: { high: 4, lightweight: 3, private: 9 },
        gpu: { selected: 1, fallbackPressure: 1, rejected: -2, unavailable: Infinity, identifier: 'excluded' } } });
    diagnostics.record({ execution: { profiles: { baseline: 2, balanced: 20000 }, gpu: { fallbackError: 1 } } });
    const { execution } = diagnostics.snapshot();
    assert.deepEqual(execution.profiles, { baseline: 2, lightweight: 3, balanced: 10000, high: 4 });
    assert.equal(execution.gpu.selected, 1);
    assert.equal(execution.gpu.fallbackPressure, 1);
    assert.equal(execution.gpu.fallbackError, 1);
    assert.equal(execution.gpu.rejected, 0);
    assert.equal(execution.gpu.unavailable, 0);
    assert.equal(JSON.stringify(execution).includes('excluded'), false);
});
