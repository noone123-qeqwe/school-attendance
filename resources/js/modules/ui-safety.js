/**
 * Shared CSP-safe UI helpers bundled via Vite.
 * Provides delegated attribute actions. Copy buttons use data-copy (public/js/motion.js).
 */
export function initDelegatedActions() {
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-ui-action]');
        if (!trigger) return;

        if (trigger.getAttribute('data-ui-action') === 'dismiss-flash') {
            const flash = trigger.closest('.flash-ok, .flash-error, [role="alert"]');
            flash?.remove();
        }
    });
}

if (typeof window !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initDelegatedActions, { once: true });
    } else {
        initDelegatedActions();
    }
}
