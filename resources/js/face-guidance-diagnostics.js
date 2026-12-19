// Local-only, bounded timing summaries. No frames, account identifiers or
// recognition scores are retained or transmitted.
export function createFaceDiagnostics(enabled = false) {
    const attempts = [];
    const metrics = ['cameraMs', 'captureMs', 'analysisMs', 'encodeMs'];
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
            attempts.push(clean);
            if (attempts.length > 50) attempts.shift();
        },
        snapshot() {
            if (!enabled) return null;
            const result = { attempts: attempts.length, completed: attempts.filter(a => a.completed).length };
            for (const key of metrics) result[key] = summary(attempts.flatMap(a => a[key]));
            return result;
        },
        clear() { attempts.length = 0; },
    };
}
