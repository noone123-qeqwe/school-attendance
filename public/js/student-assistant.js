(() => {
    const panel = document.querySelector('[data-assistant-qr]');
    if (!panel) return;

    const find = (name) => panel.querySelector(`[data-qr-${name}]`);
    const canvas = find('canvas');
    const placeholder = find('placeholder');
    const status = find('status');
    const message = find('message');
    const countdownRow = find('countdown-row');
    const countdown = find('countdown');
    const generatorRow = find('generator-row');
    const generator = find('generator');
    const error = find('error');
    const retryButton = find('retry');
    const replaceButton = find('replace');
    const confirmation = find('confirm');
    const cancelButton = find('cancel');
    const confirmButton = find('confirm-replace');
    const sessionEnd = document.querySelector('[data-assistant-session-end]');
    const monitorRoot = document.getElementById('liveAttendanceMonitor');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const timeFormat = new Intl.DateTimeFormat(document.documentElement.lang || 'en', {
        timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit'
    });
    let endsAt = Number(panel.dataset.sessionEndsAt) * 1000;
    let expiresAt = 0;
    let tokenId = null;
    let pending = null;
    let stopped = false;
    let state = 'connecting';
    let pollTimer;
    let tickTimer;

    const states = {
        connecting: ['Connecting', 'pending', 'Getting the check-in code…'],
        updating: ['Refreshing', 'pending', 'Preparing a new code…'],
        ready: ['Ready to scan', 'approved', 'Ask classmates to scan this QR with their own device.'],
        offline: ['Offline', 'pending', 'Reconnect to the internet to show the check-in code.'],
        unavailable: ['Connection issue', 'pending', 'The attendance service is unavailable. Try again.'],
        ended: ['Session ended', 'dismissed', 'Return to Assigned classes to find another session.'],
        denied: ['Access ended', 'dismissed', 'Your access to this session has ended. Return to Assigned classes.'],
        signedOut: ['Sign-in required', 'dismissed', 'Sign in again to reopen the attendance session.'],
    };

    const endDialog = document.querySelector('[data-assistant-end]');
    const donePanel = document.querySelector('[data-assistant-done]');
    const mePanel = document.querySelector('[data-assistant-me]');
    const page = document.querySelector('[data-assistant-live]');
    // Without this the QR would be out of reach on a phone whose camera or location does not work.
    let seesClass = !page?.classList.contains('is-before-check-in');
    mePanel?.querySelector('[data-see-class]').addEventListener('click', () => {
        seesClass = true;
        page.classList.remove('is-before-check-in');
        monitorRoot?.querySelector('[data-lam-qr-toggle-btn]')?.focus();
    });
    const leaveButton = mePanel?.querySelector('[data-leave-ask]');
    let leaveRequested = mePanel?.dataset.requested === '1';
    let mayLeave = false;
    let leaveConfirming = false;

    async function send(url) {
        const response = await fetch(url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        });
        const data = await response.json().catch(() => null);
        if (!response.ok || !data?.success) throw new Error(data?.message || 'Please check your connection and try again.');
        return data;
    }

    /** The assistant's own attendance. The teacher decides about leaving; until then their location is still checked. */
    function showMe(students) {
        if (!mePanel) return;
        const me = students.find((student) => Number(student.id) === Number(mePanel.dataset.studentId));
        const canAsk = mePanel.dataset.canAsk === '1';
        const present = me && ['Present', 'Late'].includes(me.raw_status);
        const waiting = me && ['Absent', 'Missing'].includes(me.raw_status);
        if (!mayLeave) leaveConfirming = false;

        let title = 'You are checked in';
        let text = 'Your attendance is saved.';
        if (waiting) {
            title = 'Check in first';
            text = 'Do this before your classmates start scanning. You will come back here to show the QR.';
        } else if (me?.raw_status === 'Escaped') {
            title = 'You are marked Escaped';
            text = 'You were outside the room too long. If this is wrong, ask your teacher to correct it.';
        } else if (me?.released) {
            title = 'You may leave now';
            text = 'Your attendance is saved, and the class stays open.';
        } else if (present && canAsk) {
            text = mayLeave
                ? 'Your teacher allows you to leave early today. Tap Leave early before you go.'
                : (leaveRequested
                    ? 'Your teacher was asked. Stay in the room until this says you may leave.'
                    : 'Stay in the room. If you need to go before the class ends, ask your teacher first.');
        }
        mePanel.hidden = stopped || !(waiting || present || me?.raw_status === 'Escaped');
        const put = (name, value) => {
            const line = mePanel.querySelector(name);
            if (line.textContent !== value) line.textContent = value;
        };
        put('[data-me-title]', title);
        put('[data-me-text]', text);
        mePanel.querySelector('[data-me-check-in]').hidden = !waiting;
        page.classList.toggle('is-before-check-in', Boolean(waiting) && !seesClass && !stopped);
        leaveButton.hidden = !present || !canAsk || Boolean(me.released) || (leaveRequested && !mayLeave);
        leaveButton.textContent = mayLeave ? (leaveConfirming ? 'Yes, leave now' : 'Leave early') : 'Ask to leave early';
    }

    endDialog?.querySelector('[data-end-cancel]').addEventListener('click', () => endDialog.close());
    endDialog?.querySelector('[data-end-confirm]').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        const problem = endDialog.querySelector('[data-end-error]');
        button.disabled = true;
        button.textContent = 'Ending…';
        problem.hidden = true;
        try {
            await send(endDialog.dataset.url);
            if (!stopped) stop('ended');
        } catch (failure) {
            problem.textContent = 'The class was not ended. ' + failure.message;
            problem.hidden = false;
        } finally {
            button.disabled = false;
            button.textContent = 'End Session';
        }
    });
    leaveButton?.addEventListener('click', async () => {
        if (mayLeave && !leaveConfirming) {
            leaveConfirming = true;
            leaveButton.textContent = 'Yes, leave now';
            return;
        }
        leaveButton.disabled = true;
        try {
            const answer = await send(mePanel.dataset.leaveUrl);
            if (answer.left) window.studentPresenceGuardian?.syncActiveSession(true); // Clears any location warning at once.
            else leaveRequested = true;
            await liveMonitor?.fetchNow();
        } catch (failure) {
            mePanel.querySelector('[data-me-text]').textContent = failure.message;
        } finally {
            leaveButton.disabled = false;
        }
    });

    const liveMonitor = monitorRoot && window.LiveAttendanceMonitor
        ? new window.LiveAttendanceMonitor(monitorRoot, {
            pollIntervalMs: 4000,
            autoOpenQrOnDesktop: true,
            onQrDockChange: (isOpen) => {
                if (isOpen && !stopped && !tokenId && navigator.onLine) {
                    refresh();
                }
            },
            onNewCheckIn: (student) => {
                if (typeof window.showToast === 'function') {
                    window.showToast(`${student.name} checked in (${student.status})`, 'success');
                }
            },
            onEndSession: () => {
                if (endDialog && !endDialog.open) endDialog.showModal();
            },
            onDataLoaded: (payload, students) => {
                mayLeave = payload?.may_leave === true;
                showMe(students);
            },
            onSessionEnded: () => {
                if (!stopped) stop('ended');
            },
        })
        : null;

    function updateControls() {
        const canReplace = state === 'ready' && Boolean(tokenId);
        replaceButton.hidden = !canReplace;
        replaceButton.disabled = Boolean(pending);
        confirmButton.disabled = Boolean(pending) || !canReplace;
        retryButton.hidden = state !== 'unavailable';
        retryButton.disabled = Boolean(pending);
    }

    function showState(next) {
        state = next;
        const [label, style, detail] = states[next];
        status.textContent = label;
        status.className = `assistant-status assistant-status--${style}`;
        if (message.textContent !== detail) message.textContent = detail;
        updateControls();
    }

    function closeConfirmation(restoreFocus = false) {
        confirmation.hidden = true;
        replaceButton.setAttribute('aria-expanded', 'false');
        updateControls();
        if (restoreFocus && !replaceButton.hidden) replaceButton.focus();
    }

    function showError(text = '') {
        error.hidden = !text;
        error.textContent = text;
    }

    function clearQr(next) {
        canvas.replaceChildren();
        canvas.hidden = true;
        placeholder.hidden = false;
        countdownRow.hidden = true;
        generatorRow.hidden = true;
        expiresAt = 0;
        tokenId = null;
        closeConfirmation();
        showState(next);
    }

    function stop(next) {
        stopped = true;
        if (endDialog?.open) endDialog.close();
        if (mePanel) mePanel.hidden = true;
        page?.classList.remove('is-before-check-in');
        // Nothing here works any more, so only the way back stays.
        monitorRoot?.querySelectorAll('.lam-controls .lam-btn').forEach((button) => { button.hidden = true; });
        liveMonitor?.closeQrDock();
        if (next === 'ended' && donePanel) {
            const totals = liveMonitor?.getSummaryStats() || {};
            donePanel.querySelector('[data-done-count]').textContent = totals.total ? `${totals.checkedIn} of ${totals.total} students checked in.` : '';
            donePanel.hidden = false;
            donePanel.querySelector('h2').focus({ preventScroll: true });
            donePanel.scrollIntoView({ block: 'center' });
        }
        pending?.abort();
        window.clearInterval(pollTimer);
        window.clearInterval(tickTimer);
        showError();
        clearQr(next);
        if (next === 'ended' || next === 'denied' || next === 'signedOut') {
            const notice = states[next]?.[2] || 'Attendance session has ended.';
            liveMonitor?.setEndedState(next === 'ended' && donePanel ? '' : notice);
        }
    }

    function updateEnd(value) {
        const timestamp = Number(value) * 1000;
        if (!timestamp || timestamp === endsAt) return;
        endsAt = timestamp;
        if (sessionEnd) {
            sessionEnd.dateTime = new Date(endsAt).toISOString();
            sessionEnd.textContent = timeFormat.format(endsAt);
        }
    }

    function updateSessionRemainingDisplay() {
        if (!liveMonitor || !endsAt) return;
        const distance = endsAt - Date.now();
        if (distance <= 0) {
            liveMonitor.updateRemainingText('00:00');
            return;
        }
        const totalSeconds = Math.floor(distance / 1000);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;
        const mm = (minutes < 10 ? '0' : '') + minutes;
        const ss = (seconds < 10 ? '0' : '') + seconds;
        const formatted = hours > 0 ? ((hours < 10 ? '0' : '') + hours + ':' + mm + ':' + ss) : (mm + ':' + ss);
        liveMonitor.updateRemainingText(formatted);
    }

    function updateCountdown() {
        updateSessionRemainingDisplay();
        if (!expiresAt) return;
        const seconds = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
        // Test classes only: their code stays until the session ends.
        const noLimit = seconds > 300;
        countdown.previousSibling.textContent = noLimit ? 'Test class: ' : 'Refreshes in ';
        countdown.textContent = noLimit ? 'no time limit' : `${seconds}s`;
        if (seconds === 0) {
            clearQr('updating');
            refresh('rotate');
        }
    }

    function renderQr(data) {
        updateEnd(data.session_ends_at);
        expiresAt = Number(data.expires_at) * 1000;
        if (!expiresAt || !data.token_id || typeof data.scan_url !== 'string') {
            throw new Error('Missing QR data');
        }
        if (Date.now() >= expiresAt || Date.now() >= endsAt) {
            clearQr('updating');
            return;
        }
        if (tokenId !== data.token_id) {
            canvas.replaceChildren();
            new window.QRCode(canvas, { text: data.scan_url, width: 960, height: 960, correctLevel: window.QRCode.CorrectLevel.M });
            canvas.removeAttribute('title');
            tokenId = data.token_id;
        }
        canvas.hidden = false;
        placeholder.hidden = true;
        countdownRow.hidden = false;
        generator.textContent = data.generated_by || '';
        generatorRow.hidden = !data.generated_by;
        showState('ready');
        updateCountdown();
    }

    async function getQr(operation, signal) {
        const headers = { Accept: 'application/json' };
        const method = operation === 'status' ? 'GET' : 'POST';
        if (method === 'POST') headers['X-CSRF-TOKEN'] = csrf;
        const response = await fetch(panel.dataset[`${operation}Url`], {
            method, headers, signal, credentials: 'same-origin', cache: 'no-store',
        });
        const data = await response.json().catch(() => null);
        return { response, data };
    }

    async function refresh(operation = 'status') {
        if (stopped || pending || !navigator.onLine) return;
        const controller = new AbortController();
        pending = controller;
        const timeout = window.setTimeout(() => controller.abort(), 10000);
        if (operation !== 'status') showError();
        if (!tokenId) showState(operation === 'status' ? 'connecting' : 'updating');
        updateControls();

        try {
            let { response, data } = await getQr(operation, controller.signal);
            if (operation === 'status' && response.ok && data?.success && !data.active) {
                updateEnd(data.session_ends_at);
                clearQr('updating');
                ({ response, data } = await getQr('generate', controller.signal));
            }
            if (controller.signal.aborted || stopped) return;
            if (response.status === 410 || data?.errors?.session) return stop('ended');
            if (response.status === 401 || response.status === 419 || response.redirected) return stop('signedOut');
            if (response.status === 403) return stop(Date.now() >= endsAt ? 'ended' : 'denied');
            if (!response.ok || !data?.success) {
                if (operation === 'replace' && tokenId && expiresAt > Date.now()) {
                    showError(data?.errors?.qr?.[0] || 'Could not replace the code. The current code remains active.');
                    return;
                }
                throw new Error('Code unavailable');
            }
            renderQr(data);
        } catch {
            if (!stopped && navigator.onLine) {
                showError();
                clearQr('unavailable');
            }
        } finally {
            window.clearTimeout(timeout);
            pending = null;
            updateControls();
        }
    }

    replaceButton.addEventListener('click', () => {
        if (!confirmation.hidden) {
            closeConfirmation(true);
            return;
        }
        confirmation.hidden = false;
        replaceButton.setAttribute('aria-expanded', 'true');
        updateControls();
        cancelButton.focus();
    });
    cancelButton.addEventListener('click', () => closeConfirmation(true));
    confirmButton.addEventListener('click', () => {
        closeConfirmation(true);
        refresh('replace');
    });
    confirmation.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeConfirmation(true);
    });
    retryButton.addEventListener('click', () => refresh());

    window.attendanceUpdateGuard = () => !stopped && Date.now() < endsAt
        ? 'Finish displaying the attendance QR before updating.'
        : null;
    window.addEventListener('offline', () => {
        if (stopped) return;
        pending?.abort();
        showError();
        clearQr('offline');
    });
    window.addEventListener('online', () => {
        refresh();
        liveMonitor?.fetchNow();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            updateCountdown();
            refresh();
            liveMonitor?.fetchNow();
        }
    });

    function subscribe() {
        const echo = window.Echo;
        if (!echo) return;

        echo.private(`assistant-session.${panel.dataset.sessionId}`)
            .listen('.attendance.qr.changed', () => refresh())
            .listen('.attendance.updated', () => liveMonitor?.scheduleRefresh())
            .listen('.attendance.peer.verified', () => liveMonitor?.scheduleRefresh())
            .listen('.attendance.session.changed', (event) => {
                if (event.change_type === 'closed') stop('ended');
                if (event.change_type === 'extended') updateEnd(event.session_ends_at);
            });

        const connection = echo.connector?.pusher?.connection;
        connection?.bind('connected', () => {
            liveMonitor?.setConnectionState('live');
            liveMonitor?.fetchNow();
        });
        connection?.bind('disconnected', () => {
            liveMonitor?.setConnectionState('reconnecting', 'Reconnecting…');
        });
        connection?.bind('unavailable', () => {
            liveMonitor?.setConnectionState('live');
        });
    }

    const submitted = document.getElementById('assistant-submission-feedback');
    if (submitted) {
        const url = new URL(window.location.href);
        url.searchParams.delete('submitted');
        url.hash = 'attendance-reports';
        history.replaceState(history.state, '', url);
    }
    const formFeedback = submitted || document.querySelector('#attendance-reports [aria-invalid="true"], #attendance-reports [role="alert"][tabindex]');
    function focusFeedback() {
        if (!formFeedback || ![document.body, formFeedback].includes(document.activeElement)) return;
        formFeedback.focus({ preventScroll: true });
        formFeedback.scrollIntoView({ block: 'center' });
    }
    focusFeedback();
    if (formFeedback && document.readyState !== 'complete') {
        window.addEventListener('load', () => window.requestAnimationFrame(focusFeedback), { once: true });
    }

    liveMonitor?.start({ sessionId: panel.dataset.sessionId });
    updateSessionRemainingDisplay();
    tickTimer = window.setInterval(updateCountdown, 1000);
    pollTimer = window.setInterval(() => refresh(), 5000);
    if (navigator.onLine) refresh();
    else clearQr('offline');
    if (window.Echo) subscribe();
    else window.addEventListener('load', subscribe, { once: true });
})();
