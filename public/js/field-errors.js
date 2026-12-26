/* Missed fields say so in the page, on every form. */
(() => {
    'use strict';

    /* ── Missed fields: the message goes under the field, not in a browser bubble over the next one ── */
    const fieldNote = (field) => document.getElementById(field.getAttribute('data-error-note'));
    document.addEventListener('invalid', (event) => {
        const field = event.target;
        const form = field.closest('form');
        if (!form) return;
        event.preventDefault();
        let note = fieldNote(field);
        if (!note) {
            note = document.createElement('p');
            note.className = 'field-error-note';
            note.id = `${field.id || field.name}-error-note`;
            field.setAttribute('data-error-note', note.id);
            field.setAttribute('aria-describedby', `${field.getAttribute('aria-describedby') || ''} ${note.id}`.trim());
            // Beside an icon or button, the note goes under the whole group; after a tick box, under its label.
            let anchor = /checkbox|radio/.test(field.type) ? (field.closest('label') || field) : field;
            while (anchor.parentElement !== form && /^(inline-)?flex$/.test(getComputedStyle(anchor.parentElement).display) && !getComputedStyle(anchor.parentElement).flexDirection.startsWith('column')) anchor = anchor.parentElement;
            if (anchor === field && field.parentElement !== form && getComputedStyle(field.parentElement).position === 'relative' && field.parentElement.querySelector(':scope > :is(button, i, svg, span)')) anchor = field.parentElement;
            anchor.after(note);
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
})();
