// Asks face-landmark-worker.js for face points. When the worker cannot start or stops answering,
// `fallback()` gives the model that runs in the page, which does the same check more slowly for the eye.

export function canUseLandmarkWorker(scope = globalThis) {
    return typeof scope.Worker === 'function' && typeof scope.OffscreenCanvas === 'function'
        && typeof scope.createImageBitmap === 'function'
        // A second copy of the runtime is too much for phones with little memory.
        && !(scope.navigator?.deviceMemory <= 2);
}

// A classic worker, because the face runtime loads itself with importScripts().
const startWorker = () => new Worker(new URL('./face-landmark-worker.js', import.meta.url));

export async function createLandmarkClient({ createWorker = startWorker, runtime, options, transfer = [], fallback, startMs = 8000, answerMs = 4000,
    toBitmap = image => createImageBitmap(image) }) {
    let worker = null, spare = null, nextId = 0, closed = false;
    const waiting = new Map();
    const stop = () => {
        worker?.terminate();
        worker = null;
        const open = [...waiting.values()];
        waiting.clear();
        open.forEach(settle => settle(null));
    };
    const useSpare = () => spare ||= Promise.resolve().then(fallback).catch(error => { spare = null; throw error; });

    try {
        worker = createWorker();
        await new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(new Error('No answer')), startMs);
            worker.onerror = () => { clearTimeout(timer); reject(new Error('Worker failed')); };
            worker.onmessage = ({ data }) => {
                clearTimeout(timer);
                if (data.ready) resolve();
                else reject(new Error(data.error));
            };
            if (transfer.length) worker.postMessage({ start: { runtime, options } }, transfer);
            else worker.postMessage({ start: { runtime, options } });
        });
        worker.onerror = stop;
        worker.onmessage = ({ data }) => {
            const settle = waiting.get(data.id);
            waiting.delete(data.id);
            settle?.(data.result || null);
        };
    } catch (_) {
        stop();
        return useSpare();
    }

    async function ask(image) {
        const bitmap = await toBitmap(image);
        if (!worker) { bitmap.close?.(); return null; }
        const id = ++nextId;
        return new Promise(resolve => {
            const timer = setTimeout(stop, answerMs);
            waiting.set(id, result => { clearTimeout(timer); resolve(result); });
            worker.postMessage({ id, image: bitmap }, [bitmap]);
        });
    }
    return {
        // False once the page has to do the work itself.
        get remote() { return Boolean(worker); },
        async detect(image) {
            const result = worker ? await ask(image).catch(() => null) : null;
            if (result) return result;
            // Closed while asking. Do not load the other model for nobody.
            if (closed) throw new DOMException('Closed', 'AbortError');
            if (worker) stop();
            return (await useSpare()).detect(image);
        },
        close() {
            closed = true;
            stop();
            spare?.then(model => model.close()).catch(() => {});
        },
    };
}
