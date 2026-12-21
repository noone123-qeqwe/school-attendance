// Shared by account enrollment, login, attendance and local peer verification.
export function createCaptureControls(after, video) {
    if (!after) return null;
    const panel = document.createElement('div');
    panel.className = 'face-sample-controls';
    const row = document.createElement('div');
    row.className = 'face-sample-checks';
    const labels = ['Position', 'Light', 'Focus', 'Steady'];
    const checks = labels.map(label => {
        const item = document.createElement('span');
        item.textContent = label;
        row.append(item);
        return item;
    });
    const actions = document.createElement('div');
    actions.className = 'face-sample-actions';
    const secondary = document.createElement('button'), primary = document.createElement('button');
    secondary.type = primary.type = 'button';
    secondary.textContent = 'Use manual capture';
    primary.textContent = 'Capture';
    primary.hidden = true;
    actions.append(secondary, primary);
    panel.append(row, actions);
    after.after(panel);
    const box = video.parentElement;
    const fitOval = () => {
        const { videoWidth: w, videoHeight: h } = video;
        const short = Math.min(w, h) * Math.min(video.clientWidth / w, video.clientHeight / h);
        if (Number.isFinite(short) && short > 0) box.style.setProperty('--sample-oval', Math.round(short * .6) + 'px');
    };
    const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(fitOval) : null;
    observer?.observe(video);
    video.addEventListener('resize', fitOval);
    fitOval();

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
        actions.hidden = capturing;
        primary.disabled = !stable;
        if (!stable) requested = false;
        const passed = [sample.positioned, sample.lit, !sample.message, stable];
        checks.forEach((item, i) => {
            const state = passed[i] ? 'ready' : 'pending';
            if (item.dataset.state === state) return;
            item.dataset.state = state;
            item.textContent = (passed[i] ? '✓ ' : '· ') + labels[i];
        });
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
        actions.hidden = false;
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
        observer?.disconnect();
        video.removeEventListener('resize', fitOval);
        box.style.removeProperty('--sample-oval');
        panel.remove();
    }
    return { update, review, get manual() { return manual; }, get requested() { return requested; }, dispose };
}
