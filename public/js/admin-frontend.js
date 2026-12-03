/**
 * Smart Classroom Attendance — Admin Portal Frontend Runtime
 * Handles Dark Oxblood / Light Porcelain theme, collapsible desktop sidebar,
 * account popover, notification dropdown (lazy-loaded on click + visible-tab poll),
 * mobile More sheet & centered modals, toast notifications, and nav progress bar.
 */
(function () {
    'use strict';

    const THEME_KEY = 'admin_portal_theme';
    const SIDEBAR_KEY = 'sidebarMini';

    /* ── 1. Theme System (Dark Oxblood / Light Porcelain) ─────────────────── */
    function getTheme() {
        try {
            return localStorage.getItem(THEME_KEY) === 'light' ? 'light' : 'dark';
        } catch (e) {
            return 'dark';
        }
    }

    function applyTheme(theme, announce) {
        const resolved = theme === 'light' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-admin-theme', resolved);
        document.documentElement.classList.toggle('dark', resolved === 'dark');
        try {
            localStorage.setItem(THEME_KEY, resolved);
        } catch (e) {}

        const metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) {
            metaTheme.setAttribute('content', resolved === 'light' ? '#F8F5F6' : '#0B0708');
        }

        document.querySelectorAll('[data-theme-choice]').forEach((btn) => {
            const match = btn.getAttribute('data-theme-choice') === resolved;
            btn.classList.toggle('active', match);
            btn.classList.toggle('is-selected', match);
            btn.setAttribute('aria-pressed', String(match));
        });

        document.querySelectorAll('[data-theme-icon-sun]').forEach((el) => {
            el.style.display = resolved === 'dark' ? 'inline-block' : 'none';
        });
        document.querySelectorAll('[data-theme-icon-moon]').forEach((el) => {
            el.style.display = resolved === 'light' ? 'inline-block' : 'none';
        });

        if (announce && typeof window.showToast === 'function') {
            window.showToast(
                resolved === 'light' ? 'Switched to Light Porcelain' : 'Switched to Dark Oxblood',
                'info',
                2400
            );
        }
    }

    window.setAdminTheme = function (theme) {
        applyTheme(theme, true);
    };
    window.toggleAdminTheme = function () {
        applyTheme(getTheme() === 'dark' ? 'light' : 'dark', true);
    };

    /* ── 2. Linear Toast Engine ───────────────────────────────────────────── */
    window.showToast = function (message, type = 'success', duration = 4200) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const tone = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'success';
        const iconMap = {
            success: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--af-emerald)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
            error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--af-danger)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
            warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--af-amber)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
            info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--af-rose)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        };

        const toast = document.createElement('div');
        toast.className = 'af-toast is-' + tone;
        toast.style.setProperty('--af-toast-dur', duration + 'ms');

        const iconSpan = document.createElement('span');
        iconSpan.style.display = 'inline-flex';
        iconSpan.innerHTML = iconMap[tone];

        const msgSpan = document.createElement('span');
        msgSpan.style.flex = '1';
        msgSpan.textContent = String(message ?? '');

        toast.append(iconSpan, msgSpan);
        container.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            setTimeout(() => toast.remove(), 220);
        }, duration);
    };

    /* ── 3. Centered Modal Controller ─────────────────────────────────────── */
    window.openAfModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    };

    window.closeAfModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('open');
        el.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.af-modal-backdrop.open')) {
            document.body.style.overflow = '';
        }
    };

    window.openDsModal = window.openAfModal;
    window.closeDsModal = window.closeAfModal;

    /* ── 4. Collapsible Desktop Sidebar ───────────────────────────────────── */
    function initSidebar() {
        try {
            if (localStorage.getItem(SIDEBAR_KEY) === '1') {
                document.body.classList.add('af-sidebar-collapsed');
            }
        } catch (e) {}

        const toggleBtn = document.getElementById('afSidebarToggleBtn');
        toggleBtn?.addEventListener('click', () => {
            const collapsed = document.body.classList.toggle('af-sidebar-collapsed');
            try {
                localStorage.setItem(SIDEBAR_KEY, collapsed ? '1' : '0');
            } catch (e) {}
        });

        window.adminSidebarToggle = function () {
            toggleBtn?.click();
        };
    }

    /* ── 5. Account Popover ───────────────────────────────────────────────── */
    function initAccountPopover() {
        const trigger = document.getElementById('afAccountTriggerBtn');
        const popover = document.getElementById('afAccountPopover');
        if (!trigger || !popover) return;

        trigger.addEventListener('click', (e) => {
            e.stopPropagation();
            const opening = !popover.classList.contains('open');
            popover.classList.toggle('open', opening);
            trigger.setAttribute('aria-expanded', String(opening));
        });

        document.addEventListener('click', (e) => {
            if (!popover.contains(e.target) && !trigger.contains(e.target)) {
                popover.classList.remove('open');
                trigger.setAttribute('aria-expanded', 'false');
            }
        });
    }

    /* ── 6. Notification Bell Dropdown (Lazy on Open + Gentle Visible Poll) ─ */
    function initNotifications() {
        const btn = document.getElementById('topNavNotifBtn');
        const dropdown = document.getElementById('afNotifDropdown');
        const listEl = document.getElementById('topNavNotifList');
        const dotEl = document.getElementById('topNavNotifDot');
        const badgeEl = document.getElementById('topNavNotifBadge');
        const markAllBtn = document.getElementById('afNotifMarkAllBtn');

        if (!btn || !dropdown) return;

        let loadedOnce = false;
        const pollUrl = btn.dataset.pollUrl || '/notifications/poll';
        const markAllUrl = btn.dataset.markAllUrl || '/admin/notifications/mark-all-read';
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        function updateUnreadBadges(count) {
            const n = Math.max(0, Number(count) || 0);
            if (dotEl) dotEl.hidden = n === 0;
            if (badgeEl) {
                badgeEl.textContent = n > 99 ? '99+' : String(n);
                badgeEl.hidden = n === 0;
            }
            if (markAllBtn) markAllBtn.hidden = n === 0;
        }

        function renderItems(items) {
            if (!listEl) return;
            listEl.replaceChildren();
            if (!Array.isArray(items) || items.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'af-notif-dd-empty';
                empty.textContent = 'You are all caught up — no unread notifications.';
                listEl.appendChild(empty);
                return;
            }

            items.slice(0, 12).forEach((item) => {
                const row = document.createElement('div');
                row.className = 'af-notif-dd-item' + (!item.is_read ? ' is-unread' : '');

                const dot = document.createElement('span');
                dot.className = 'af-notif-dd-dot';
                if (item.is_read) dot.style.opacity = '0.25';

                const body = document.createElement('div');
                body.className = 'af-notif-dd-body';
                const msg = document.createElement('div');
                msg.className = 'af-notif-dd-msg';
                msg.textContent = item.message || item.title || 'Notification';
                const time = document.createElement('div');
                time.className = 'af-notif-dd-time';
                time.textContent = item.time_ago || item.created_at_human || '';

                body.append(msg, time);
                row.append(dot, body);
                listEl.appendChild(row);
            });
        }

        async function fetchNotifications() {
            try {
                const res = await fetch(pollUrl, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    cache: 'no-store',
                });
                if (!res.ok) return;
                const data = await res.json();
                loadedOnce = true;
                updateUnreadBadges(data.unread_count ?? data.count ?? 0);
                renderItems(data.notifications || data.items || []);
            } catch (e) {}
        }

        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const opening = !dropdown.classList.contains('open');
            dropdown.classList.toggle('open', opening);
            btn.setAttribute('aria-expanded', String(opening));
            if (opening) {
                fetchNotifications();
            }
        });

        document.addEventListener('click', (e) => {
            if (!dropdown.contains(e.target) && !btn.contains(e.target)) {
                dropdown.classList.remove('open');
                btn.setAttribute('aria-expanded', 'false');
            }
        });

        markAllBtn?.addEventListener('click', async () => {
            try {
                const res = await fetch(markAllUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                        Accept: 'application/json',
                    },
                });
                if (res.ok) {
                    updateUnreadBadges(0);
                    renderItems([]);
                    window.showToast?.('All notifications marked as read.', 'success');
                }
            } catch (e) {}
        });

        // Gentle background poll only when tab is visible
        setInterval(() => {
            if (document.visibilityState === 'visible' && loadedOnce) {
                fetchNotifications();
            }
        }, 120000);
    }

    /* ── 7. Modal Triggers, Escape Key, Nav Progress Bar ──────────────────── */
    function initGlobalHandlers() {
        document.addEventListener('click', (e) => {
            const openTrigger = e.target.closest('[data-open-af-modal]');
            if (openTrigger) {
                e.preventDefault();
                window.openAfModal(openTrigger.getAttribute('data-open-af-modal'));
                return;
            }

            const closeTrigger = e.target.closest('[data-close-modal]');
            if (closeTrigger) {
                e.preventDefault();
                window.closeAfModal(closeTrigger.getAttribute('data-close-modal'));
                return;
            }

            if (e.target.classList?.contains('af-modal-backdrop')) {
                window.closeAfModal(e.target.id);
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                document.querySelectorAll('.af-modal-backdrop.open').forEach((m) => {
                    window.closeAfModal(m.id);
                });
                document.getElementById('afAccountPopover')?.classList.remove('open');
                document.getElementById('afNotifDropdown')?.classList.remove('open');
            }
        });

        // Instant top navigation progress feedback
        const bar = document.getElementById('afNavProgress');
        if (bar) {
            document.addEventListener('click', (e) => {
                const link = e.target.closest('a[href]');
                if (!link || link.target === '_blank' || link.hasAttribute('download')) return;
                if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
                const href = link.getAttribute('href') || '';
                if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;
                try {
                    const url = new URL(href, window.location.origin);
                    if (url.origin !== window.location.origin) return;
                    if (url.pathname === window.location.pathname && url.search === window.location.search) return;
                    bar.classList.add('is-active');
                } catch (err) {}
            });
            window.addEventListener('pageshow', () => bar.classList.remove('is-active'));
        }
    }

    /* ── Boot ─────────────────────────────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', () => {
        applyTheme(getTheme(), false);
        initSidebar();
        initAccountPopover();
        initNotifications();
        initGlobalHandlers();

        document.querySelectorAll('[data-theme-toggle-btn]').forEach((b) => {
            b.addEventListener('click', () => window.toggleAdminTheme());
        });
        document.querySelectorAll('[data-theme-choice]').forEach((b) => {
            b.addEventListener('click', () => window.setAdminTheme(b.getAttribute('data-theme-choice')));
        });
    });
})();
