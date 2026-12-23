// Local-only, bounded timing summaries. No frames, account identifiers or
// recognition scores are retained or transmitted.
export function createFaceDiagnostics(enabled = false) {
    const attempts = [];
    const metrics = ['cameraMs', 'captureMs', 'analysisMs', 'encodeMs'];
    const executionKeys = { profiles: ['baseline', 'lightweight', 'balanced', 'high'],
        gpu: ['selected', 'rejected', 'unavailable', 'fallbackNoDetection', 'fallbackError', 'fallbackPressure'] };
    const cleanExecution = value => Object.fromEntries(Object.entries(executionKeys).map(([group, keys]) =>
        [group, Object.fromEntries(keys.map(key => [key, Number.isSafeInteger(value?.[group]?.[key])
            ? Math.max(0, Math.min(10000, value[group][key])) : 0]))]));
    const summary = values => {
        if (!values.length) return null;
        const sorted = [...values].sort((a, b) => a - b);
        const middle = Math.floor(sorted.length / 2);
        const median = sorted.length % 2 ? sorted[middle] : (sorted[middle - 1] + sorted[middle]) / 2;
        return { count: sorted.length, medianMs: Math.round(median * 100) / 100,
            p95Ms: Math.round(sorted[Math.ceil(sorted.length * .95) - 1] * 100) / 100 };
    };
    return {
        record(attempt) {
            if (!enabled) return;
            const clean = { completed: attempt.completed === true };
            for (const key of metrics) {
                const values = Array.isArray(attempt[key]) ? attempt[key] : [attempt[key]];
                clean[key] = values.filter(v => Number.isFinite(v) && v >= 0).slice(0, 256);
            }
            clean.execution = cleanExecution(attempt.execution);
            attempts.push(clean);
            if (attempts.length > 50) attempts.shift();
        },
        snapshot() {
            if (!enabled) return null;
            const result = { attempts: attempts.length, completed: attempts.filter(a => a.completed).length };
            for (const key of metrics) result[key] = summary(attempts.flatMap(a => a[key]));
            result.execution = cleanExecution();
            for (const attempt of attempts) for (const [group, keys] of Object.entries(executionKeys)) {
                for (const key of keys) result.execution[group][key] += attempt.execution[group][key];
            }
            return result;
        },
        clear() { attempts.length = 0; },
    };
}

// End-to-end timings stay in memory and contain no account or biometric data.
export function createFaceVerificationDiagnostics(enabled = false, now = () => performance.now()) {
    const attempts = [];
    const seen = new Set();
    const outcomes = ['verified', 'rejected', 'error', 'cancelled', 'already_recorded'];
    return {
        begin(kind, startedAt) {
            if (!enabled || !['login', 'attendance'].includes(kind) || !Number.isFinite(startedAt)) return () => {};
            const phase = seen.has(kind) ? 'subsequent' : 'first_observed';
            seen.add(kind);
            let finished = false;
            return outcome => {
                if (finished || !outcomes.includes(outcome)) return;
                finished = true;
                const elapsedMs = now() - startedAt;
                if (!Number.isFinite(elapsedMs) || elapsedMs < 0) return;
                attempts.push({ kind, phase, outcome, elapsedMs });
                if (attempts.length > 50) attempts.shift();
            };
        },
        snapshot() {
            if (!enabled) return null;
            const groups = {};
            for (const kind of ['login', 'attendance']) for (const phase of ['first_observed', 'subsequent']) {
                const rows = attempts.filter(a => a.kind === kind && a.phase === phase);
                if (!rows.length) continue;
                const times = rows.map(a => a.elapsedMs).sort((a, b) => a - b);
                const middle = Math.floor(times.length / 2);
                const median = times.length % 2 ? times[middle] : (times[middle - 1] + times[middle]) / 2;
                groups[`${kind}_${phase}`] = { count: rows.length, medianMs: Math.round(median * 100) / 100,
                    p95Ms: Math.round(times[Math.ceil(times.length * .95) - 1] * 100) / 100,
                    outcomes: Object.fromEntries(outcomes.map(o => [o, rows.filter(a => a.outcome === o).length])) };
            }
            return groups;
        },
        clear() { attempts.length = 0; seen.clear(); },
    };
}
