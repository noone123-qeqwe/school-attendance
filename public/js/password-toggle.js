/**
 * Smart Attendance - Universal Password Visibility Toggle
 * - Auto-enhances every password input across the application (including modals & dialogs).
 * - Hidden password -> displays eye-off icon ("Show password").
 * - Revealed password -> displays eye icon ("Hide password").
 * - Preserves input value, focus, selection range, and mobile keyboard state.
 */
(function (window, document) {
    'use strict';

    const TOGGLE_SELECTOR = '.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]';
    const EXISTING_TOGGLE_SELECTOR = '.eye-toggle, .eye-btn, .ts-eye-btn, .pf-eye-btn, [data-toggle-password], [data-pf-toggle-pw], [data-sf-toggle-pw], [data-tf-toggle-pw], [data-af-toggle-pw], [data-pw-toggle]';
    const EYE_OPEN_SVG = '<svg class="eye-svg eye-svg--show" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
    const EYE_OFF_SVG = '<svg class="eye-svg eye-svg--hide" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/></svg>';

    let autoIdCounter = 0;

    function isConfirmationInput(input) {
        return input.name === 'password_confirmation'
            || (input.id && (input.id.includes('2') || input.id.includes('conf') || input.id.endsWith('_confirmation')));
    }

    function syncButtonVisualState(button, input) {
        if (!button || !input) return;
        const isVisible = input.type === 'text';

        // Hidden password -> show eye-off icon; revealed password -> show eye icon.
        const showSvg = button.querySelector('.eye-svg--show');
        const hideSvg = button.querySelector('.eye-svg--hide');
        const slashPath = button.querySelector('.eye-slash');

        if (showSvg && hideSvg) {
            if (isVisible) {
                showSvg.removeAttribute('hidden');
                hideSvg.setAttribute('hidden', '');
            } else {
                showSvg.setAttribute('hidden', '');
                hideSvg.removeAttribute('hidden');
            }
        } else if (slashPath) {
            if (isVisible) {
                slashPath.setAttribute('hidden', '');
                slashPath.style.display = 'none';
            } else {
                slashPath.removeAttribute('hidden');
                slashPath.style.display = '';
            }
        } else {
            const icon = button.querySelector('i');
            if (icon) {
                icon.className = isVisible ? 'bi bi-eye' : 'bi bi-eye-slash';
            }
        }

        const isConf = isConfirmationInput(input);
        const label = isVisible
            ? (isConf ? 'Hide password confirmation' : 'Hide password')
            : (isConf ? 'Show password confirmation' : 'Show password');
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
        button.setAttribute('aria-pressed', isVisible ? 'true' : 'false');
    }

    function resolveInputForButton(button) {
        if (!button) return null;
        const targetId = button.getAttribute('data-toggle-password') || button.getAttribute('aria-controls');
        let input = targetId ? document.getElementById(targetId) : null;
        if (!input && button.parentElement) {
            input = button.parentElement.querySelector('input[type="password"], input[type="text"]');
        }
        return input;
    }

    function togglePasswordVisibility(inputTarget, btnElement, event) {
        if (event) {
            if (event._pwToggled) return;
            // The press already toggled it: the click that follows, which a button's own
            // onclick passes here first, must not turn it straight back.
            if (event.type === 'click' && btnElement?._suppressNextClick) {
                btnElement._suppressNextClick = false;
                clearTimeout(btnElement._suppressClickTimer);
                event._pwToggled = true;
                event.preventDefault();
                event.stopPropagation();
                return;
            }
            event._pwToggled = true;
            if (event.preventDefault) event.preventDefault();
            if (event.stopPropagation) event.stopPropagation();
        }

        let button = btnElement;
        if (!button && event && event.target && event.target.closest) {
            button = event.target.closest(TOGGLE_SELECTOR);
        }

        let input = null;
        if (typeof inputTarget === 'string') {
            input = document.getElementById(inputTarget);
        } else if (inputTarget && inputTarget.nodeType === 1) {
            input = inputTarget;
        }

        if (!input && button) {
            input = resolveInputForButton(button);
        }
        if (!input) return;

        if (!button) {
            const id = input.id;
            if (id && window.CSS && typeof window.CSS.escape === 'function') {
                const escaped = window.CSS.escape(id);
                button = document.querySelector(
                    `button[data-toggle-password="${escaped}"], button[aria-controls="${escaped}"]`
                );
            }
            if (!button && input.parentElement) {
                button = input.parentElement.querySelector(TOGGLE_SELECTOR);
            }
        }

        const isCurrentlyFocused = document.activeElement === input;
        const currentValue = input.value;
        let start = null;
        let end = null;
        try {
            start = input.selectionStart;
            end = input.selectionEnd;
        } catch (_) {}

        input.type = input.type === 'password' ? 'text' : 'password';
        if (input.value !== currentValue) {
            input.value = currentValue;
        }

        const sync = () => syncButtonVisualState(button, input);
        if (button && window.Motion) window.Motion.swapIcon(button, sync);
        else sync();

        if (isCurrentlyFocused) {
            try {
                input.focus({ preventScroll: true });
                if (start !== null && end !== null) {
                    input.setSelectionRange(start, end);
                }
            } catch (_) {}
        }
    }

    function findExistingToggleForInput(input) {
        if (input.id && window.CSS && typeof window.CSS.escape === 'function') {
            const escaped = window.CSS.escape(input.id);
            const byAttr = document.querySelector(
                `button[data-toggle-password="${escaped}"], button[aria-controls="${escaped}"], button[data-pf-toggle-pw="${escaped}"], button[data-sf-toggle-pw="${escaped}"], button[data-tf-toggle-pw="${escaped}"], button[data-af-toggle-pw="${escaped}"]`
            );
            if (byAttr) return byAttr;
        }
        const parent = input.parentElement;
        if (!parent) return null;
        return parent.querySelector(EXISTING_TOGGLE_SELECTOR);
    }

    function enhancePasswordInput(input) {
        if (!input || input.tagName !== 'INPUT' || input.type !== 'password') return;
        if (input.dataset.pwToggleEnhanced === '1' || input.dataset.noPasswordToggle === '1') return;
        if (input.hidden || input.getAttribute('aria-hidden') === 'true') return;

        const existingBtn = findExistingToggleForInput(input);
        if (existingBtn) {
            input.dataset.pwToggleEnhanced = '1';
            syncButtonVisualState(existingBtn, input);
            return;
        }

        const parent = input.parentElement;
        if (!parent) return;

        if (!input.id) {
            input.id = 'pw-auto-' + (++autoIdCounter);
        }

        const wrap = document.createElement('span');
        wrap.className = 'pw-toggle-wrap';
        if (input.style.marginBottom) {
            wrap.style.marginBottom = input.style.marginBottom;
            input.style.marginBottom = '0';
        }
        if (input.style.marginTop) {
            wrap.style.marginTop = input.style.marginTop;
            input.style.marginTop = '0';
        }

        parent.insertBefore(wrap, input);
        wrap.appendChild(input);
        input.classList.add('pw-toggle-has-btn');

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'eye-toggle pw-toggle-btn';
        btn.setAttribute('data-toggle-password', input.id);
        btn.setAttribute('aria-controls', input.id);
        btn.innerHTML = EYE_OPEN_SVG + EYE_OFF_SVG;
        syncButtonVisualState(btn, input);
        wrap.appendChild(btn);

        input.dataset.pwToggleEnhanced = '1';
    }

    function enhanceAllPasswordInputs(root) {
        const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
        if (root && root.tagName === 'INPUT' && root.type === 'password') {
            enhancePasswordInput(root);
        }
        scope.querySelectorAll('input[type="password"]').forEach(enhancePasswordInput);
        scope.querySelectorAll(TOGGLE_SELECTOR).forEach(btn => {
            const input = resolveInputForButton(btn);
            if (input) syncButtonVisualState(btn, input);
        });
    }

    // Expose global helpers for inline handlers, dialogs, and tests
    window.togglePassword = togglePasswordVisibility;
    window.toggleEye = togglePasswordVisibility;
    window.togglePw = togglePasswordVisibility;
    window.enhancePasswordToggles = enhanceAllPasswordInputs;

    function setupDelegatedListeners() {
        if (!window.__pwToggleBound) {
            window.__pwToggleBound = true;

            document.addEventListener('pointerdown', function (e) {
                if (e.button !== undefined && e.button !== 0) return;
                const btn = e.target && e.target.closest ? e.target.closest(TOGGLE_SELECTOR) : null;
                if (!btn) return;

                e.preventDefault();
                btn._suppressNextClick = true;
                clearTimeout(btn._suppressClickTimer);
                btn._suppressClickTimer = setTimeout(function () {
                    btn._suppressNextClick = false;
                }, 1200);

                togglePasswordVisibility(resolveInputForButton(btn), btn, e);
            });

            if (!window.PointerEvent) {
                document.addEventListener('touchstart', function (e) {
                    const btn = e.target && e.target.closest ? e.target.closest(TOGGLE_SELECTOR) : null;
                    if (!btn) return;
                    e.preventDefault();
                    btn._suppressNextClick = true;
                    clearTimeout(btn._suppressClickTimer);
                    btn._suppressClickTimer = setTimeout(function () {
                        btn._suppressNextClick = false;
                    }, 1200);
                    togglePasswordVisibility(resolveInputForButton(btn), btn, e);
                }, { passive: false });
            }

            document.addEventListener('click', function (e) {
                const btn = e.target && e.target.closest ? e.target.closest(TOGGLE_SELECTOR) : null;
                if (!btn) return;

                e.preventDefault();
                if (e.stopPropagation) e.stopPropagation();

                if (btn._suppressNextClick) {
                    btn._suppressNextClick = false;
                    clearTimeout(btn._suppressClickTimer);
                    return;
                }

                togglePasswordVisibility(resolveInputForButton(btn), btn, e);
            });

            document.addEventListener('reset', function (e) {
                const form = e.target;
                if (!form || typeof form.querySelectorAll !== 'function') return;
                form.querySelectorAll('input[data-pw-toggle-enhanced="1"]').forEach(input => {
                    if (input.type === 'text') {
                        input.type = 'password';
                    }
                    const btn = findExistingToggleForInput(input);
                    if (btn) syncButtonVisualState(btn, input);
                });
            });
        }

        if (!window.__pwToggleObserverBound) {
            window.__pwToggleObserverBound = true;
            enhanceAllPasswordInputs(document);
            window.addEventListener('pageshow', () => enhanceAllPasswordInputs(document));

            if (typeof MutationObserver === 'function' && document.body) {
                const observer = new MutationObserver(mutations => {
                    for (const mutation of mutations) {
                        for (const node of mutation.addedNodes) {
                            if (node && node.nodeType === 1) {
                                enhanceAllPasswordInputs(node);
                            }
                        }
                    }
                });
                observer.observe(document.body, { childList: true, subtree: true });
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupDelegatedListeners);
    } else {
        setupDelegatedListeners();
    }
})(window, document);
