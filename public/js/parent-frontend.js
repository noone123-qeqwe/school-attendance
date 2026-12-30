/**
 * Smart Classroom Attendance — Parent & Guardian Portal Frontend Runtime
 * Dark Oxblood Design System: collapsible desktop sidebar, global child switcher,
 * Linear Command Palette (Ctrl+K), accessible modals with focus trap & confirm dialog,
 * notification bell dropdown polling with Reverb backoff,
 * instant nav progress bar, and semantic toasts.
 */
(function () {
    'use strict';

    const THEME_KEY = 'parent_portal_theme';
    const SIDEBAR_KEY = 'sidebarMini';
    const FOCUSABLE_SELECTOR = [
        'a[href]:not([tabindex="-1"])',
        'button:not([disabled]):not([tabindex="-1"])',
        'input:not([type="hidden"]):not([disabled]):not([tabindex="-1"])',
        'select:not([disabled]):not([tabindex="-1"])',
        'textarea:not([disabled]):not([tabindex="-1"])',
        '[tabindex]:not([tabindex="-1"])',
    ].join(', ');

    /* ── 1. Enforce Dark Oxblood Theme ────────────────────────────────────── */
    function enforceDarkOxblood() {
        document.documentElement.setAttribute('data-parent-theme', 'dark');
        document.documentElement.classList.add('dark');
        try {
            localStorage.removeItem(THEME_KEY);
        } catch (e) {}

        const metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) {
            metaTheme.setAttribute('content', '#0E0709');
        }
    }

    /* ── 2. Linear Toast Engine (with Reverb event type mapping) ──────────── */
    function resolveToastTone(type) {
        const raw = String(type || 'info').trim().toLowerCase();
        if (['success', 'checkin', 'present', 'excuse_approved'].includes(raw)) {
            return 'success';
        }
        if (['error', 'danger', 'absence', 'absence_alert', 'absent_alert', 'warning_3', 'warning_consecutive_3', 'excuse_rejected'].includes(raw)) {
            return 'error';
        }
        if (['warning', 'warning_1', 'warning_2', 'late_alert'].includes(raw) || raw.startsWith('warning')) {
            return 'warning';
        }
        return 'info';
    }

    window.showToast = function (message, type = 'info', duration = 4200) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const tone = resolveToastTone(type);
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
            toast.classList.add('is-leaving');
            setTimeout(() => toast.remove(), 140);
        };
        toast.addEventListener('click', remove);
        setTimeout(remove, duration);
    };
    window.showPremiumToast = window.showToast;

    /* ── 3. Collapsible Desktop Sidebar ───────────────────────────────────── */
    window.applyMini = function (collapsed) {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar) return;
        const isCollapsed = Boolean(collapsed) && !window.matchMedia('(max-width: 767.98px)').matches;
        sidebar.classList.toggle('collapsed', isCollapsed);
        document.body.classList.toggle('pf-sidebar-collapsed', isCollapsed);
        const toggleBtn = document.getElementById('burgerBtn');
        if (toggleBtn) {
            toggleBtn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            toggleBtn.setAttribute('aria-label', isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
            toggleBtn.setAttribute('title', isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
        }
    };

    window.toggleSidebar = function () {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar || window.matchMedia('(max-width: 767.98px)').matches) return;
        const next = !sidebar.classList.contains('collapsed');
        window.applyMini(next);
        try {
            localStorage.setItem(SIDEBAR_KEY, String(next));
        } catch (e) {}
    };

    /* ── 4. Modals, Focus Trapping & Popovers ─────────────────────────────── */
    const modalReturnFocus = new Map();

    function getFocusableElements(container) {
        return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter((el) => {
            return el.offsetParent !== null && getComputedStyle(el).visibility !== 'hidden';
        });
    }

    function closeAllPopovers() {
        const accountPop = document.getElementById('pfAccountPopover');
        if (accountPop) accountPop.classList.remove('open');
        document.getElementById('sidebar')?.classList.remove('is-popover-open');
        document.getElementById('pfSidebarAccountBtn')?.setAttribute('aria-expanded', 'false');

        const dd = document.getElementById('pfNotifDropdown');
        if (dd) dd.classList.remove('open');
        document.getElementById('topNavNotifBtn')?.setAttribute('aria-expanded', 'false');
    }

    window.openPfModal = function (id) {
        closeAllPopovers();
        const el = document.getElementById(id);
        if (!el) return;
        if (document.activeElement instanceof HTMLElement && !el.contains(document.activeElement)) {
            modalReturnFocus.set(id, document.activeElement);
        }
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        const focusable = getFocusableElements(el)[0];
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
        const opener = modalReturnFocus.get(id);
        modalReturnFocus.delete(id);
        if (opener && opener.isConnected && typeof opener.focus === 'function') {
            setTimeout(() => opener.focus({ preventScroll: true }), 20);
        }
    };

    window.openDsModal = window.openPfModal;
    window.closeDsModal = window.closePfModal;

    /* ── 4b. Reusable In-App Confirmation Modal (replaces window.confirm) ─── */
    let activeConfirmResolver = null;

    window.pfConfirmAction = function (opts) {
        const config = typeof opts === 'string' ? { message: opts } : (opts || {});
        const modal = document.getElementById('pfConfirmModal');
        const titleEl = document.getElementById('pfConfirmModalTitle');
        const msgEl = document.getElementById('pfConfirmModalMessage');
        const confirmBtn = document.getElementById('pfConfirmModalConfirmBtn');
        const cancelBtn = document.getElementById('pfConfirmModalCancelBtn');
        const closeBtn = document.getElementById('pfConfirmModalCloseBtn');

        if (!modal || !titleEl || !msgEl || !confirmBtn || !cancelBtn) {
            return Promise.resolve(window.confirm(config.message || 'Are you sure?'));
        }

        if (activeConfirmResolver) {
            activeConfirmResolver(false);
            activeConfirmResolver = null;
        }

        titleEl.textContent = config.title || 'Confirm Action';
        msgEl.textContent = config.message || 'Are you sure you want to continue?';
        confirmBtn.textContent = config.confirmLabel || 'Confirm';
        cancelBtn.textContent = config.cancelLabel || 'Cancel';
        confirmBtn.className = config.danger ? 'pf-btn pf-btn-danger' : 'pf-btn pf-btn-primary';

        return new Promise((resolve) => {
            const settle = (value) => {
                if (!activeConfirmResolver) return;
                const fn = activeConfirmResolver;
                activeConfirmResolver = null;
                confirmBtn.removeEventListener('click', onConfirm);
                cancelBtn.removeEventListener('click', onCancel);
                closeBtn?.removeEventListener('click', onCancel);
                modal.removeEventListener('click', onBackdrop);
                document.removeEventListener('keydown', onEsc);
                window.closePfModal('pfConfirmModal');
                fn(value);
            };
            const onConfirm = () => settle(true);
            const onCancel = () => settle(false);
            const onBackdrop = (e) => { if (e.target === modal) settle(false); };
            const onEsc = (e) => { if (e.key === 'Escape') settle(false); };

            activeConfirmResolver = resolve;
            confirmBtn.addEventListener('click', onConfirm);
            cancelBtn.addEventListener('click', onCancel);
            closeBtn?.addEventListener('click', onCancel);
            modal.addEventListener('click', onBackdrop);
            document.addEventListener('keydown', onEsc);

            window.openPfModal('pfConfirmModal');
        });
    };

    if (typeof window.sfConfirmAction !== 'function') {
        window.sfConfirmAction = window.pfConfirmAction;
    }

    /* ── 5. Notifications Bell Dropdown Polling ───────────────────────────── */
    let notifFetching = false;

    let unread = null;
    const unreadTotal = () => unread ?? (parseInt(document.querySelector('[data-parent-unread-count]:not([hidden])')?.textContent, 10) || 0);

    function syncUnreadBadges(count) {
        unread = count;
        const dot = document.getElementById('topNavNotifDot');
        if (dot) dot.hidden = count <= 0;
        document.querySelectorAll('[data-parent-unread-count]').forEach((badge) => {
            badge.hidden = count <= 0;
            badge.textContent = count > 99 ? '99+' : String(count);
        });
        // The alerts page says the same number in its header and on its filter.
        document.querySelectorAll('[data-unread-label]').forEach((label) => {
            label.textContent = label.dataset.unreadLabel === 'filter'
                ? (count > 0 ? `Unread ${count}` : 'Unread')
                : `${count} Unread`;
        });
        const markBtn = document.getElementById('pfNotifMarkAllBtn');
        if (markBtn) markBtn.hidden = count <= 0;
    }

    window.refreshNotificationBell = async function () {
        if (notifFetching) return;
        const pollUrl = document.body.dataset.notifPollUrl;
        if (!pollUrl) return;
        notifFetching = true;
        const list = document.getElementById('topNavNotifList');
        try {
            const res = await fetch(pollUrl, { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            const count = Number(data.unread_count || 0);
            syncUnreadBadges(count);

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
                if (n.level_label) {
                    const level = document.createElement('div');
                    level.className = 'notif-level is-' + n.level;
                    const mark = document.createElement('i');
                    mark.className = 'notif-level-mark';
                    mark.setAttribute('aria-hidden', 'true');
                    level.append(mark, String(n.level_label));
                    body.appendChild(level);
                }
                body.append(msg, time);
                row.append(dotEl, body);
                list.appendChild(row);
            });
        } catch (e) {
            if (list && list.querySelector('.pf-notif-dd-empty, .loading-rows')) {
                list.replaceChildren();
                const errWrap = document.createElement('div');
                errWrap.className = 'pf-notif-dd-empty';
                const retryBtn = document.createElement('button');
                retryBtn.type = 'button';
                retryBtn.className = 'pf-btn pf-btn-ghost is-sm';
                retryBtn.textContent = 'Could not load alerts — Tap to retry';
                retryBtn.addEventListener('click', () => window.refreshNotificationBell());
                errWrap.appendChild(retryBtn);
                list.appendChild(errWrap);
            }
        } finally {
            notifFetching = false;
        }
    };

    // Shows alerts as read at once, and returns the way back in case the server says no.
    function showAlertsRead(cards, count) {
        const undo = [];
        const set = (el, key, value) => {
            const before = el[key];
            undo.push(() => { el[key] = before; });
            el[key] = value;
        };
        document.querySelectorAll('#topNavNotifDot, #pfNotifMarkAllBtn, [data-parent-unread-count], [data-unread-label]').forEach((el) => {
            const { hidden, textContent } = el, hasChildren = el.children.length > 0;
            undo.push(() => { el.hidden = hidden; if (!hasChildren) el.textContent = textContent; });
        });
        syncUnreadBadges(count);
        cards.forEach((card) => {
            const before = card.dataset.parentAlertUnread;
            undo.push(() => { card.dataset.parentAlertUnread = before; });
            card.dataset.parentAlertUnread = 'false';
            card.querySelectorAll('[data-parent-alert-new]').forEach((el) => set(el, 'hidden', true));
            card.querySelectorAll('button[data-mark-alert-read]').forEach((el) => set(el, 'disabled', true));
        });
        if (count === 0) {
            document.querySelectorAll('.pf-notif-dd-item.is-unread').forEach((row) => {
                const dot = row.querySelector('.pf-notif-dd-dot');
                row.classList.remove('is-unread');
                if (dot) dot.style.opacity = '0.25';
                undo.push(() => { row.classList.add('is-unread'); if (dot) dot.style.opacity = ''; });
            });
        }
        return () => undo.reverse().forEach((step) => step());
    }

    function sendRead(body) {
        return fetch(document.body.dataset.notifReadUrl, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true, // still sent when opening the alert leaves this page
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                Accept: 'application/json',
            },
            body: JSON.stringify(body),
        }).then(async (res) => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) throw new Error(data.message || 'HTTP ' + res.status);
            return data;
        });
    }

    const unreadCards = () => [...document.querySelectorAll('[data-parent-alert-unread="true"]')];
    let markingAllRead = false;
    window.markAllRead = async function () {
        if (!document.body.dataset.notifReadUrl || markingAllRead) return;
        markingAllRead = true;
        const feedback = document.getElementById('parentNotificationFeedback');
        const undo = showAlertsRead(unreadCards(), 0);
        try {
            await sendRead({});
            if (feedback) feedback.textContent = 'All alerts are marked as read.';
            window.showToast('All alerts marked as read', 'success', 2600);
            window.refreshNotificationBell();
        } catch (e) {
            undo();
            if (feedback) feedback.textContent = 'The alerts are still unread. Check your connection and try again.';
            window.showToast('Could not mark alerts as read. Please try again.', 'error');
        } finally {
            markingAllRead = false;
        }
    };

    window.markSingleAlertRead = async function (notificationId, triggerEl) {
        const card = triggerEl?.closest('[data-parent-alert-unread]');
        if (!document.body.dataset.notifReadUrl || !notificationId || card?.dataset.parentAlertUnread === 'false') return;
        const undo = showAlertsRead(card ? [card] : [], Math.max(0, unreadTotal() - 1));
        try {
            const data = await sendRead({ notification_id: Number(notificationId) });
            if (typeof data.unread_count === 'number') syncUnreadBadges(data.unread_count);
            if (!triggerEl?.href) window.showToast('Alert marked as read', 'success', 2000);
        } catch (e) {
            undo();
            if (!triggerEl?.href) window.showToast('Could not mark the alert as read. Please try again.', 'error');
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
        if (cmd.url) {
            triggerNavBar();
            window.location.href = cmd.url;
        }
    }

    window.openCommandPalette = function () {
        const overlay = document.getElementById('cmdPaletteOverlay');
        if (!overlay) return;
        window.openPfModal('cmdPaletteOverlay');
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

        document.querySelectorAll('[data-parent-child-context]').forEach((link) => {
            if (!link.href) return;
            try {
                const u = new URL(link.href, window.location.origin);
                u.searchParams.set('child_id', id);
                link.href = u.toString();
            } catch (e) {}
        });

        // If on Dashboard with in-place child panels, switch smoothly without full reload.
        if (typeof window.switchDashboardChild === 'function' && document.querySelector('[data-parent-child-panel]')) {
            if (window.switchDashboardChild(id)) {
                const sel = document.getElementById('globalChildSelect');
                if (sel) sel.value = id;
                document.querySelectorAll('[data-pf-pick-child]').forEach((btn) => {
                    const isMatch = btn.dataset.pfPickChild === id;
                    btn.classList.toggle('is-active', isMatch);
                    const check = btn.querySelector('.pf-child-picker-check');
                    if (check) check.hidden = !isMatch;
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

    /* ── 8. Instant Nav Progress Bar (with bfcache & safety reset) ────────── */
    let navBarTimer = null;

    function clearNavBar() {
        if (navBarTimer) {
            clearTimeout(navBarTimer);
            navBarTimer = null;
        }
        const bar = document.getElementById('pfNavProgress');
        if (bar) bar.classList.remove('loading');
    }

    function triggerNavBar() {
        const bar = document.getElementById('pfNavProgress');
        if (!bar) return;
        bar.classList.add('loading');
        if (navBarTimer) clearTimeout(navBarTimer);
        navBarTimer = setTimeout(clearNavBar, 10000);
    }

    window.addEventListener('pageshow', clearNavBar);

    /* ── 10. Initialization ───────────────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', function () {
        enforceDarkOxblood();

        const isApple = /(Mac|iPhone|iPod|iPad)/i.test(navigator.platform || navigator.userAgent);
        const modKey = document.getElementById('headerSearchModKey');
        if (modKey && isApple) modKey.textContent = '⌘';

        const syncSavedMini = () => {
            try {
                const rawSaved = localStorage.getItem(SIDEBAR_KEY);
                // A tablet starts with the narrow bar, until the person chooses.
                window.applyMini(rawSaved === null ? window.matchMedia('(max-width: 1099.98px)').matches : rawSaved === 'true' || rawSaved === '1');
            } catch (e) {
                window.applyMini(false);
            }
        };
        syncSavedMini();
        window.addEventListener('resize', syncSavedMini, { passive: true });

        document.querySelectorAll('[data-action="toggle-sidebar"]').forEach((btn) => {
            btn.addEventListener('click', () => window.toggleSidebar());
        });

        document.querySelectorAll('[data-action="open-command-palette"]').forEach((btn) => {
            btn.addEventListener('click', () => window.openCommandPalette());
        });

        document.querySelectorAll('[data-action="mark-all-read"]').forEach((btn) => {
            btn.addEventListener('click', () => window.markAllRead());
        });

        document.querySelectorAll('[data-mark-alert-read]').forEach((btn) => {
            btn.addEventListener('click', () => {
                window.markSingleAlertRead(btn.dataset.markAlertRead, btn);
            });
        });

        document.getElementById('pfMobileAvatarBtn')?.addEventListener('click', () => {
            window.openPfModal('pfMobileAccountModal');
        });

        document.querySelectorAll('[data-trigger-logout]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                window.closePfModal('pfMobileAccountModal');
                window.openPfModal('logoutConfirmModal');
            });
        });

        document.getElementById('confirmLogoutModalBtn')?.addEventListener('click', () => {
            document.getElementById('globalLogoutForm')?.submit();
        });

        const accountBtn = document.getElementById('pfSidebarAccountBtn');
        const accountPopover = document.getElementById('pfAccountPopover');
        if (accountBtn && accountPopover) {
            const getMenuItems = () => Array.from(accountPopover.querySelectorAll('[role="menuitem"]'));
            accountBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const isOpen = accountPopover.classList.contains('open');
                closeAllPopovers();
                if (!isOpen) {
                    accountPopover.classList.add('open');
                    document.getElementById('sidebar')?.classList.add('is-popover-open');
                    accountBtn.setAttribute('aria-expanded', 'true');
                    const firstItem = getMenuItems()[0];
                    if (firstItem) setTimeout(() => firstItem.focus({ preventScroll: true }), 20);
                }
            });
            accountBtn.addEventListener('keydown', (e) => {
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (!accountPopover.classList.contains('open')) {
                        closeAllPopovers();
                        accountPopover.classList.add('open');
                        document.getElementById('sidebar')?.classList.add('is-popover-open');
                        accountBtn.setAttribute('aria-expanded', 'true');
                    }
                    const items = getMenuItems();
                    if (items.length) {
                        (e.key === 'ArrowUp' ? items[items.length - 1] : items[0]).focus();
                    }
                }
            });
            accountPopover.addEventListener('keydown', (e) => {
                const items = getMenuItems();
                if (!items.length) return;
                const idx = items.indexOf(document.activeElement);
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    items[(idx + 1) % items.length].focus();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    items[(idx - 1 + items.length) % items.length].focus();
                } else if (e.key === 'Home') {
                    e.preventDefault();
                    items[0].focus();
                } else if (e.key === 'End') {
                    e.preventDefault();
                    items[items.length - 1].focus();
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    closeAllPopovers();
                    accountBtn.focus();
                }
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
                if (e.target === backdrop && backdrop.id !== 'pfConfirmModal') {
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

        document.querySelectorAll('[data-auto-submit]').forEach((el) => {
            el.addEventListener('change', () => {
                el.closest('form')?.requestSubmit();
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
                const overlay = document.getElementById('cmdPaletteOverlay');
                if (!overlay) return;
                e.preventDefault();
                if (overlay.classList.contains('open')) {
                    window.closeCommandPalette();
                } else {
                    window.openCommandPalette();
                }
                return;
            }
            if (e.key === 'Tab') {
                const openModals = document.querySelectorAll('.pf-modal-backdrop.open');
                if (openModals.length) {
                    const topModal = openModals[openModals.length - 1];
                    const focusables = getFocusableElements(topModal);
                    if (focusables.length) {
                        const first = focusables[0];
                        const last = focusables[focusables.length - 1];
                        if (e.shiftKey && (document.activeElement === first || !topModal.contains(document.activeElement))) {
                            e.preventDefault();
                            last.focus();
                        } else if (!e.shiftKey && (document.activeElement === last || !topModal.contains(document.activeElement))) {
                            e.preventDefault();
                            first.focus();
                        }
                    }
                }
                return;
            }
            if (e.key === 'Escape') {
                closeAllPopovers();
                document.querySelectorAll('.pf-modal-backdrop.open').forEach((m) => {
                    if (m.id !== 'pfConfirmModal') {
                        window.closePfModal(m.id);
                    }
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
                    href.startsWith('javascript:') ||
                    /\/report(?:\?|$)/i.test(href)
                ) {
                    return;
                }
                triggerNavBar();
            });
        });

        // Background poll only while visible AND Reverb WS is not actively connected
        if (document.body.dataset.notifPollUrl) {
            setInterval(() => {
                const wsConnected = window.Echo?.connector?.pusher?.connection?.state === 'connected';
                if (document.visibilityState === 'visible' && !wsConnected) {
                    window.refreshNotificationBell();
                }
            }, 120000);
        }
    });
})();
