/**
 * Turns the attendance buttons on every page on and off with the class schedule.
 *
 * The server decides (App\Services\AttendanceWindow) and tells how many seconds are left until its
 * answer changes. This script only counts those seconds, so the clock of the device never matters.
 * The server checks everything again when attendance is started or sent.
 */
(function () {
    'use strict';

    const box = document.getElementById('attendanceWindowData');
    if (!box) return;

    const POLL_SECONDS = 60;
    let state = JSON.parse(box.textContent);
    let receivedAt = performance.now();
    let timer = null;
    let loading = false;

    const secondsSince = () => (performance.now() - receivedAt) / 1000;

    /** Without internet a class still closes on time. It only opens when the server says so. */
    function current(subject) {
        if (!subject || !subject.open || subject.changes_in === null || secondsSince() < subject.changes_in) return subject;
        return { ...subject, open: false, status: 'ended', message: 'The attendance period has ended.' };
    }

    /** "*" stands for any class of this person. */
    function get(code) {
        if (code !== '*') return current(state.subjects[code]) || null;
        if (!state.open || Object.values(state.subjects).some((subject) => current(subject).open)) return state;
        return { ...state, open: false, message: 'The attendance period has ended.' };
    }

    function apply() {
        document.querySelectorAll('[data-aw]').forEach((el) => {
            const answer = get(el.dataset.aw);
            if (!answer) return;
            if (answer.open) {
                el.setAttribute('href', el.dataset.awHref);
                ['role', 'tabindex', 'aria-disabled', 'title'].forEach((name) => el.removeAttribute(name));
            } else {
                el.removeAttribute('href');
                el.setAttribute('role', 'link');
                el.setAttribute('tabindex', '0');
                el.setAttribute('aria-disabled', 'true');
                el.setAttribute('title', answer.message);
            }
        });
        document.querySelectorAll('[data-aw-reason]').forEach((el) => {
            const answer = get(el.dataset.awReason);
            if (!answer) return;
            if (el.textContent !== answer.message) el.textContent = answer.message;
            el.classList.toggle('is-open', answer.open);
        });
        document.dispatchEvent(new CustomEvent('attendance-window', { detail: { open: get('*').open } }));
    }

    function plan() {
        clearTimeout(timer);
        const left = state.changes_in === null ? POLL_SECONDS : state.changes_in - secondsSince();
        timer = setTimeout(refresh, Math.min(POLL_SECONDS, Math.max(1, left)) * 1000 + 300);
    }

    async function refresh() {
        if (loading || document.hidden) return;
        loading = true;
        try {
            const response = await fetch(box.dataset.url, {
                headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store',
            });
            if (response.ok) {
                state = await response.json();
                receivedAt = performance.now();
            }
        } catch (error) {
            // No internet: keep the last answer and count on.
        } finally {
            loading = false;
            apply();
            // After a failed try, changes_in is in the past; wait a full round instead of asking every second.
            if (state.changes_in !== null && secondsSince() >= state.changes_in) {
                clearTimeout(timer);
                timer = setTimeout(refresh, POLL_SECONDS * 1000);
            } else {
                plan();
            }
        }
    }

    function explain(el) {
        const message = get(el.dataset.aw)?.message;
        if (!message) return;
        let note = document.getElementById('awNote');
        if (!note) {
            note = document.createElement('div');
            note.id = 'awNote';
            note.className = 'aw-note';
            note.setAttribute('role', 'status');
            document.body.appendChild(note);
        }
        note.textContent = '';
        note.classList.add('is-shown');
        requestAnimationFrame(() => { note.textContent = message; });
        clearTimeout(note.hideTimer);
        note.hideTimer = setTimeout(() => note.classList.remove('is-shown'), 5000);
    }

    // Capture, so a tap on a closed button never reaches the page's own link handling.
    ['click', 'keydown'].forEach((type) => document.addEventListener(type, (event) => {
        if (type === 'keydown' && event.key !== 'Enter' && event.key !== ' ') return;
        const el = event.target.closest?.('[data-aw][aria-disabled="true"]');
        if (!el) return;
        event.preventDefault();
        event.stopPropagation();
        explain(el);
    }, true));

    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    window.addEventListener('online', refresh);
    window.addEventListener('pageshow', (event) => { if (event.persisted) refresh(); });

    window.AttendanceWindow = { get, refresh, apply };
    apply();
    plan();
})();
