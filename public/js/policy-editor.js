/* Privacy & Terms: a plain text editor. The form still sends the text box behind it. */
(() => {
    'use strict';

    const ALLOWED = new Set(['DIV', 'SECTION', 'P', 'H2', 'H3', 'H4', 'H5', 'UL', 'OL', 'LI', 'STRONG', 'EM', 'B', 'I', 'U', 'CODE', 'BLOCKQUOTE', 'SPAN', 'A', 'BR', 'HR']);
    // Same rules as PolicyService::sanitizePolicyHtml, which has the last word on saving.
    const DROP = new Set(['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'MATH', 'NOSCRIPT', 'TEMPLATE', 'TEXTAREA', 'TITLE', 'XMP', 'FORM', 'INPUT', 'BUTTON', 'SELECT', 'LINK', 'META', 'BASE', 'APPLET', 'FRAME', 'FRAMESET']);

    const clean = (node) => {
        [...node.childNodes].forEach((child) => {
            if (child.nodeType === Node.COMMENT_NODE) return child.remove();
            if (child.nodeType !== Node.ELEMENT_NODE) return;
            const tag = child.tagName.toUpperCase();
            if (!ALLOWED.has(tag)) {
                if (DROP.has(tag)) return child.remove();
                clean(child);
                child.replaceWith(...child.childNodes);
                return;
            }
            [...child.attributes].forEach((attr) => {
                const name = attr.name.toLowerCase();
                const value = attr.value.trim();
                let ok = (name === 'class' || name === 'id') && /^[a-z0-9 _-]+$/i.test(value);
                if (tag === 'A' && name === 'href') ok = !/[\x00-\x1F\x7F]/.test(value) && /^(?:https?:\/\/|mailto:|\/(?!\/)|#)/i.test(value);
                else if (tag === 'A' && name === 'target') ok = value === '_blank' || value === '_self';
                else if (tag === 'A' && name === 'rel') ok = /^[a-z ]+$/i.test(value);
                if (!ok) child.removeAttribute(attr.name);
            });
            if (tag === 'A' && child.getAttribute('target') === '_blank') child.setAttribute('rel', 'noopener noreferrer');
            clean(child);
        });
    };
    const safeHtml = (html) => {
        const root = new DOMParser().parseFromString('<div>' + (html || '') + '</div>', 'text/html').body.firstElementChild;
        if (!root) return '';
        clean(root);
        return root.innerHTML;
    };

    document.querySelectorAll('[data-policy-editor]').forEach((box) => {
        const code = box.querySelector('textarea');
        const page = box.querySelector('[data-policy-page]');
        const bar = box.querySelector('[data-policy-bar]');
        const toggle = box.querySelector('[data-policy-code]');
        const styles = [...bar.querySelectorAll('[data-command]')];

        const showPage = (on) => {
            page.hidden = !on;
            code.hidden = on;
            styles.forEach((button) => { button.disabled = !on; });
            toggle.textContent = on ? 'Show code' : 'Show text';
            if (on) page.innerHTML = safeHtml(code.value);
        };
        // A hidden box cannot show the browser's own message, so the server checks for missing text.
        code.required = false;
        bar.hidden = false;
        document.execCommand('defaultParagraphSeparator', false, 'p');
        showPage(true);

        page.addEventListener('input', () => {
            // The browser puts a new list inside its old paragraph, which leaves empty ones around it.
            code.value = safeHtml(page.innerHTML).replace(/<p>\s*<\/p>/g, '');
            code.dispatchEvent(new Event('input', { bubbles: true }));
        });
        // Text from Word or a web page comes in without its own colours and sizes.
        page.addEventListener('paste', (event) => {
            event.preventDefault();
            document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
        });
        page.addEventListener('drop', (event) => event.preventDefault());

        // Pressing a button must not take the selection away from the text.
        bar.addEventListener('mousedown', (event) => event.preventDefault());
        bar.addEventListener('click', (event) => {
            const button = event.target.closest('[data-command]');
            if (!button) return;
            page.focus();
            document.execCommand(button.dataset.command, false, button.dataset.value ?? null);
        });
        toggle.addEventListener('click', () => showPage(page.hidden));
    });
})();
