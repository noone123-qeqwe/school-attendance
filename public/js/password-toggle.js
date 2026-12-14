/**
 * Smart Attendance - Universal Password Visibility Toggle
 * Handles mobile touch (pointerdown/touchstart), desktop mouse (click), and keyboard (Space/Enter).
 * Prevents touch cancellation, prevents virtual keyboard dismissal, preserves selection range.
 */
(function(window, document) {
    'use strict';

    if (window.__pwToggleBound) {
        return;
    }

    function syncButtonVisualState(button, input) {
        if (!button || !input) return;
        const isVisible = (input.type === 'text');
        const showSvg = button.querySelector('.eye-svg--show');
        const hideSvg = button.querySelector('.eye-svg--hide');
        if (showSvg && hideSvg) {
            if (isVisible) {
                showSvg.setAttribute('hidden', '');
                hideSvg.removeAttribute('hidden');
            } else {
                showSvg.removeAttribute('hidden');
                hideSvg.setAttribute('hidden', '');
            }
        } else {
            const icon = button.querySelector('i');
            if (icon) {
                icon.className = isVisible ? 'bi bi-eye-slash' : 'bi bi-eye';
            }
        }
        const isConf = input.name === 'password_confirmation' ||
                       (input.id && (input.id.includes('2') || input.id.includes('conf') || input.id.endsWith('_confirmation')));
        const label = isVisible
            ? (isConf ? 'Hide password confirmation' : 'Hide password')
            : (isConf ? 'Show password confirmation' : 'Show password');
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
        button.setAttribute('aria-pressed', isVisible ? 'true' : 'false');
    }

    function togglePasswordVisibility(inputTarget, btnElement, event) {
        if (event) {
            if (event._pwToggled) return;
            event._pwToggled = true;
            if (event.preventDefault) event.preventDefault();
            if (event.stopPropagation) event.stopPropagation();
        }

        // Resolve button element
        let button = btnElement;
        if (!button && event && event.target && event.target.closest) {
            button = event.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]');
        }

        // Resolve input element
        let input = null;
        if (typeof inputTarget === 'string') {
            input = document.getElementById(inputTarget);
        } else if (inputTarget && inputTarget.nodeType === 1) {
            input = inputTarget;
        }

        if (!input && button) {
            const targetId = button.getAttribute('data-toggle-password') || button.getAttribute('aria-controls');
            if (targetId) input = document.getElementById(targetId);
            if (!input && button.parentElement) {
                input = button.parentElement.querySelector('input[type="password"], input[type="text"]');
            }
        }
        if (!input) return;

        if (!button) {
            const id = input.id;
            if (id) {
                button = document.querySelector(`button[data-toggle-password="${id}"], button[aria-controls="${id}"], button[onclick*="${id}"]`);
            }
            if (!button && input.parentElement) {
                button = input.parentElement.querySelector('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]');
            }
        }

        // Capture current focus state, value, and selection range
        const isCurrentlyFocused = (document.activeElement === input);
        const currentValue = input.value;
        let start = null;
        let end = null;
        try {
            start = input.selectionStart;
            end = input.selectionEnd;
        } catch (err) {}

        // Toggle visibility state
        input.type = (input.type === 'password') ? 'text' : 'password';
        if (input.value !== currentValue) {
            input.value = currentValue;
        }

        // Synchronize button icon and accessibility attributes
        syncButtonVisualState(button, input);

        // Keep input focus and restore selection position if it was active
        if (isCurrentlyFocused) {
            try {
                input.focus({ preventScroll: true });
                if (start !== null && end !== null) {
                    input.setSelectionRange(start, end);
                }
            } catch (err) {}
        }
    }

    // Expose global functions for inline onclick handlers and backwards compatibility
    window.togglePassword = togglePasswordVisibility;
    window.toggleEye = togglePasswordVisibility;
    window.togglePw = togglePasswordVisibility;

    function resolveInputForButton(btn) {
        if (!btn) return null;
        const targetId = btn.getAttribute('data-toggle-password') || btn.getAttribute('aria-controls');
        let input = targetId ? document.getElementById(targetId) : null;
        if (!input && btn.parentElement) {
            input = btn.parentElement.querySelector('input[type="password"], input[type="text"]');
        }
        return input;
    }

    // Delegated event listener setup
    function setupDelegatedListeners() {
        if (window.__pwToggleBound) return;
        window.__pwToggleBound = true;

        // 1. Pointerdown (touch and mouse down):
        // Prevents input blur and virtual keyboard dismissal on mobile, executes toggle instantly
        document.addEventListener('pointerdown', function(e) {
            if (e.button !== undefined && e.button !== 0) return;
            const btn = e.target && e.target.closest ? e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]') : null;
            if (!btn) return;

            e.preventDefault(); // Prevents input from losing focus / keyboard closing
            btn._suppressNextClick = true;
            clearTimeout(btn._suppressClickTimer);
            btn._suppressClickTimer = setTimeout(function() {
                btn._suppressNextClick = false;
            }, 1200);

            togglePasswordVisibility(resolveInputForButton(btn), btn, e);
        });

        // 2. Touchstart fallback for environments without PointerEvent
        if (!window.PointerEvent) {
            document.addEventListener('touchstart', function(e) {
                const btn = e.target && e.target.closest ? e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]') : null;
                if (!btn) return;
                e.preventDefault();
                btn._suppressNextClick = true;
                clearTimeout(btn._suppressClickTimer);
                btn._suppressClickTimer = setTimeout(function() {
                    btn._suppressNextClick = false;
                }, 1200);
                togglePasswordVisibility(resolveInputForButton(btn), btn, e);
            }, { passive: false });
        }

        // 3. Click handler (keyboard Space/Enter activation, screen readers, and synthetic clicks)
        document.addEventListener('click', function(e) {
            const btn = e.target && e.target.closest ? e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]') : null;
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
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupDelegatedListeners);
    } else {
        setupDelegatedListeners();
    }
})(window, document);
