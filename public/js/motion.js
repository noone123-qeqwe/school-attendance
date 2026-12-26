// The number on the bell gives one small pulse when new alerts arrive (all other motion is in css/motion.css).
document.addEventListener('DOMContentLoaded', () => {
    const badge = document.getElementById('topNavNotifCount') || document.getElementById('topNavNotifBadge');
    if (!badge || !badge.animate) return;
    const count = () => (badge.hidden ? 0 : parseInt(badge.textContent, 10) || 0);
    let last = count();
    new MutationObserver(() => {
        const now = count();
        if (now > last && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            badge.animate({ scale: [1, 1.25, 1] }, { duration: 240, easing: 'ease-out' });
        }
        last = now;
    }).observe(badge, { attributes: true, attributeFilter: ['hidden'], childList: true, characterData: true, subtree: true });
});
