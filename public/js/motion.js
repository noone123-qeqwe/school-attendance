// The shared movements that need a script (everything else is in css/motion.css).
// Nothing here holds back a click, a page or a result: the change happens first, the movement follows it.
(() => {
    const calm = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const EASE = 'cubic-bezier(0.22, 1, 0.36, 1)';
    const CHECK = '<svg class="mo-check" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path pathLength="1" d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
    const say = (message, tone) => window.showToast?.(message, tone);
    const visible = (el) => el.getClientRects().length > 0;

    /* ── A button at work, and a button that is done ── */
    const kept = new WeakMap();
    const DOING = [[/^(sign|log) ?out/i, 'Signing out…'], [/^(submit|send|report)/i, 'Sending…'], [/^(approve|accept|confirm)/i, 'Confirming…'], [/^(decline|reject|dismiss)/i, 'Declining…'],
        [/^(delete|remove|withdraw|undo|discard|revoke|unlink)/i, 'Removing…'], [/^(upload|import)/i, 'Uploading…'], [/^(add|create|new|assign|appoint|link|publish)/i, 'Adding…'], [/^(save|update|change|apply|edit|record|set)/i, 'Saving…']];
    const doingWord = (button) => DOING.find(([verb]) => verb.test((button.innerText || button.getAttribute('aria-label') || '').trim()))?.[1] || 'Working…';
    function keep(button) {
        const old = kept.get(button);
        if (old) { clearTimeout(old.timer); return old; }
        const now = { nodes: [...button.childNodes], css: [button.style.minWidth, button.style.minHeight], width: button.offsetWidth, height: button.offsetHeight };
        kept.set(button, now);
        if (now.width) { button.style.minWidth = now.width + 'px'; button.style.minHeight = now.height + 'px'; }
        return now;
    }
    // The button keeps its size, so nothing beside it moves. Words that do not fit are left for screen readers.
    function put(button, icon, label, size) {
        const words = document.createElement('span');
        words.textContent = label;
        button.innerHTML = icon;
        button.append(words);
        if (size.width && (button.offsetWidth > size.width + 1 || button.offsetHeight > size.height + 1 || button.scrollWidth > button.clientWidth + 1)) words.className = 'mo-unseen';
    }
    // Shows "Saving…" in the pressed button at once. A second press does nothing, and the button keeps its colours and focus.
    // Returns false when that button is already at work.
    function busy(button, label) {
        if (!button) return true;
        if (button.getAttribute('aria-busy') === 'true') return false;
        const text = label || doingWord(button), now = keep(button);
        button.classList.remove('mo-done');
        button.classList.add('mo-busy');
        button.setAttribute('aria-busy', 'true');
        button.setAttribute('aria-disabled', 'true');
        put(button, '<span class="mo-spin" aria-hidden="true"></span>', text, now);
        return true;
    }
    function free(button) {
        button.classList.remove('mo-busy');
        button.removeAttribute('aria-busy');
        button.removeAttribute('aria-disabled');
    }
    // Back to how the button was. Also the way out after a failed save.
    function idle(button) {
        const old = button && kept.get(button);
        if (!old) return;
        clearTimeout(old.timer);
        kept.delete(button);
        free(button);
        button.classList.remove('mo-done');
        [button.style.minWidth, button.style.minHeight] = old.css;
        button.replaceChildren(...old.nodes);
    }
    // Only after the server said yes: the check draws itself and the button pulses once.
    function saved(button, label = 'Saved', ms = 1400) {
        if (!button) return;
        const now = keep(button);
        free(button);
        button.classList.add('mo-done');
        put(button, CHECK, label, now);
        pulse(button);
        now.timer = setTimeout(() => idle(button), ms);
    }
    window.addEventListener('click', (event) => {
        if (event.target.closest?.('.mo-busy')) { event.preventDefault(); event.stopImmediatePropagation(); }
    }, true);
    function pulse(el) {
        if (el?.animate && !calm()) el.animate({ scale: [1, 1.05, 1] }, { duration: 300, easing: 'ease-out' });
    }
    // One save from start to end. `send` must throw when the server refuses, so a failure can never look like a success.
    async function save(button, send, { doing, done = 'Saved' } = {}) {
        busy(button, doing);
        try {
            const result = await send();
            saved(button, done);
            return result;
        } catch (error) {
            idle(button);
            throw error;
        }
    }

    // Loads the page again (or another one) and shows the message there, so nobody waits for the message first.
    function reload(message, url) {
        try { if (message) sessionStorage.setItem('mo-message', message); } catch { /* No storage: the page still loads. */ }
        if (url) location.assign(url); else location.reload();
    }

    /* ── One icon turns into another ── */
    // `change` swaps the icon; a copy of the old one fades away on top, so the control keeps its size.
    function swapIcon(host, change) {
        const find = () => [...host.querySelectorAll('svg, i')].find((icon) => !icon.classList.contains('mo-ghost') && visible(icon));
        const before = !calm() && host.animate && find();
        const box = before && before.getBoundingClientRect();
        const ghost = before && before.cloneNode(true);
        change();
        if (!ghost) return;
        const after = find();
        const place = getComputedStyle(host).position === 'static' ? host.offsetParent : host;
        if (!after || !place) return;
        const base = place.getBoundingClientRect();
        ghost.removeAttribute('id');
        ghost.classList.add('mo-ghost');
        ghost.setAttribute('aria-hidden', 'true');
        ghost.style.cssText += `;position:absolute;margin:0;width:${box.width}px;height:${box.height}px;left:${box.left - base.left - place.clientLeft}px;top:${box.top - base.top - place.clientTop}px;`;
        host.querySelectorAll('.mo-ghost').forEach((old) => old.remove());
        host.append(ghost);
        const small = { opacity: 0, scale: .6, filter: 'blur(3px)' }, full = { opacity: 1, scale: 1, filter: 'blur(0)' };
        after.animate([small, full], { duration: 160, easing: EASE });
        ghost.animate([full, small], { duration: 160, easing: EASE, fill: 'forwards' }).finished.then(() => ghost.remove(), () => ghost.remove());
    }

    /* ── Copy, for every role ── */
    function oldCopy(text) {
        const box = document.createElement('textarea');
        box.value = text;
        box.readOnly = true;
        box.style.cssText = 'position:fixed;opacity:0;left:-9999px;';
        // Inside an open dialog the rest of the page cannot be selected.
        (document.activeElement?.closest?.('dialog, [role="dialog"]') || document.body).append(box);
        const from = document.activeElement;
        box.select();
        const ok = document.execCommand('copy');
        box.remove();
        from?.focus?.({ preventScroll: true });
        if (!ok) throw new Error('Clipboard unavailable');
    }
    async function writeText(text) {
        try { await navigator.clipboard.writeText(text); } catch { oldCopy(text); }
    }
    // Copies, then shows the check on the button. Resolves to false, and shows no check, when copying failed.
    async function copy(text, button, { done = 'Copied to clipboard.', failed = 'Could not copy. Select the text and copy it yourself.' } = {}) {
        const value = String(text ?? '').trim();
        try {
            if (!value) throw new Error('Nothing to copy');
            await writeText(value);
        } catch {
            say(failed, 'error');
            return false;
        }
        if (button) {
            const icon = button.querySelector('svg:not(.mo-check, .mo-ghost), i:not(.mo-ghost)');
            const words = [...button.querySelectorAll('span')].find((span) => /^copy/i.test(span.textContent.trim()) && !span.children.length);
            if (icon && !button.classList.contains('is-copied')) {
                const mark = document.createElement('span');
                mark.className = 'mo-check-box';
                mark.innerHTML = CHECK;
                const { width, height } = icon.getBoundingClientRect(), look = getComputedStyle(icon);
                mark.style.cssText = `width:${width}px;height:${height}px;margin:${look.margin};`;
                button.style.minWidth = button.offsetWidth + 'px';
                button.classList.add('is-copied');
                const label = words?.textContent;
                swapIcon(button, () => { icon.replaceWith(mark); if (words) words.textContent = 'Copied'; });
                setTimeout(() => {
                    swapIcon(button, () => { mark.replaceWith(icon); if (words) words.textContent = label; });
                    button.style.minWidth = '';
                    button.classList.remove('is-copied');
                }, 1600);
            } else if (!icon) saved(button, 'Copied', 1600);
        }
        if (done) say(done, 'success');
        return true;
    }

    /* ── A card grows into its details, and shrinks back ── */
    // `change` opens or closes the details. `from` and `to` are the same card before and after.
    let growing = null;
    let named = [];
    const name = (el) => { el.style.viewTransitionName = 'mo-card'; named.push(el); };
    const onScreen = (el) => { const box = el.getBoundingClientRect(); return visible(el) && box.bottom > 0 && box.top < innerHeight; };
    const unname = () => { named.forEach((el) => { el.style.viewTransitionName = ''; }); named = []; };
    function grow(from, to, change) {
        const start = typeof from === 'function' ? from() : from;
        const below = to instanceof Element && visible(to) && !onScreen(to);
        if (!document.startViewTransition || calm() || !start || !onScreen(start) || below) { change(); return; }
        // A second press never waits for the first movement.
        growing?.skipTransition();
        unname();
        const root = document.documentElement;
        root.classList.add('mo-growing');
        name(start);
        const view = growing = document.startViewTransition(() => {
            if (growing === view || !growing) unname();
            change();
            const end = typeof to === 'function' ? to() : to;
            if (growing === view && end && onScreen(end)) name(end);
        });
        view.ready.catch(() => {});
        view.finished.catch(() => {}).then(() => {
            if (growing !== view) return;
            growing = null;
            unname();
            root.classList.remove('mo-growing');
        });
    }

    /* ── Sheets that follow the finger ── */
    // Down it follows the finger; up, past its limit, it gives less and less. Letting go springs it back or closes it.
    const stretch = (distance, limit = 48) => limit * (1 - 1 / (distance * .55 / limit + 1));
    function sheet(panel, { close, handle = null, closeAt = 80 }) {
        if (!panel || panel.dataset.moSheet) return;
        panel.dataset.moSheet = '1';
        let startY = 0, moved = 0, on = false, scroller = null;
        const settle = () => { panel.classList.remove('mo-dragging'); panel.style.translate = ''; };
        panel.addEventListener('touchstart', (event) => {
            if (event.touches.length > 1) { if (on) { on = false; settle(); } return; }
            if (event.target.closest('button, input, select, textarea, label')) return;
            const inHandle = handle && event.target.closest(handle);
            scroller = panel.scrollHeight > panel.clientHeight + 1 ? panel : null;
            if (!inHandle && (event.target.closest('a') || (scroller && scroller.scrollTop > 0))) return;
            startY = event.touches[0].clientY;
            moved = 0;
            on = inHandle ? 'handle' : 'body';
        }, { passive: true });
        panel.addEventListener('touchmove', (event) => {
            if (!on) return;
            const distance = event.touches[0].clientY - startY;
            // In a long list, pulling up is scrolling, not dragging.
            if (on === 'body' && scroller && distance < 0) { on = false; settle(); return; }
            moved = distance;
            if (calm()) return;
            panel.classList.add('mo-dragging');
            panel.style.translate = `0 ${distance > 0 ? distance : -stretch(-distance)}px`;
        }, { passive: true });
        const end = (event) => {
            if (!on) return;
            on = false;
            const leave = event.type === 'touchend' && moved > closeAt;
            // It leaves from where the finger let go.
            if (leave) { close(); setTimeout(settle, 200); return; }
            settle();
            if (moved && !calm()) {
                panel.classList.add('mo-spring');
                setTimeout(() => panel.classList.remove('mo-spring'), 320);
            }
        };
        panel.addEventListener('touchend', end);
        panel.addEventListener('touchcancel', end);
    }

    window.Motion = { busy, idle, saved, pulse, save, reload, swapIcon, copy, grow, sheet, stretch, calm };

    document.addEventListener('DOMContentLoaded', () => {
        try {
            const message = sessionStorage.getItem('mo-message');
            sessionStorage.removeItem('mo-message');
            if (message) say(message, 'success');
        } catch { /* No storage, no message. */ }

        // The number on the bell gives one small pulse when new alerts arrive.
        const badge = document.getElementById('topNavNotifCount') || document.getElementById('topNavNotifBadge');
        if (badge?.animate) {
            const count = () => (badge.hidden ? 0 : parseInt(badge.textContent, 10) || 0);
            let last = count();
            new MutationObserver(() => {
                const now = count();
                if (now > last && !calm()) badge.animate({ scale: [1, 1.25, 1] }, { duration: 240, easing: 'ease-out' });
                last = now;
            }).observe(badge, { attributes: true, attributeFilter: ['hidden'], childList: true, characterData: true, subtree: true });
        }

        // The phone "More" sheet of the admin pages.
        const more = document.querySelector('#moreSheet.af-modal-backdrop > .af-modal-card');
        if (more) sheet(more, { close: () => window.closeAfModal?.('moreSheet'), handle: '.af-modal-head' });
    });

    // Copy buttons need no script of their own: data-copy="the text", or data-copy-from="#element".
    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('[data-copy], [data-copy-from]');
        if (!button) return;
        event.preventDefault();
        const source = button.dataset.copyFrom && document.querySelector(button.dataset.copyFrom);
        copy(source ? source.value ?? source.textContent : button.dataset.copy, button, { done: button.dataset.copyDone });
    });

    // "More details" uncover themselves the first time only.
    document.addEventListener('toggle', (event) => {
        if (event.target.matches?.('details.more') && !event.target.open) event.target.classList.add('mo-seen');
    }, true);

    // A form that loads a new page says so in the pressed button, and is sent once.
    // Scripts that send a form themselves, or ask first, stop the event before this runs.
    const sending = new WeakSet();
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement)) return;
        const button = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
        const method = (button?.getAttribute('formmethod') || form.method || 'get').toLowerCase();
        const target = button?.getAttribute('formtarget') || form.target;
        if ((target && target !== '_self') || form.hasAttribute('data-no-busy')) return;
        // Searching and filtering load the page again: the thin bar on top says so.
        if (method === 'get') { loading(); return; }
        if (method !== 'post') return;
        if (sending.has(form)) { event.preventDefault(); return; }
        sending.add(form);
        // After the browser has read the form, so the button's own name and value are still sent.
        setTimeout(() => {
            if (!button || button.tagName !== 'BUTTON' || button.disabled || button.getAttribute('aria-busy') === 'true') return;
            busy(button, button.dataset.busy || form.dataset.busy);
            button.dataset.moSent = '1';
        }, 0);
        // In case the page never changes, the button comes back.
        setTimeout(() => again(form, button), 45000);
    });
    function loading() {
        const bar = document.querySelector('.sf-nav-progress, .tf-nav-progress, .pf-nav-progress, .af-nav-progress');
        const on = bar?.matches('.tf-nav-progress, .pf-nav-progress') ? 'loading' : 'is-active';
        bar?.classList.add(on);
        setTimeout(() => bar?.classList.remove(on), 10000);
    }
    const again = (form, button) => {
        sending.delete(form);
        if (button?.dataset.moSent) { delete button.dataset.moSent; idle(button); }
    };
    // Coming back with the browser's Back button: the form works again.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        [...document.forms].forEach((form) => sending.delete(form));
        document.querySelectorAll('.mo-busy').forEach(idle);
    });
})();
