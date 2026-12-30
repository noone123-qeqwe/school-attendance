/**
 * Smart Classroom Attendance — Teacher Portal Frontend Runtime
 * Dark Oxblood single-theme runtime: collapsible desktop sidebar,
 * Linear Command Palette (Ctrl+K), notification bell polling & error recovery,
 * focus-trapped modals, reusable confirm/note dialog,
 * nav progress bar with safety timeout, and unified toast engine.
 */
(function () {
    'use strict';

    const THEME_KEY = 'teacher_portal_theme';
    const SIDEBAR_KEY = 'sidebarMini';

    /* ── 1. Enforce Dark Oxblood Theme ────────────────────────────────────── */
    function enforceDarkOxblood() {
        document.documentElement.setAttribute('data-teacher-theme', 'dark');
        document.documentElement.classList.add('dark');
        try {
            localStorage.removeItem(THEME_KEY);
        } catch (e) {}
        const metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) metaTheme.setAttribute('content', '#0E0709');
    }

    /* ── 2. Unified Toast Engine ──────────────────────────────────────────── */
    function resolveToastTone(rawType) {
        const key = String(rawType || 'info').toLowerCase();
        if (key === 'success' || key === 'approved') return 'success';
        if (key === 'error' || key === 'danger' || key === 'rejected' || key === 'warning_3') return 'error';
        if (key === 'warning' || key === 'warn' || key === 'warning_2' || key === 'warning_consecutive_3') return 'warning';
        return 'info';
    }

    window.showToast = function (message, type = 'info', duration = 4200) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const tone = resolveToastTone(type);
        const iconMap = {
            success: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-emerald)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
            error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-danger)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
            warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-amber)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
            info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--tf-rose)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        };

        const toast = document.createElement('div');
        toast.className = 'tf-toast is-' + tone;
        toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
        toast.style.setProperty('--tf-toast-dur', duration + 'ms');

        const iconSpan = document.createElement('span');
        iconSpan.style.display = 'inline-flex';
        iconSpan.setAttribute('aria-hidden', 'true');
        iconSpan.innerHTML = iconMap[tone];

        const msgSpan = document.createElement('span');
        msgSpan.style.flex = '1';
        msgSpan.textContent = String(message ?? '');

        const bar = document.createElement('span');
        bar.className = 'tf-toast-bar';

        toast.append(iconSpan, msgSpan, bar);
        container.appendChild(toast);

        // Keep at most 4 stacked toasts visible at once
        while (container.children.length > 4) {
            container.firstElementChild?.remove();
        }

        let removed = false;
        const remove = () => {
            if (removed) return;
            removed = true;
            toast.classList.add('is-leaving');
            setTimeout(() => toast.remove(), 140);
        };
        toast.addEventListener('click', remove);
        setTimeout(remove, duration);
    };
    window.showPremiumToast = window.showToast;
    window.showTeacherToast = window.showToast;

    /* ── 3. Collapsible Desktop Sidebar ───────────────────────────────────── */
    window.applyMini = function (collapsed) {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar) return;
        const isCollapsed = Boolean(collapsed) && !window.matchMedia('(max-width: 767.98px)').matches;
        sidebar.classList.toggle('collapsed', isCollapsed);
        document.body.classList.toggle('tf-sidebar-collapsed', isCollapsed);
        const toggleBtn = document.getElementById('burgerBtn');
        if (toggleBtn) {
            const label = isCollapsed ? 'Expand sidebar' : 'Collapse sidebar';
            toggleBtn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            toggleBtn.setAttribute('aria-label', label);
            toggleBtn.setAttribute('title', label);
        }
        const compactToggle = document.getElementById('compactToggle');
        if (compactToggle) compactToggle.checked = isCollapsed;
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

    /* ── 4. Modals, Focus Trap & Popovers ─────────────────────────────────── */
    const modalReturnFocus = new Map();
    const FOCUSABLE_SELECTOR = 'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    function getFocusableElements(container) {
        return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter(
            (el) => !el.hidden && el.offsetParent !== null
        );
    }

    function trapModalTab(e) {
        if (e.key !== 'Tab') return;
        const openModals = Array.from(document.querySelectorAll('.tf-modal-backdrop.open'));
        const topModal = openModals[openModals.length - 1];
        if (!topModal) return;
        const focusables = getFocusableElements(topModal);
        if (!focusables.length) return;
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (e.shiftKey) {
            if (document.activeElement === first || !topModal.contains(document.activeElement)) {
                e.preventDefault();
                last.focus();
            }
        } else if (document.activeElement === last || !topModal.contains(document.activeElement)) {
            e.preventDefault();
            first.focus();
        }
    }

    function closeAllPopovers() {
        const accPopover = document.getElementById('tfAccountPopover');
        if (accPopover) accPopover.classList.remove('open');
        document.getElementById('tfSidebarAccountBtn')?.setAttribute('aria-expanded', 'false');

        const dd = document.getElementById('tfNotifDropdown');
        if (dd) dd.classList.remove('open');
        document.getElementById('topNavNotifBtn')?.setAttribute('aria-expanded', 'false');
    }

    window.openTfModal = function (id) {
        closeAllPopovers();
        const el = document.getElementById(id);
        if (!el) return;
        if (document.activeElement && document.activeElement instanceof HTMLElement) {
            modalReturnFocus.set(id, document.activeElement);
        }
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        const focusables = getFocusableElements(el);
        if (focusables[0]) setTimeout(() => focusables[0].focus({ preventScroll: true }), 30);
    };

    window.closeTfModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        const returnEl = modalReturnFocus.get(id);
        modalReturnFocus.delete(id);
        if (document.activeElement && el.contains(document.activeElement)) {
            if (returnEl && returnEl !== document.body && typeof returnEl.focus === 'function' && document.contains(returnEl)) {
                returnEl.focus({ preventScroll: true });
            }
            if (document.activeElement && el.contains(document.activeElement) && typeof document.activeElement.blur === 'function') {
                document.activeElement.blur();
            }
        }
        el.classList.remove('open');
        el.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.tf-modal-backdrop.open')) {
            document.body.style.overflow = '';
        }
        if (returnEl && typeof returnEl.focus === 'function' && document.contains(returnEl)
                && document.activeElement !== returnEl) {
            setTimeout(() => returnEl.focus({ preventScroll: true }), 10);
        }
    };
    window.openDsModal = window.openTfModal;
    window.closeDsModal = window.closeTfModal;

    /* ── 4b. Reusable Faculty Confirm / Note Dialog (Replaces confirm/alert) ── */
    let activeConfirmResolver = null;
    let activeConfirmRequireNote = false;

    function finishConfirmDialog(result) {
        const resolver = activeConfirmResolver;
        activeConfirmResolver = null;
        activeConfirmRequireNote = false;
        window.closeTfModal('tfConfirmModal');
        if (resolver) resolver(result);
    }

    window.tfConfirm = function (options) {
        const opts = typeof options === 'string' ? { message: options } : (options || {});
        const modal = document.getElementById('tfConfirmModal');
        if (!modal) {
            return Promise.resolve({ confirmed: false, note: '' });
        }

        if (activeConfirmResolver) {
            finishConfirmDialog({ confirmed: false, note: '' });
        }

        const titleEl = document.getElementById('tfConfirmTitle');
        const subEl = document.getElementById('tfConfirmSubtitle');
        const msgEl = document.getElementById('tfConfirmMessage');
        const noteWrap = document.getElementById('tfConfirmNoteWrap');
        const noteLabel = document.getElementById('tfConfirmNoteLabel');
        const noteInput = document.getElementById('tfConfirmNoteInput');
        const noteErr = document.getElementById('tfConfirmNoteError');
        const okBtn = document.getElementById('tfConfirmOkBtn');
        const cancelBtn = document.getElementById('tfConfirmCancelBtn');

        if (titleEl) titleEl.textContent = opts.title || 'Confirm Action';
        if (subEl) {
            subEl.textContent = opts.subtitle || '';
            subEl.hidden = !opts.subtitle;
        }
        if (msgEl) msgEl.textContent = opts.message || 'Are you sure you want to continue?';

        const showNote = Boolean(opts.showNote || opts.requireNote);
        activeConfirmRequireNote = Boolean(opts.requireNote);
        if (noteWrap) noteWrap.hidden = !showNote;
        if (noteLabel) noteLabel.textContent = opts.noteLabel || (opts.requireNote ? 'Reason *' : 'Note (Optional)');
        if (noteInput) {
            noteInput.value = opts.initialNote || '';
            noteInput.placeholder = opts.notePlaceholder || 'Add a note...';
        }
        if (noteErr) {
            noteErr.textContent = '';
            noteErr.hidden = true;
        }

        if (okBtn) {
            okBtn.textContent = opts.confirmText || 'Confirm';
            okBtn.className = 'tf-btn ' + (opts.tone === 'primary' ? 'tf-btn-primary' : (opts.tone === 'approve' ? 'tf-btn-approve' : 'tf-btn-danger'));
        }
        if (cancelBtn) cancelBtn.textContent = opts.cancelText || 'Cancel';

        return new Promise((resolve) => {
            activeConfirmResolver = resolve;
            window.openTfModal('tfConfirmModal');
            if (showNote && noteInput) {
                setTimeout(() => noteInput.focus({ preventScroll: true }), 40);
            }
        });
    };

    /* ── 5. Notifications Bell Dropdown Polling & Error Recovery ──────────── */
    let notifFetching = false;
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
            const dot = document.getElementById('topNavNotifDot');
            if (dot) dot.hidden = count <= 0;
            const badgeNum = document.getElementById('topNavNotifCount');
            if (badgeNum) {
                badgeNum.hidden = count <= 0;
                badgeNum.textContent = count > 99 ? '99+' : String(count);
            }

            const markBtn = document.getElementById('tfNotifMarkAllBtn');
            if (markBtn) markBtn.hidden = count <= 0;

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
            if (list) {
                list.replaceChildren();
                const errWrap = document.createElement('div');
                errWrap.className = 'tf-notif-dd-empty';
                const msg = document.createElement('div');
                msg.textContent = 'Unable to load notifications.';
                msg.style.marginBottom = '8px';
                const retryBtn = document.createElement('button');
                retryBtn.type = 'button';
                retryBtn.className = 'tf-btn tf-btn-ghost tf-btn-sm';
                retryBtn.textContent = 'Retry';
                retryBtn.addEventListener('click', () => window.refreshNotificationBell());
                errWrap.append(msg, retryBtn);
                list.appendChild(errWrap);
            }
        } finally {
            notifFetching = false;
        }
    };

    /** Shows every alert as read right away, and returns the way back in case the server says no. */
    function showAllRead() {
        const rows = Array.from(document.querySelectorAll('.tf-notif-dd-item.is-unread'));
        const marks = ['topNavNotifDot', 'topNavNotifCount', 'tfNotifMarkAllBtn']
            .map((id) => document.getElementById(id))
            .filter((el) => el && !el.hidden);
        const paint = (read) => {
            rows.forEach((row) => {
                row.classList.toggle('is-unread', !read);
                const dot = row.querySelector('.tf-notif-dd-dot');
                if (dot) dot.style.opacity = read ? '0.25' : '';
            });
            marks.forEach((el) => { el.hidden = read; });
        };
        paint(true);
        return () => paint(false);
    }

    let markingAllRead = false;
    window.markAllRead = async function () {
        const readUrl = document.body.dataset.notifReadUrl;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        if (!readUrl || markingAllRead) return;
        markingAllRead = true;
        const undo = showAllRead();
        try {
            const res = await fetch(readUrl, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            });
            if (!res.ok) throw new Error('Failed to mark read');
            window.refreshNotificationBell();
            window.dispatchEvent(new CustomEvent('teacher:notifications-read'));
        } catch (e) {
            undo();
            window.showToast('Could not mark notifications as read. Please retry.', 'error', 3400);
        } finally {
            markingAllRead = false;
        }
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
            if (item.url) {
                startNavProgress();
                window.location.assign(item.url);
            }
        }

        function openPalette() {
            window.openTfModal('cmdPaletteOverlay');
            input.value = '';
            filtered = items.slice();
            activeIdx = 0;
            render();
            setTimeout(() => input.focus({ preventScroll: true }), 20);
        }

        function closePalette() {
            window.closeTfModal('cmdPaletteOverlay');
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

        window.openCommandPalette = openPalette;
        window.closeCommandPalette = closePalette;
    }

    /* ── 7. Instant Navigation Progress Bar (With Safety Timeout) ─────────── */
    let navProgressTimer = null;

    function startNavProgress() {
        const bar = document.getElementById('tfNavProgress');
        if (!bar) return;
        bar.classList.remove('done');
        bar.classList.add('loading');
        if (navProgressTimer) clearTimeout(navProgressTimer);
        navProgressTimer = setTimeout(resetNavProgress, 8000);
    }

    function resetNavProgress() {
        const bar = document.getElementById('tfNavProgress');
        if (navProgressTimer) {
            clearTimeout(navProgressTimer);
            navProgressTimer = null;
        }
        if (!bar) return;
        bar.classList.remove('loading', 'done');
    }

    window.addEventListener('pageshow', resetNavProgress);

    /* ── 9. Global Boot & Event Wiring ────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', () => {
        enforceDarkOxblood();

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

        initCommandPalette();

        // Sidebar collapse button
        document.getElementById('burgerBtn')?.addEventListener('click', () => window.toggleSidebar());

        // Header search & notification mark-all buttons
        document.getElementById('headerSearchBar')?.addEventListener('click', () => window.openCommandPalette?.());
        document.getElementById('tfNotifMarkAllBtn')?.addEventListener('click', () => window.markAllRead?.());

        // Reusable Confirm Modal controls
        document.getElementById('tfConfirmCancelBtn')?.addEventListener('click', () => finishConfirmDialog({ confirmed: false, cancelled: true, note: '' }));
        document.getElementById('tfConfirmCloseBtn')?.addEventListener('click', () => finishConfirmDialog({ confirmed: false, note: '' }));
        document.getElementById('tfConfirmOkBtn')?.addEventListener('click', () => {
            const noteInput = document.getElementById('tfConfirmNoteInput');
            const noteErr = document.getElementById('tfConfirmNoteError');
            const note = (noteInput?.value || '').trim();
            if (activeConfirmRequireNote && !note) {
                if (noteErr) {
                    noteErr.textContent = 'Please enter a reason before continuing.';
                    noteErr.hidden = false;
                }
                noteInput?.focus();
                return;
            }
            finishConfirmDialog({ confirmed: true, note });
        });

        // Sidebar Account Popover with ARIA + Arrow-Key navigation
        const accBtn = document.getElementById('tfSidebarAccountBtn');
        const accPopover = document.getElementById('tfAccountPopover');
        if (accBtn && accPopover) {
            const getMenuItems = () => Array.from(accPopover.querySelectorAll('[role="menuitem"]'));
            accBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const willOpen = !accPopover.classList.contains('open');
                closeAllPopovers();
                if (willOpen) {
                    accPopover.classList.add('open');
                    accBtn.setAttribute('aria-expanded', 'true');
                    getMenuItems()[0]?.focus();
                }
            });
            accPopover.addEventListener('keydown', (e) => {
                const items = getMenuItems();
                if (!items.length) return;
                const current = items.indexOf(document.activeElement);
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    items[(current + 1 + items.length) % items.length].focus();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    items[(current - 1 + items.length) % items.length].focus();
                } else if (e.key === 'Home') {
                    e.preventDefault();
                    items[0].focus();
                } else if (e.key === 'End') {
                    e.preventDefault();
                    items[items.length - 1].focus();
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    closeAllPopovers();
                    accBtn.focus();
                }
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

        // Most alerts arrive over the live connection. While it is up, ask only every fifth minute for those sent in bulk.
        if (document.body.dataset.notifPollUrl) {
            let bellTurns = 0;
            setInterval(() => {
                const live = window.Echo?.connector?.pusher?.connection?.state === 'connected';
                bellTurns += 1;
                if (!document.hidden && (!live || bellTurns % 5 === 0)) window.refreshNotificationBell();
            }, 60000);
        }

        document.addEventListener('click', (e) => {
            if (!e.target.closest('#tfAccountPopover, #tfSidebarAccountBtn, #tfNotifDropdown, #topNavNotifBtn')) {
                closeAllPopovers();
            }

            // Close modal triggers
            const closeBtn = e.target.closest('[data-close-modal]');
            if (closeBtn) {
                const targetId = closeBtn.getAttribute('data-close-modal');
                if (targetId === 'tfConfirmModal') {
                    finishConfirmDialog({ confirmed: false, note: '' });
                } else {
                    window.closeTfModal(targetId);
                }
                return;
            }

            // Clicking directly on backdrop closes modal
            if (e.target.classList?.contains('tf-modal-backdrop') && e.target.id) {
                if (e.target.id === 'tfConfirmModal') {
                    finishConfirmDialog({ confirmed: false, note: '' });
                } else {
                    window.closeTfModal(e.target.id);
                }
                return;
            }

            // Instant progress bar on internal links (skip download / export links)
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
                        if (
                            url.origin === window.location.origin &&
                            url.href !== window.location.href &&
                            !/\/(csv|xlsx|pdf|export)(-|\/|$)/i.test(url.pathname)
                        ) {
                            startNavProgress();
                        }
                    } catch (err) {}
                }
            }
        });

        // Compact Sidebar checkbox (Desktop Settings -> Preferences)
        const compactToggle = document.getElementById('compactToggle');
        if (compactToggle) {
            try {
                const rawSaved = localStorage.getItem(SIDEBAR_KEY);
                compactToggle.checked = rawSaved === null ? document.body.classList.contains('tf-sidebar-collapsed') : rawSaved === 'true' || rawSaved === '1';
            } catch (e) {}
            compactToggle.addEventListener('change', () => {
                const next = Boolean(compactToggle.checked);
                window.applyMini(next);
                try {
                    localStorage.setItem(SIDEBAR_KEY, String(next));
                } catch (e) {}
            });
        }

        // Global keyboard shortcuts (Ctrl+K / Cmd+K, Escape & Focus Trap)
        document.addEventListener('keydown', (e) => {
            trapModalTab(e);

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                window.openCommandPalette?.();
                return;
            }
            if (e.key === 'Escape') {
                closeAllPopovers();
                if (activeConfirmResolver) {
                    finishConfirmDialog({ confirmed: false, note: '' });
                    return;
                }
                document.querySelectorAll('.tf-modal-backdrop.open').forEach((m) => {
                    if (m.id) window.closeTfModal(m.id);
                });
            }
        });
    });
})();
