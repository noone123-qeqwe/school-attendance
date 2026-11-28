/**
 * Smart Classroom Attendance — Teacher Portal Frontend Runtime
 * Handles Dark Oxblood / Light Porcelain theme, collapsible desktop sidebar,
 * Linear Command Palette (Ctrl+K), notification bell dropdown polling,
 * mobile centered modals, instant nav progress bar, and toast notifications.
 */
(function () {
    'use strict';

    const THEME_KEY = 'teacher_portal_theme';
    const SIDEBAR_KEY = 'sidebarMini';

    /* ── 1. Theme System (Dark Oxblood / Light Porcelain) ─────────────────── */
    function getTheme() {
        try {
            const saved = localStorage.getItem(THEME_KEY);
            return saved === 'light' ? 'light' : 'dark';
        } catch (e) {
            return 'dark';
        }
    }

    function applyTheme(theme, announce) {
        const resolved = theme === 'light' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-teacher-theme', resolved);
        document.documentElement.classList.toggle('dark', resolved === 'dark');
        try {
            localStorage.setItem(THEME_KEY, resolved);
        } catch (e) {}

        const metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) {
            metaTheme.setAttribute('content', resolved === 'light' ? '#F8F5F6' : '#0B0708');
        }

        document.querySelectorAll('[data-theme-choice]').forEach((btn) => {
            const isMatch = btn.getAttribute('data-theme-choice') === resolved;
            btn.classList.toggle('active', isMatch);
            btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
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

    window.setTeacherTheme = function (theme) {
        applyTheme(theme, true);
    };

    window.toggleTeacherTheme = function () {
        applyTheme(getTheme() === 'dark' ? 'light' : 'dark', true);
    };

    /* ── 2. Linear Toast Engine ───────────────────────────────────────────── */
    window.showToast = function (message, type = 'success', duration = 4200) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const tone = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'success';
        const iconMap = {
            success: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-emerald)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
            error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-danger)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
            warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-amber)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
            info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-rose)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        };

        const toast = document.createElement('div');
        toast.className = 'tf-toast is-' + tone;
        toast.style.setProperty('--tf-toast-dur', duration + 'ms');

        const iconSpan = document.createElement('span');
        iconSpan.style.display = 'inline-flex';
        iconSpan.innerHTML = iconMap[tone];

        const msgSpan = document.createElement('span');
        msgSpan.style.flex = '1';
        msgSpan.textContent = String(message ?? '');

        const bar = document.createElement('span');
        bar.className = 'tf-toast-bar';

        toast.append(iconSpan, msgSpan, bar);
        container.appendChild(toast);

        const remove = () => {
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 180ms ease';
            setTimeout(() => toast.remove(), 200);
        };
        toast.addEventListener('click', remove);
        setTimeout(remove, duration);
    };
    window.showPremiumToast = window.showToast;

    /* ── 3. Collapsible Desktop Sidebar ───────────────────────────────────── */
    window.applyMini = function (collapsed) {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar) return;
        sidebar.classList.toggle('collapsed', Boolean(collapsed));
        document.body.classList.toggle('tf-sidebar-collapsed', Boolean(collapsed));
        const toggleBtn = document.getElementById('burgerBtn');
        if (toggleBtn) {
            toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
        const compactToggle = document.getElementById('compactToggle');
        if (compactToggle) compactToggle.checked = Boolean(collapsed);
    };

    window.toggleSidebar = function () {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar) return;
        const next = !sidebar.classList.contains('collapsed');
        window.applyMini(next);
        try {
            localStorage.setItem(SIDEBAR_KEY, String(next));
        } catch (e) {}
    };

    /* ── 4. Modals & Popovers ─────────────────────────────────────────────── */
    function closeAllPopovers() {
        document.getElementById('tfAccountPopover')?.classList.remove('open');
        const dd = document.getElementById('tfNotifDropdown');
        if (dd) dd.classList.remove('open');
        document.getElementById('topNavNotifBtn')?.setAttribute('aria-expanded', 'false');
    }

    window.openTfModal = function (id) {
        closeAllPopovers();
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        const focusable = el.querySelector('input:not([type="hidden"]), select, textarea, button, a[href]');
        if (focusable) setTimeout(() => focusable.focus({ preventScroll: true }), 40);
    };

    window.closeTfModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('open');
        el.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.tf-modal-backdrop.open')) {
            document.body.style.overflow = '';
        }
    };

    /* ── 5. Notifications Bell Dropdown Polling ───────────────────────────── */
    let notifFetching = false;
    window.refreshNotificationBell = async function () {
        if (notifFetching) return;
        const pollUrl = document.body.dataset.notifPollUrl;
        if (!pollUrl) return;
        notifFetching = true;
        try {
            const res = await fetch(pollUrl, { headers: { Accept: 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            const count = Number(data.unread_count || 0);
            const dot = document.getElementById('topNavNotifDot');
            if (dot) dot.hidden = count <= 0;
            const badgeNum = document.getElementById('topNavNotifCount');
            if (badgeNum) {
                badgeNum.hidden = count <= 0;
                badgeNum.textContent = count > 99 ? '99+' : String(count);
            }

            const markBtn = document.getElementById('tfNotifMarkAllBtn');
            if (markBtn) markBtn.hidden = count <= 0;

            const list = document.getElementById('topNavNotifList');
            if (!list) return;
            const items = Array.isArray(data.notifications) ? data.notifications : [];
            if (!items.length) {
                list.innerHTML = '<div class="tf-notif-dd-empty">No notifications yet.</div>';
                return;
            }
            list.replaceChildren();
            items.forEach((n) => {
                const row = document.createElement('div');
                row.className = 'tf-notif-dd-item' + (n.is_read ? '' : ' is-unread');
                const dotEl = document.createElement('span');
                dotEl.className = 'tf-notif-dd-dot';
                if (n.is_read) dotEl.style.opacity = '0.25';

                const body = document.createElement('div');
                body.className = 'tf-notif-dd-body';
                const msg = document.createElement('div');
                msg.className = 'tf-notif-dd-msg';
                msg.textContent = String(n.message || '');
                const time = document.createElement('div');
                time.className = 'tf-notif-dd-time';
                time.textContent = String(n.created_at_human || '');
                body.append(msg, time);
                row.append(dotEl, body);
                list.appendChild(row);
            });
        } catch (e) {
            // Silent retry on next open
        } finally {
            notifFetching = false;
        }
    };

    window.markAllRead = async function () {
        const readUrl = document.body.dataset.notifReadUrl;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        if (!readUrl) return;
        try {
            const res = await fetch(readUrl, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            });
            if (res.ok) {
                window.refreshNotificationBell();
                window.showToast('All notifications marked as read.', 'success', 2600);
            }
        } catch (e) {}
    };

    /* ── 6. Linear Command Palette (Ctrl+K) ───────────────────────────────── */
    function initCommandPalette() {
        const overlay = document.getElementById('cmdPaletteOverlay');
        const input = document.getElementById('cmdPaletteInput');
        const listEl = document.getElementById('cmdPaletteItems');
        const groupLabel = document.getElementById('cmdPaletteGroupLabel');
        if (!overlay || !input || !listEl) return;

        const items = Array.isArray(window.__TF_COMMANDS__) ? window.__TF_COMMANDS__ : [];
        let filtered = items.slice();
        let activeIdx = 0;

        function render() {
            listEl.replaceChildren();
            if (groupLabel) {
                groupLabel.textContent = input.value.trim()
                    ? `Matching Results (${filtered.length})`
                    : 'Quick Navigation & Actions';
            }
            if (!filtered.length) {
                listEl.innerHTML = '<div class="tf-notif-dd-empty">No matching classes or commands.</div>';
                return;
            }
            filtered.forEach((item, idx) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'tf-cmd-item' + (idx === activeIdx ? ' active' : '');
                btn.dataset.cmdIdx = String(idx);
                btn.innerHTML = `
                    <span class="tf-cmd-item-left">
                        <span class="tf-cmd-item-icon">${item.icon || ''}</span>
                        <span class="tf-cmd-item-copy">
                            <strong></strong>
                            <span></span>
                        </span>
                    </span>
                    <span class="tf-cmd-enter">↵</span>
                `;
                btn.querySelector('strong').textContent = item.label || '';
                btn.querySelector('span.tf-cmd-item-copy span').textContent = item.hint || '';
                btn.addEventListener('mouseenter', () => {
                    activeIdx = idx;
                    syncActive();
                });
                btn.addEventListener('click', () => execute(item));
                listEl.appendChild(btn);
            });
        }

        function syncActive() {
            listEl.querySelectorAll('.tf-cmd-item').forEach((el, idx) => {
                el.classList.toggle('active', idx === activeIdx);
                if (idx === activeIdx) el.scrollIntoView({ block: 'nearest' });
            });
        }

        function execute(item) {
            closePalette();
            if (!item) return;
            if (item.action === 'toggleTheme') {
                window.toggleTeacherTheme();
                return;
            }
            if (item.url) {
                startNavProgress();
                window.location.assign(item.url);
            }
        }

        function openPalette() {
            closeAllPopovers();
            overlay.classList.add('open');
            overlay.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            input.value = '';
            filtered = items.slice();
            activeIdx = 0;
            render();
            setTimeout(() => input.focus({ preventScroll: true }), 20);
        }

        function closePalette() {
            overlay.classList.remove('open');
            overlay.setAttribute('aria-hidden', 'true');
            if (!document.querySelector('.tf-modal-backdrop.open')) {
                document.body.style.overflow = '';
            }
        }

        input.addEventListener('input', () => {
            const q = input.value.trim().toLowerCase();
            filtered = !q
                ? items.slice()
                : items.filter((item) => ((item.label || '') + ' ' + (item.hint || '') + ' ' + (item.keywords || '')).toLowerCase().includes(q));
            activeIdx = 0;
            render();
        });

        input.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (filtered.length) {
                    activeIdx = (activeIdx + 1) % filtered.length;
                    syncActive();
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (filtered.length) {
                    activeIdx = (activeIdx - 1 + filtered.length) % filtered.length;
                    syncActive();
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (filtered[activeIdx]) execute(filtered[activeIdx]);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closePalette();
            }
        });

        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) closePalette();
        });

        window.openCommandPalette = openPalette;
        window.closeCommandPalette = closePalette;
    }

    /* ── 7. Instant Navigation Progress Bar ───────────────────────────────── */
    function startNavProgress() {
        const bar = document.getElementById('tfNavProgress');
        if (!bar) return;
        bar.classList.remove('done');
        bar.classList.add('loading');
    }

    function resetNavProgress() {
        const bar = document.getElementById('tfNavProgress');
        if (!bar) return;
        bar.classList.remove('loading', 'done');
    }

    window.addEventListener('pageshow', resetNavProgress);

    /* ── 8. Global Boot & Event Wiring ────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', () => {
        applyTheme(getTheme(), false);

        try {
            if (!window.matchMedia('(max-width: 767.98px)').matches && localStorage.getItem(SIDEBAR_KEY) === 'true') {
                window.applyMini(true);
            }
        } catch (e) {}

        initCommandPalette();

        // Sidebar Account Popover
        const accBtn = document.getElementById('tfSidebarAccountBtn');
        const accPopover = document.getElementById('tfAccountPopover');
        if (accBtn && accPopover) {
            accBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const willOpen = !accPopover.classList.contains('open');
                closeAllPopovers();
                if (willOpen) accPopover.classList.add('open');
            });
        }

        // Notifications Bell Dropdown
        const notifBtn = document.getElementById('topNavNotifBtn');
        const notifDd = document.getElementById('tfNotifDropdown');
        if (notifBtn && notifDd) {
            notifBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const willOpen = !notifDd.classList.contains('open');
                closeAllPopovers();
                if (willOpen) {
                    notifDd.classList.add('open');
                    notifBtn.setAttribute('aria-expanded', 'true');
                    window.refreshNotificationBell();
                }
            });
        }

        document.addEventListener('click', (e) => {
            if (!e.target.closest('#tfAccountPopover, #tfSidebarAccountBtn, #tfNotifDropdown, #topNavNotifBtn')) {
                closeAllPopovers();
            }

            // Close modal triggers
            const closeBtn = e.target.closest('[data-close-modal]');
            if (closeBtn) {
                window.closeTfModal(closeBtn.getAttribute('data-close-modal'));
                return;
            }

            // Clicking directly on backdrop closes modal
            if (e.target.classList?.contains('tf-modal-backdrop') && e.target.id) {
                window.closeTfModal(e.target.id);
                return;
            }

            // Instant progress bar on internal links
            const link = e.target.closest('a[href]');
            if (
                link &&
                !e.defaultPrevented &&
                !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey &&
                link.target !== '_blank' &&
                !link.hasAttribute('download')
            ) {
                const href = link.getAttribute('href') || '';
                if (href && !href.startsWith('#') && !href.startsWith('javascript:') && !href.startsWith('mailto:')) {
                    try {
                        const url = new URL(link.href, window.location.origin);
                        if (url.origin === window.location.origin && url.href !== window.location.href) {
                            startNavProgress();
                        }
                    } catch (err) {}
                }
            }
        });

        // Theme toggle buttons
        document.querySelectorAll('[data-action="toggle-theme"]').forEach((btn) => {
            btn.addEventListener('click', () => window.toggleTeacherTheme());
        });

        // Compact Sidebar checkbox (Settings -> Preferences)
        const compactToggle = document.getElementById('compactToggle');
        if (compactToggle) {
            compactToggle.addEventListener('change', () => {
                const next = Boolean(compactToggle.checked);
                window.applyMini(next);
                try {
                    localStorage.setItem(SIDEBAR_KEY, String(next));
                } catch (e) {}
            });
        }

        // Global keyboard shortcuts (Ctrl+K / Cmd+K & Escape)
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                window.openCommandPalette?.();
                return;
            }
            if (e.key === 'Escape') {
                closeAllPopovers();
                document.querySelectorAll('.tf-modal-backdrop.open').forEach((m) => {
                    if (m.id) window.closeTfModal(m.id);
                });
            }
        });
    });
})();
