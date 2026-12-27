// Shared by account enrollment, login, attendance and local peer verification.
import { getOvalBounds } from './face-capture-quality.js';
import { canShowOutline, createFaceOutline } from './face-outline.js';

export function createCaptureControls(after, video, { allowManual = true } = {}) {
    if (!after) return null;
    const panel = document.createElement('div');
    panel.className = 'face-sample-controls';
    const row = document.createElement('div');
    row.className = 'face-sample-checks';
    const labels = ['Position', 'Light', 'Focus', 'Steady'];
    // One dot for each picture. Hidden until the first one is taken.
    const dots = document.createElement('div');
    dots.className = 'face-sample-dots';
    dots.hidden = true;
    dots.setAttribute?.('aria-hidden', 'true');
    const checks = labels.map(label => {
        const item = document.createElement('span');
        item.textContent = label;
        row.append(item);
        return item;
    });
    const actions = document.createElement('div');
    actions.className = 'face-sample-actions';
    actions.dataset.capturing = '0';
    const secondary = document.createElement('button'), primary = document.createElement('button');
    secondary.type = primary.type = 'button';
    secondary.textContent = 'Use manual capture';
    primary.textContent = 'Capture';
    primary.hidden = true;
    actions.append(secondary, primary);
    if (allowManual) {
        panel.append(row, dots, actions);
    } else {
        panel.dataset.manualDisabled = '1';
        actions.hidden = true;
        panel.append(row, dots);
    }
    after.after(panel);
    const box = video.parentElement;
    // Older WebViews cannot hide the page's own oval (see face-sample-controls.css). They keep
    // it centred at the size used for validation. Everyone else gets the outline.
    const canFollow = canShowOutline();
    const mirrored = typeof getComputedStyle === 'function'
        && /^matrix(3d)?\(\s*-/.test(getComputedStyle(video).transform || '');
    const fitOval = () => {
        const { videoWidth: w, videoHeight: h, clientWidth: cw, clientHeight: ch } = video;
        if (!Number.isFinite(w) || !Number.isFinite(h) || w <= 0 || h <= 0 || !cw || !ch) return;
        const renderScale = Math.min(cw / w, ch / h);
        const renderedW = w * renderScale;
        const renderedH = h * renderScale;
        const oval = getOvalBounds(w, h);
        const pixelW = Math.round(oval.rx * 2 * renderedW);
        const pixelH = Math.round(oval.ry * 2 * renderedH);
        if (Number.isFinite(pixelW) && pixelW > 0 && Number.isFinite(pixelH) && pixelH > 0) {
            box.style.setProperty('--sample-oval-w', pixelW + 'px');
            box.style.setProperty('--sample-oval-h', pixelH + 'px');
            box.style.setProperty('--sample-oval', pixelW + 'px');
        }
    };
    const outline = canFollow ? createFaceOutline(video, mirrored) : null;
    const fit = outline ? outline.redraw : fitOval;
    const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(fit) : null;
    observer?.observe(video);
    video.addEventListener('resize', fit);
    video.addEventListener('loadedmetadata', fit);
    fit();

    // A check can outlast a phone's screen timeout. Browsers that cannot hold the screen on just carry on.
    let screenLock = null, closed = false;
    try {
        globalThis.navigator?.wakeLock?.request('screen').then(lock => {
            if (closed) lock.release().catch(() => {});
            else screenLock = lock;
        }).catch(() => {});
    } catch (_) {}

    let manual = false, requested = false;
    function toggle() {
        manual = !manual;
        requested = false;
        secondary.textContent = manual ? 'Use auto capture' : 'Use manual capture';
        primary.hidden = !manual;
    }
    function request() { requested = true; }
    function live() {
        row.hidden = false;
        primary.hidden = !manual;
        primary.textContent = 'Capture';
        primary.disabled = true;
        secondary.textContent = manual ? 'Use auto capture' : 'Use manual capture';
        primary.onclick = request;
        secondary.onclick = toggle;
        requested = false;
    }
    live();

    function update(sample, stable, capturing) {
        if (allowManual) {
            // Preserve container height via visibility instead of display:none so checklist below never jumps upward.
            actions.dataset.capturing = capturing ? '1' : '0';
            secondary.disabled = Boolean(capturing);
            primary.disabled = Boolean(capturing) || !stable;
        }
        if (!stable) requested = false;
        const passed = [Boolean(sample?.positioned), Boolean(sample?.lit), Boolean(sample?.sharp), Boolean(stable)];
        const isInvalid = sample?.state === 'invalid';
        // Point at one thing to fix at a time: the first check that has not passed.
        const next = passed.indexOf(false);
        checks.forEach((item, i) => {
            const state = passed[i] ? 'ready' : (isInvalid && i === 0 ? 'invalid' : 'pending');
            item.dataset.next = i === next ? '1' : '0';
            if (item.dataset.state === state) return;
            item.dataset.state = state;
            item.textContent = (passed[i] ? '✓ ' : '') + labels[i];
        });
    }

    function taken(done, total) {
        while (dots.children.length < total) dots.append(document.createElement('span'));
        [...dots.children].forEach((dot, i) => { dot.dataset.done = i < done ? '1' : '0'; });
        dots.hidden = !done;
        // The page already says the number in words, so this only adds a light tap on phones.
        if (done) { try { globalThis.navigator?.vibrate?.(done === total ? [12, 28, 18] : 12); } catch (_) {} }
    }

    function review(video, frame, signal, remaining, lighting) {
        signal.throwIfAborted();
        const preview = document.createElement('img');
        preview.alt = 'Captured sample for review';
        preview.className = 'face-sample-preview';
        const stream = video.srcObject;
        const tracks = stream.getVideoTracks();
        // Keep the same short-lived challenge for a retake. No live pixels
        // are delivered during review. Callers stop the stream on every exit.
        tracks.forEach(track => { track.enabled = false; });
        lighting?.stop();
        row.hidden = true;
        if (!actions.parentNode) panel.append(actions);
        actions.hidden = false;
        actions.dataset.capturing = '0';
        secondary.disabled = false;
        secondary.textContent = 'Retake';
        primary.hidden = false;
        primary.textContent = 'Confirm';
        primary.disabled = true;
        const url = typeof frame === 'string' ? frame : URL.createObjectURL(frame);
        box.classList.add('face-sample-review');
        box.append(preview);
        let cleanup = () => {};
        return new Promise((resolve, reject) => {
            const abort = () => reject(signal.reason || new DOMException('Aborted', 'AbortError'));
            const paused = () => { if (document.hidden) reject(new Error('Camera paused. Start a new scan.')); };
            const timer = setTimeout(() => reject(new Error('Review expired. Start a new scan.')), remaining);
            signal.addEventListener('abort', abort, { once: true });
            document.addEventListener('visibilitychange', paused);
            preview.onerror = () => reject(new Error('Could not display the sample. Please retry.'));
            preview.onload = () => {
                primary.disabled = false;
                secondary.focus({ preventScroll: true });
            };
            preview.src = url;
            secondary.onclick = () => resolve(false);
            primary.onclick = () => resolve(true);
            cleanup = () => {
                clearTimeout(timer);
                signal.removeEventListener('abort', abort);
                document.removeEventListener('visibilitychange', paused);
                preview.onload = preview.onerror = null;
                preview.removeAttribute('src');
                preview.remove();
                box.classList.remove('face-sample-review');
                if (typeof frame !== 'string') URL.revokeObjectURL(url);
            };
        }).finally(() => cleanup()).then(confirmed => {
            signal.throwIfAborted();
            if (document.hidden || tracks.some(track => track.readyState === 'ended')) throw new Error('Camera paused. Start a new scan.');
            if (!confirmed) {
                tracks.forEach(track => { track.enabled = true; });
                lighting?.start(stream);
                live();
            }
            return confirmed;
        });
    }
    function dispose() {
        closed = true;
        screenLock?.release().catch(() => {});
        screenLock = null;
        observer?.disconnect();
        video.removeEventListener('resize', fit);
        video.removeEventListener('loadedmetadata', fit);
        outline?.dispose();
        for (const name of ['--sample-oval', '--sample-oval-w', '--sample-oval-h']) box.style.removeProperty(name);
        panel.remove();
    }
    return { update, taken, review, outline, get manual() { return allowManual && manual; }, get requested() { return allowManual && requested; }, dispose };
}
