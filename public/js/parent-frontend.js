/**
 * Smart Classroom Attendance — Parent & Guardian Portal Frontend Runtime
 * Handles Dark Oxblood / Light Porcelain theme, collapsible desktop sidebar,
 * global child switcher, Linear Command Palette (Ctrl+K), notification bell
 * dropdown polling, mobile centered modals, instant nav progress bar, and toasts.
 */
(function () {
    'use strict';

    const THEME_KEY = 'parent_portal_theme';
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
        document.documentElement.setAttribute('data-parent-theme', resolved);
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

    window.setParentTheme = function (theme) {
        applyTheme(theme, true);
    };

    window.toggleParentTheme = function () {
        applyTheme(getTheme() === 'dark' ? 'light' : 'dark', true);
    };

    /* ── 2. Linear Toast Engine ───────────────────────────────────────────── */
    window.showToast = function (message, type = 'success', duration = 4200) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const tone = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'success';
        const iconMap = {
            success: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-emerald)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
            error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-danger)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
            warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-amber)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
            info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-rose)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        };

        const toast = document.createElement('div');
        toast.className = 'pf-toast is-' + tone;
        toast.style.setProperty('--pf-toast-dur', duration + 'ms');

        const iconSpan = document.createElement('span');
        iconSpan.style.display = 'inline-flex';
        iconSpan.innerHTML = iconMap[tone];

        const msgSpan = document.createElement('span');
        msgSpan.style.flex = '1';
        msgSpan.textContent = String(message ?? '');

        const bar = document.createElement('span');
        bar.className = 'pf-toast-bar';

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
        document.body.classList.toggle('pf-sidebar-collapsed', Boolean(collapsed));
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
        document.getElementById('pfAccountPopover')?.classList.remove('open');
        const dd = document.getElementById('pfNotifDropdown');
        if (dd) dd.classList.remove('open');
        document.getElementById('topNavNotifBtn')?.setAttribute('aria-expanded', 'false');
    }

    window.openPfModal = function (id) {
        closeAllPopovers();
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        const focusable = el.querySelector('input:not([type="hidden"]), select, textarea, button, a[href]');
        if (focusable) setTimeout(() => focusable.focus({ preventScroll: true }), 40);
    };

    window.closePfModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('open');
        el.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.pf-modal-backdrop.open')) {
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
            document.querySelectorAll('[data-parent-unread-count]').forEach((badge) => {
                badge.hidden = count <= 0;
                badge.textContent = count > 99 ? '99+' : String(count);
            });

            const markBtn = document.getElementById('pfNotifMarkAllBtn');
            if (markBtn) markBtn.hidden = count <= 0;

            const list = document.getElementById('topNavNotifList');
            if (!list) return;
            const items = Array.isArray(data.notifications) ? data.notifications : [];
            if (!items.length) {
                list.innerHTML = '<div class="pf-notif-dd-empty">No attendance alerts yet.</div>';
                return;
            }
            list.replaceChildren();
            items.forEach((n) => {
                const row = document.createElement('div');
                row.className = 'pf-notif-dd-item' + (n.is_read ? '' : ' is-unread');
                const dotEl = document.createElement('span');
                dotEl.className = 'pf-notif-dd-dot';
                if (n.is_read) dotEl.style.opacity = '0.25';

                const body = document.createElement('div');
                body.className = 'pf-notif-dd-body';
                const msg = document.createElement('div');
                msg.className = 'pf-notif-dd-msg';
                msg.textContent = String(n.message || 'Attendance update');
                const time = document.createElement('div');
                time.className = 'pf-notif-dd-time';
                time.textContent = String(n.created_at_human || n.time_ago || 'Just now');
                body.append(msg, time);
                row.append(dotEl, body);
                list.appendChild(row);
            });
        } catch (e) {
            // Silent fail on transient network issues
        } finally {
            notifFetching = false;
        }
    };

    window.markAllRead = async function () {
        const readUrl = document.body.dataset.notifReadUrl;
        if (!readUrl) return;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        try {
            const res = await fetch(readUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            });
            if (res.ok) {
                const dot = document.getElementById('topNavNotifDot');
                if (dot) dot.hidden = true;
                document.querySelectorAll('[data-parent-unread-count], [data-parent-alert-new]').forEach((el) => {
                    el.hidden = true;
                });
                const markBtn = document.getElementById('pfNotifMarkAllBtn');
                if (markBtn) markBtn.hidden = true;
                document.querySelectorAll('.pf-notif-dd-item.is-unread').forEach((el) => {
                    el.classList.remove('is-unread');
                });
                window.showToast('All alerts marked as read', 'success', 2600);
            }
        } catch (e) {
            window.showToast('Could not mark alerts as read', 'error');
        }
    };

    /* ── 6. Linear Command Palette (Ctrl+K) ───────────────────────────────── */
    let cmdSelectedIdx = 0;

    function getCommands() {
        return Array.isArray(window.__PF_COMMANDS__) ? window.__PF_COMMANDS__ : [];
    }

    function renderCommands(query) {
        const list = document.getElementById('cmdPaletteItems');
        const label = document.getElementById('cmdPaletteGroupLabel');
        if (!list) return;

        const q = String(query || '').trim().toLowerCase();
        const commands = getCommands();
        const filtered = q
            ? commands.filter((c) => {
                const hay = (c.label + ' ' + (c.hint || '') + ' ' + (c.keywords || '')).toLowerCase();
                return q.split(/\s+/).every((part) => hay.includes(part));
            })
            : commands;

        if (label) {
            label.textContent = q
                ? filtered.length + ' Result' + (filtered.length === 1 ? '' : 's')
                : 'Quick Navigation & Actions';
        }

        cmdSelectedIdx = 0;
        list.replaceChildren();

        if (!filtered.length) {
            const empty = document.createElement('div');
            empty.className = 'pf-cmd-empty';
            empty.textContent = 'No matching pages or actions for "' + query + '".';
            list.appendChild(empty);
            return;
        }

        filtered.forEach((cmd, idx) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'pf-cmd-item' + (idx === 0 ? ' is-selected' : '');
            btn.dataset.cmdIndex = String(idx);

            const ico = document.createElement('span');
            ico.className = 'pf-cmd-icon';
            ico.innerHTML = cmd.icon || '';

            const textWrap = document.createElement('span');
            textWrap.className = 'pf-cmd-text';
            const title = document.createElement('span');
            title.className = 'pf-cmd-title';
            title.textContent = cmd.label;
            const hint = document.createElement('span');
            hint.className = 'pf-cmd-hint';
            hint.textContent = cmd.hint || '';
            textWrap.append(title, hint);

            btn.append(ico, textWrap);
            btn.addEventListener('mouseenter', () => setSelectedCmd(idx));
            btn.addEventListener('click', () => executeCommand(cmd));
            list.appendChild(btn);
        });
    }

    function setSelectedCmd(idx) {
        const items = document.querySelectorAll('#cmdPaletteItems .pf-cmd-item');
        if (!items.length) return;
        cmdSelectedIdx = ((idx % items.length) + items.length) % items.length;
        items.forEach((el, i) => {
            el.classList.toggle('is-selected', i === cmdSelectedIdx);
            if (i === cmdSelectedIdx) el.scrollIntoView({ block: 'nearest' });
        });
    }

    function executeCommand(cmd) {
        window.closeCommandPalette();
        if (cmd.action === 'toggleTheme') {
            window.toggleParentTheme();
            return;
        }
        if (cmd.url) {
            triggerNavBar();
            window.location.href = cmd.url;
        }
    }

    window.openCommandPalette = function () {
        const overlay = document.getElementById('cmdPaletteOverlay');
        if (!overlay) return;
        closeAllPopovers();
        overlay.classList.add('open');
        overlay.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        const input = document.getElementById('cmdPaletteInput');
        if (input) {
            input.value = '';
            renderCommands('');
            setTimeout(() => input.focus(), 30);
        }
    };

    window.closeCommandPalette = function () {
        window.closePfModal('cmdPaletteOverlay');
    };

    /* ── 7. Global Child Switcher Sync ────────────────────────────────────── */
    function switchGlobalChild(childId) {
        const id = String(childId || '');
        if (!id) return;

        const submitExcuseBtn = document.getElementById('headerSubmitExcuseBtn');
        if (submitExcuseBtn && submitExcuseBtn.href) {
            try {
                const u = new URL(submitExcuseBtn.href, window.location.origin);
                u.searchParams.set('child_id', id);
                submitExcuseBtn.href = u.toString();
            } catch (e) {}
        }

        // If on Dashboard with in-place child panels, switch smoothly without full reload.
        if (typeof window.switchDashboardChild === 'function' && document.querySelector('[data-parent-child-panel]')) {
            if (window.switchDashboardChild(id)) {
                const sel = document.getElementById('globalChildSelect');
                if (sel) sel.value = id;
                document.querySelectorAll('[data-pf-pick-child]').forEach((btn) => {
                    btn.classList.toggle('is-active', btn.dataset.pfPickChild === id);
                });
                window.closePfModal('pfChildPickerModal');
                return;
            }
        }

        // Otherwise navigate current URL with child_id param.
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('child_id', id);
            url.searchParams.delete('page');
            triggerNavBar();
            window.location.href = url.toString();
        } catch (e) {}
    }

    window.switchParentGlobalChild = switchGlobalChild;

    /* ── 8. Instant Nav Progress Bar ──────────────────────────────────────── */
    function triggerNavBar() {
        const bar = document.getElementById('pfNavProgress');
        if (!bar) return;
        bar.classList.add('loading');
    }

    /* ── 9. Initialization ────────────────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', function () {
        applyTheme(getTheme(), false);

        try {
            if (!window.matchMedia('(max-width: 767.98px)').matches && localStorage.getItem(SIDEBAR_KEY) === 'true') {
                window.applyMini(true);
            }
        } catch (e) {}

        document.querySelectorAll('[data-action="toggle-theme"]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                window.toggleParentTheme();
            });
        });

        document.querySelectorAll('[data-theme-choice]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const choice = btn.getAttribute('data-theme-choice');
                if (choice) window.setParentTheme(choice);
            });
        });

        const accountBtn = document.getElementById('pfSidebarAccountBtn');
        const accountPopover = document.getElementById('pfAccountPopover');
        if (accountBtn && accountPopover) {
            accountBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const isOpen = accountPopover.classList.contains('open');
                closeAllPopovers();
                if (!isOpen) accountPopover.classList.add('open');
            });
        }

        const notifBtn = document.getElementById('topNavNotifBtn');
        const notifDd = document.getElementById('pfNotifDropdown');
        if (notifBtn && notifDd) {
            notifBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const isOpen = notifDd.classList.contains('open');
                closeAllPopovers();
                if (!isOpen) {
                    notifDd.classList.add('open');
                    notifBtn.setAttribute('aria-expanded', 'true');
                    window.refreshNotificationBell();
                }
            });
        }

        document.addEventListener('click', (e) => {
            if (!e.target.closest('#pfAccountPopover, #pfSidebarAccountBtn, #pfNotifDropdown, #topNavNotifBtn')) {
                closeAllPopovers();
            }
        });

        document.querySelectorAll('[data-close-modal]').forEach((btn) => {
            btn.addEventListener('click', () => {
                window.closePfModal(btn.getAttribute('data-close-modal'));
            });
        });

        document.querySelectorAll('.pf-modal-backdrop').forEach((backdrop) => {
            backdrop.addEventListener('click', (e) => {
                if (e.target === backdrop) {
                    window.closePfModal(backdrop.id);
                }
            });
        });

        const globalChildSelect = document.getElementById('globalChildSelect');
        if (globalChildSelect) {
            globalChildSelect.addEventListener('change', (e) => {
                switchGlobalChild(e.target.value);
            });
        }

        document.querySelectorAll('[data-pf-pick-child]').forEach((btn) => {
            btn.addEventListener('click', () => {
                switchGlobalChild(btn.dataset.pfPickChild);
            });
        });

        document.querySelectorAll('[data-open-child-picker]').forEach((btn) => {
            btn.addEventListener('click', () => {
                if (document.getElementById('pfChildPickerModal')) {
                    window.openPfModal('pfChildPickerModal');
                }
            });
        });

        const cmdInput = document.getElementById('cmdPaletteInput');
        if (cmdInput) {
            cmdInput.addEventListener('input', (e) => renderCommands(e.target.value));
            cmdInput.addEventListener('keydown', (e) => {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    setSelectedCmd(cmdSelectedIdx + 1);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    setSelectedCmd(cmdSelectedIdx - 1);
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    const active = document.querySelector('#cmdPaletteItems .pf-cmd-item.is-selected');
                    if (active) active.click();
                }
            });
        }

        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                const overlay = document.getElementById('cmdPaletteOverlay');
                if (overlay?.classList.contains('open')) {
                    window.closeCommandPalette();
                } else {
                    window.openCommandPalette();
                }
                return;
            }
            if (e.key === 'Escape') {
                closeAllPopovers();
                document.querySelectorAll('.pf-modal-backdrop.open').forEach((m) => {
                    window.closePfModal(m.id);
                });
            }
        });

        document.querySelectorAll('a[href]').forEach((link) => {
            link.addEventListener('click', (e) => {
                const href = link.getAttribute('href') || '';
                if (
                    e.defaultPrevented ||
                    e.metaKey ||
                    e.ctrlKey ||
                    e.shiftKey ||
                    link.target === '_blank' ||
                    link.hasAttribute('download') ||
                    href.startsWith('#') ||
                    href.startsWith('javascript:')
                ) {
                    return;
                }
                triggerNavBar();
            });
        });

        // Unread counts are already server-rendered by SidebarComposer, and opening the bell
        // fetches immediately; keep a gentle 120s background poll only while the tab is visible.
        if (document.body.dataset.notifPollUrl) {
            setInterval(() => {
                if (document.visibilityState === 'visible') {
                    window.refreshNotificationBell();
                }
            }, 120000);
        }
    });
})();
