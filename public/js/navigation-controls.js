/* Back links that keep the list's filters, and one question before typed changes are lost. */
(() => {
    'use strict';

    /* ── Back ─────────────────────────────────────────────────────────────── */
    let previous = null;
    try { previous = document.referrer ? new URL(document.referrer) : null; } catch { /* no usable address */ }
    if (previous && previous.origin === window.location.origin && previous.pathname !== window.location.pathname) {
        // The same list, but with the filters and page the person had open.
        document.querySelectorAll('a.ui-back-link, a.mobile-back-btn, a[data-cancel]').forEach((link) => {
            const parent = new URL(link.href);
            const sameList = parent.pathname === previous.pathname && !parent.hash
                && [...parent.searchParams].every(([key, value]) => previous.searchParams.get(key) === value);
            if (sameList) link.href = previous.href;
        });
        // Pages that can be opened from anywhere, such as the privacy policy.
        if (!['/privacy', '/terms', '/login', '/logout'].includes(previous.pathname)) {
            document.querySelectorAll('a[data-back-previous]').forEach((link) => { link.href = previous.href; });
        }
    }

    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-close-cmd-palette]')) window.closeCommandPalette?.();
        // A small menu closes when the next tap lands elsewhere.
        document.querySelectorAll('details[data-close-outside][open]').forEach((menu) => { if (!menu.contains(event.target)) menu.open = false; });
        // A long history: ten more rows at a time.
        const more = event.target.closest('[data-show-more]');
        if (more) {
            const waiting = [...document.querySelectorAll(`#${more.dataset.showMore} > [hidden]`)];
            waiting.slice(0, 10).forEach((row) => { row.hidden = false; });
            if (waiting.length <= 10) more.parentElement.remove();
        }
        // One row of a long list, or a panel such as the filters, opened on request.
        const toggle = event.target.closest('[data-row-toggle], [data-panel-toggle]');
        if (!toggle) return;
        const target = toggle.matches('[data-row-toggle]') ? toggle.closest('tr, [data-row]') : document.getElementById(toggle.getAttribute('aria-controls'));
        if (target) toggle.setAttribute('aria-expanded', String(target.classList.toggle('is-open')));
    });

    /* ── Missed fields: the message goes under the field, not in a browser bubble over the next one ── */
    const fieldNote = (field) => document.getElementById(field.getAttribute('data-error-note'));
    document.addEventListener('invalid', (event) => {
        const field = event.target;
        const form = field.closest('form[data-inline-errors]');
        if (!form) return;
        event.preventDefault();
        let note = fieldNote(field);
        if (!note) {
            note = document.createElement('p');
            note.className = 'field-error-note';
            note.id = `${field.id || field.name}-error-note`;
            field.setAttribute('data-error-note', note.id);
            field.setAttribute('aria-describedby', `${field.getAttribute('aria-describedby') || ''} ${note.id}`.trim());
            field.after(note);
        }
        note.textContent = !field.validity.valueMissing ? field.validationMessage
            : (field.tagName === 'SELECT' ? 'Please choose one.' : (field.type === 'date' ? 'Please choose a date.' : 'Please fill this in.'));
        field.setAttribute('aria-invalid', 'true');
        if (form.querySelector(':invalid:not(fieldset)') === field) field.focus();
    }, true);
    const clearFieldNote = (event) => {
        const field = event.target;
        if (!field.hasAttribute?.('data-error-note') || !field.validity.valid) return;
        fieldNote(field)?.remove();
        field.removeAttribute('data-error-note');
        field.removeAttribute('aria-invalid');
    };
    document.addEventListener('input', clearFieldNote);
    document.addEventListener('change', clearFieldNote);

    /* ── Class days ───────────────────────────────────────────────────────── */
    // Commas keep Tuesday and Sunday ("T,U") from being read as "TU".
    document.addEventListener('change', (event) => {
        const picker = event.target.closest('[data-day-picker]');
        if (!picker) return;
        picker.querySelector('[name="days"]').value = [...picker.querySelectorAll('input:checked')].map((day) => day.value).join(',');
    });

    /* ── Dialog names ─────────────────────────────────────────────────────── */
    // Screen readers announce a dialog by its title, and a field by its label.
    document.querySelectorAll('.modal').forEach((modal, index) => {
        const title = modal.querySelector('.modal-title');
        if (title && !modal.hasAttribute('aria-label') && !modal.hasAttribute('aria-labelledby')) {
            if (!title.id) title.id = `modalTitle${index}`;
            modal.setAttribute('aria-labelledby', title.id);
        }
        modal.querySelectorAll('.btn-close:not([aria-label])').forEach((close) => close.setAttribute('aria-label', 'Close'));
        modal.querySelectorAll('label:not([for])').forEach((label, position) => {
            const field = label.nextElementSibling;
            if (!field?.matches('input:not([type="hidden"]), select, textarea')) return;
            if (!field.id) field.id = `modalField${index}-${position}`;
            label.htmlFor = field.id;
        });
    });

    /* ── Unsaved changes ──────────────────────────────────────────────────── */
    const ask = document.getElementById('unsavedChangesDialog');
    const forms = [...document.querySelectorAll('form[data-guard-unsaved]')];
    if (!ask || !forms.length) return;

    const OVERLAY = 'dialog, .modal, [role="dialog"], [class*="modal-backdrop"], [class*="modal-overlay"]';
    const CLOSER = '[data-close-dialog], [data-bs-dismiss], [data-admin-close-dialog], [data-close-modal], .btn-close';
    const started = new WeakMap();
    const sent = new WeakSet();
    let passing = false;
    let leaving = false;

    // Some fields have no name because a script sends them, so FormData would miss them.
    const read = (form) => JSON.stringify([...form.elements]
        .filter((field) => field.name !== '_token' && !['button', 'submit', 'reset', 'fieldset'].includes(field.type))
        .map((field) => {
            if (field.type === 'checkbox' || field.type === 'radio') return field.checked;
            if (field.type === 'file') return [...field.files].map((file) => file.name + file.size);
            if (field.type === 'select-multiple') return [...field.selectedOptions].map((option) => option.value);
            return field.value;
        }));
    const shown = (element) => element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
    const overlayOf = (form) => form.parentElement?.closest(OVERLAY) ?? null;
    // A form that came back with an error still holds typing that was never saved.
    const cameBack = (form) => {
        const overlay = overlayOf(form);
        if (overlay) return overlay.hasAttribute('data-open-on-load');
        return ask.hasAttribute('data-rejected') && forms.filter((other) => !overlayOf(other)).length === 1;
    };
    const isDirty = (form) => {
        if (!form.isConnected || sent.has(form)) return false;
        const overlay = overlayOf(form);
        if (overlay && !shown(overlay)) return false;
        if (cameBack(form) && !started.has(form)) return true;
        return started.has(form) && started.get(form) !== read(form);
    };
    const remember = (event) => {
        const form = event.target.closest?.('form[data-guard-unsaved]');
        if (form && !started.has(form) && !cameBack(form)) started.set(form, read(form));
    };
    document.addEventListener('focusin', remember, true);
    document.addEventListener('pointerdown', remember, true);
    ['input', 'change'].forEach((type) => document.addEventListener(type, (event) => {
        const form = event.target.form;
        if (form) sent.delete(form);
    }, true));
    document.addEventListener('submit', (event) => sent.add(event.target), true);

    // A pop-up that closed starts fresh the next time.
    forms.forEach((form) => {
        const overlay = overlayOf(form);
        if (!overlay) return;
        new MutationObserver(() => {
            if (shown(overlay)) return;
            started.delete(form);
            sent.delete(form);
            overlay.removeAttribute('data-open-on-load');
        }).observe(overlay, { attributes: true, attributeFilter: ['class', 'style', 'open'] });
    });

    // Answers on the press itself: the browser may send a dialog's close event late.
    const confirmDiscard = () => new Promise((resolve) => {
        const done = (discard) => {
            ask.removeEventListener('click', pick);
            ask.removeEventListener('close', keep);
            if (ask.open) ask.close();
            resolve(discard);
        };
        const keep = () => { if (!ask.open) done(false); };
        const pick = (event) => {
            const button = event.target.closest('button');
            if (button) done(button.value === 'discard');
        };
        ask.addEventListener('click', pick);
        ask.addEventListener('close', keep);
        ask.showModal();
    });

    const stop = (event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
    };
    const closeOverlay = async (overlay, control) => {
        const dirty = forms.filter((form) => overlayOf(form) === overlay && isDirty(form));
        if (!await confirmDiscard()) return;
        dirty.forEach((form) => { form.reset(); started.delete(form); });
        overlay.removeAttribute('data-open-on-load');
        passing = true;
        control.click();
        passing = false;
    };
    const isCloser = (button) => button.type !== 'submit' && (button.matches(CLOSER)
        || /^(close|cancel)\b/i.test((button.getAttribute('aria-label') || button.textContent).trim())
        || /close/i.test(button.getAttribute('onclick') || ''));
    const closerOf = (overlay) => [...overlay.querySelectorAll('button')].find(isCloser);
    const dirtyOverlay = () => forms.filter(isDirty).map(overlayOf).filter(Boolean).pop();

    window.addEventListener('click', (event) => {
        if (passing || ask.open || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        if (!(event.target instanceof Element)) return;

        const overlay = dirtyOverlay();
        if (overlay?.contains(event.target)) {
            const button = event.target.closest('button');
            // Cards that ignore a click beside them stay open, so there is nothing to ask.
            const beside = event.target === overlay && !overlay.matches('.saas-modal-backdrop, [data-bs-backdrop="static"]');
            if (beside || (button && isCloser(button))) {
                stop(event);
                closeOverlay(overlay, button ?? overlay);
                return;
            }
        }

        const link = event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
        const to = new URL(link.href, window.location.href);
        const samePage = to.pathname + to.search === window.location.pathname + window.location.search && to.hash;
        if (!/^https?:$/.test(to.protocol) || samePage || link.getAttribute('href').startsWith('#') || !forms.some(isDirty)) return;
        stop(event);
        confirmDiscard().then((ok) => {
            if (!ok) return;
            leaving = true;
            // In case the link only opens something on this page.
            setTimeout(() => { leaving = false; }, 1500);
            passing = true;
            link.click();
            passing = false;
        });
    }, true);

    window.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || ask.open) return;
        const overlay = dirtyOverlay();
        const control = overlay && closerOf(overlay);
        if (!control) return;
        stop(event);
        closeOverlay(overlay, control);
    }, true);
    // The back gesture on Android closes a <dialog> without a key press.
    document.addEventListener('cancel', (event) => {
        if (event.target === ask) return;
        const overlay = dirtyOverlay();
        const control = overlay === event.target && closerOf(overlay);
        if (!control) return;
        stop(event);
        closeOverlay(overlay, control);
    }, true);

    // Reload, the browser's own back button and closing the tab.
    window.addEventListener('beforeunload', (event) => {
        if (!leaving && forms.some(isDirty)) event.preventDefault();
    });
    window.addEventListener('pageshow', () => { leaving = false; });
})();
