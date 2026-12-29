/* ==========================================================================
   Smart Classroom Attendance — Admin Portal Frontend Runtime
   Dark Oxblood Studio: Accessible Modals, Non-Blocking Confirmations,
   Sidebar Persistence, Notification Polling, Toasts, Navigation
   ========================================================================== */
(function () {
    'use strict';

    const THEME_KEY = 'admin_portal_theme';
    const SIDEBAR_KEY = 'sidebarMini';
    const DESKTOP_MQ = '(min-width: 768px)';
    const EXPORT_URL_RE = /\/(export|csv|xlsx|excel|pdf|download|template)(\b|\/|\?|$)/i;
    const FOCUSABLE_SEL = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    /* ── Dark Oxblood Enforcement ────────────────────────────────────────── */
    function enforceDarkTheme() {
        document.documentElement.setAttribute('data-admin-theme', 'dark');
        document.documentElement.classList.add('dark');
        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) meta.setAttribute('content', '#0E0709');
        try {
            localStorage.removeItem(THEME_KEY);
        } catch (e) {}
    }

    window.setAdminTheme = function () {
        enforceDarkTheme();
        return 'dark';
    };

    /* ── Toast Notifications (Normalized Tones, ARIA, Dismiss & Cap) ─────── */
    function normalizeToastTone(rawTone) {
        const t = String(rawTone || '').toLowerCase().trim();
        if (t === 'success' || t === 'ok') return 'success';
        if (t === 'error' || t === 'danger' || t === 'fail') return 'error';
        if (t === 'warning' || t === 'warn' || t === 'warning_2' || t === 'warning_3' || t === 'warning_consecutive_3') return 'warning';
        return 'info';
    }

    function showAfToast(message, tone, duration) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const cleanTone = normalizeToastTone(tone);
        const ms = Number.isFinite(duration) && duration > 0 ? duration : 4200;

        // Cap stacked toasts at 4 to avoid burying the viewport.
        while (container.children.length >= 4) {
            container.firstElementChild?.remove();
        }

        const toast = document.createElement('div');
        toast.className = 'af-toast is-' + cleanTone;
        toast.setAttribute('role', cleanTone === 'error' || cleanTone === 'warning' ? 'alert' : 'status');
        toast.style.setProperty('--af-toast-dur', ms + 'ms');

        const iconMap = {
            success: 'bi-check-circle-fill',
            error: 'bi-exclamation-octagon-fill',
            warning: 'bi-exclamation-triangle-fill',
            info: 'bi-info-circle-fill',
        };
        const colorMap = {
            success: 'var(--af-emerald)',
            error: 'var(--af-danger)',
            warning: 'var(--af-amber-text)',
            info: 'var(--af-sky)',
        };

        const icon = document.createElement('i');
        icon.className = 'bi ' + iconMap[cleanTone];
        icon.style.color = colorMap[cleanTone];
        icon.style.fontSize = '15px';
        icon.setAttribute('aria-hidden', 'true');

        const text = document.createElement('span');
        text.className = 'af-toast-msg';
        text.textContent = String(message ?? '');

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'af-toast-close';
        closeBtn.setAttribute('aria-label', 'Dismiss notification');
        closeBtn.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';

        const dismiss = () => {
            if (!toast.isConnected) return;
            toast.classList.add('is-leaving');
            window.setTimeout(() => toast.remove(), 140);
        };

        closeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            dismiss();
        });
        toast.addEventListener('click', dismiss);

        toast.append(icon, text, closeBtn);
        container.appendChild(toast);
        window.setTimeout(dismiss, ms);
    }

    window.showAfToast = showAfToast;
    window.showToast = showAfToast;
    window.showPremiumToast = showAfToast;

    /* ── Accessible Modal Manager (Focus Trap + Focus Return) ────────────── */
    const modalTriggers = new WeakMap();
    const modalStack = [];

    function getFocusable(container) {
        return Array.from(container.querySelectorAll(FOCUSABLE_SEL)).filter((el) => {
            if (el.disabled || el.hidden) return false;
            const style = window.getComputedStyle(el);
            return style.display !== 'none' && style.visibility !== 'hidden';
        });
    }

    function openAfModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        if (!el.classList.contains('open')) {
            modalTriggers.set(el, document.activeElement);
            modalStack.push(el);
        }
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        window.requestAnimationFrame(() => {
            const focusables = getFocusable(el);
            if (focusables.length > 0) {
                focusables[0].focus({ preventScroll: true });
            }
        });
    }

    function closeAfModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('open');
        el.setAttribute('aria-hidden', 'true');

        const idx = modalStack.lastIndexOf(el);
        if (idx !== -1) modalStack.splice(idx, 1);

        if (!document.querySelector('.af-modal-backdrop.open')) {
            document.body.style.overflow = '';
        }

        const trigger = modalTriggers.get(el);
        modalTriggers.delete(el);
        if (trigger && trigger.isConnected && typeof trigger.focus === 'function') {
            trigger.focus({ preventScroll: true });
        }
    }

    window.openAfModal = openAfModal;
    window.closeAfModal = closeAfModal;
    window.closeMoreSheet = function () {
        closeAfModal('moreSheet');
    };

    /* ── Reusable Non-Blocking Async Confirmation Modal ──────────────────── */
    let activeConfirmResolver = null;

    function finishConfirm(result) {
        const resolver = activeConfirmResolver;
        activeConfirmResolver = null;
        closeAfModal('afConfirmModal');
        if (typeof resolver === 'function') resolver(Boolean(result));
    }

    function afConfirm(message, options) {
        const modal = document.getElementById('afConfirmModal');
        const titleEl = document.getElementById('afConfirmTitle');
        const msgEl = document.getElementById('afConfirmMessage');
        const acceptBtn = document.getElementById('afConfirmAcceptBtn');
        const cancelBtn = document.getElementById('afConfirmCancelBtn');

        if (!modal || !acceptBtn) {
            return Promise.resolve(false);
        }

        if (activeConfirmResolver) {
            finishConfirm(false);
        }

        const opts = options || {};
        if (titleEl) titleEl.textContent = opts.title || 'Confirm action';
        if (msgEl) msgEl.textContent = String(message || 'Are you sure you want to continue?');
        acceptBtn.textContent = opts.confirmLabel || 'Confirm';
        if (cancelBtn) cancelBtn.textContent = opts.cancelLabel || 'Cancel';
        acceptBtn.className = 'af-btn ' + (opts.tone === 'primary' ? 'af-btn-primary' : (opts.tone === 'emerald' ? 'af-btn-emerald' : 'af-btn-danger'));

        openAfModal('afConfirmModal');
        return new Promise((resolve) => {
            activeConfirmResolver = resolve;
        });
    }

    window.afConfirm = afConfirm;

    /* ── Main Initialization ─────────────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', function () {
        enforceDarkTheme();

        const isDesktop = () => window.matchMedia(DESKTOP_MQ).matches;
        const readSidebarPreference = () => {
            try {
                const saved = localStorage.getItem(SIDEBAR_KEY);
                // A tablet starts with the narrow bar, until the person chooses.
                if (saved === null) return window.matchMedia('(max-width: 1099.98px)').matches;
                return saved === 'true' || saved === '1';
            } catch (e) {
                return false;
            }
        };

        // Wire confirm modal buttons
        document.getElementById('afConfirmAcceptBtn')?.addEventListener('click', () => finishConfirm(true));
        document.getElementById('afConfirmCancelBtn')?.addEventListener('click', () => finishConfirm(false));
        document.getElementById('afConfirmCloseBtn')?.addEventListener('click', () => finishConfirm(false));

        // Declarative non-blocking confirmation for forms/links/buttons using data-af-confirm
        document.addEventListener('submit', function (e) {
            const form = e.target;
            if (!(form instanceof HTMLFormElement)) return;
            const msg = form.getAttribute('data-af-confirm');
            if (!msg || form.dataset.afConfirmed === '1') {
                delete form.dataset.afConfirmed;
                return;
            }
            e.preventDefault();
            const title = form.getAttribute('data-af-confirm-title') || 'Confirm action';
            const label = form.getAttribute('data-af-confirm-label') || 'Confirm';
            const tone = form.getAttribute('data-af-confirm-tone') || 'danger';
            afConfirm(msg, { title, confirmLabel: label, tone }).then((ok) => {
                if (ok) {
                    form.dataset.afConfirmed = '1';
                    form.requestSubmit ? form.requestSubmit() : form.submit();
                }
            });
        }, true);

        document.addEventListener('click', function (e) {
            // Command palette triggers (desktop pill + mobile search icon)
            const cmdBtn = e.target.closest('[data-open-cmd-palette]');
            if (cmdBtn) {
                e.preventDefault();
                window.openCommandPalette?.();
                return;
            }

            // Switch from one modal directly to another (e.g. mobile account -> logout confirm)
            const switchBtn = e.target.closest('[data-switch-af-modal]');
            if (switchBtn) {
                const pair = (switchBtn.getAttribute('data-switch-af-modal') || '').split(':');
                if (pair.length === 2) {
                    closeAfModal(pair[0]);
                    openAfModal(pair[1]);
                }
                return;
            }

            // Declarative data-af-confirm on links or submit buttons
            const confirmControl = e.target.closest('a[data-af-confirm], button[data-af-confirm]');
            if (confirmControl && confirmControl.dataset.afConfirmed !== '1') {
                const msg = confirmControl.getAttribute('data-af-confirm');
                if (msg) {
                    e.preventDefault();
                    e.stopPropagation();
                    const title = confirmControl.getAttribute('data-af-confirm-title') || 'Confirm action';
                    const label = confirmControl.getAttribute('data-af-confirm-label') || 'Confirm';
                    const tone = confirmControl.getAttribute('data-af-confirm-tone') || 'danger';
                    afConfirm(msg, { title, confirmLabel: label, tone }).then((ok) => {
                        if (!ok) return;
                        if (confirmControl.tagName === 'A' && confirmControl.href) {
                            window.location.href = confirmControl.href;
                        } else if (confirmControl.form) {
                            confirmControl.form.dataset.afConfirmed = '1';
                            confirmControl.form.requestSubmit ? confirmControl.form.requestSubmit(confirmControl) : confirmControl.form.submit();
                        } else {
                            confirmControl.dataset.afConfirmed = '1';
                            confirmControl.click();
                            delete confirmControl.dataset.afConfirmed;
                        }
                    });
                    return;
                }
            }
        }, true);

        // 1. Desktop Mini Sidebar Collapse Persistence (unified 'true'/'false' + legacy '1' support)
        const collapseBtn = document.getElementById('afSidebarToggleBtn');
        const syncSidebarUi = (collapsed) => {
            const applied = Boolean(collapsed) && isDesktop();
            document.getElementById('sidebar')?.classList.toggle('collapsed', applied);
            document.body.classList.toggle('af-sidebar-collapsed', applied);
            if (collapseBtn) {
                collapseBtn.setAttribute('aria-expanded', applied ? 'false' : 'true');
                const label = applied ? 'Expand sidebar' : 'Collapse sidebar';
                collapseBtn.setAttribute('aria-label', label);
                collapseBtn.setAttribute('title', label);
            }
        };

        window.applyMini = syncSidebarUi;
        window.toggleSidebar = () => {
            if (!isDesktop()) return;
            const next = !document.body.classList.contains('af-sidebar-collapsed');
            syncSidebarUi(next);
            try {
                localStorage.setItem(SIDEBAR_KEY, next ? 'true' : 'false');
            } catch (e) {}
        };

        syncSidebarUi(readSidebarPreference());

        if (collapseBtn) {
            collapseBtn.addEventListener('click', () => window.toggleSidebar());
        }

        window.addEventListener('resize', () => {
            syncSidebarUi(readSidebarPreference());
        }, { passive: true });

        // 2. Sidebar Account Popover (Desktop) with ARIA & keyboard navigation
        const accountBtn = document.getElementById('afAccountTriggerBtn');
        const accountPopover = document.getElementById('afAccountPopover');
        const closeAccountPopover = () => {
            if (!accountPopover) return;
            accountPopover.classList.remove('open');
            accountBtn?.setAttribute('aria-expanded', 'false');
        };
        if (accountBtn && accountPopover) {
            const getMenuItems = () => Array.from(accountPopover.querySelectorAll('[role="menuitem"]'));
            accountBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const open = !accountPopover.classList.contains('open');
                closeNotifDropdown();
                accountPopover.classList.toggle('open', open);
                accountBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) {
                    const firstItem = getMenuItems()[0];
                    if (firstItem) window.setTimeout(() => firstItem.focus({ preventScroll: true }), 20);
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
                    closeAccountPopover();
                    accountBtn.focus();
                }
            });
            document.addEventListener('click', (e) => {
                if (!accountPopover.contains(e.target) && !accountBtn.contains(e.target)) {
                    closeAccountPopover();
                }
            });
        }

        // 3. Notification Bell Dropdown (Detached outside .af-topbar + Unconditional Polling + Error UI)
        const notifBtn = document.getElementById('topNavNotifBtn');
        const notifDropdown = document.getElementById('afNotifDropdown');
        const notifList = document.getElementById('topNavNotifList');
        const notifDot = document.getElementById('topNavNotifDot');
        const notifBadge = document.getElementById('topNavNotifBadge');
        const markAllBtn = document.getElementById('afNotifMarkAllBtn');
        let notifLoadedOnce = false;
        let notifLoading = false;

        const closeNotifDropdown = () => {
            if (!notifDropdown) return;
            notifDropdown.classList.remove('open');
            notifBtn?.setAttribute('aria-expanded', 'false');
        };

        function updateUnreadIndicators(count) {
            const n = Math.max(0, Number(count) || 0);
            if (notifDot) notifDot.hidden = n === 0;
            if (notifBadge) {
                notifBadge.hidden = n === 0;
                notifBadge.textContent = n > 99 ? '99+' : String(n);
            }
            if (markAllBtn) markAllBtn.hidden = n === 0;
        }

        function renderNotifItems(items) {
            if (!notifList) return;
            notifList.innerHTML = '';
            if (!Array.isArray(items) || items.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'af-notif-dd-empty';
                empty.textContent = 'You are all caught up.';
                notifList.appendChild(empty);
                return;
            }
            items.forEach((item) => {
                const row = document.createElement('div');
                row.className = 'af-notif-dd-item' + (item.is_read ? '' : ' is-unread');

                if (!item.is_read) {
                    const dot = document.createElement('span');
                    dot.className = 'af-notif-dd-dot';
                    row.appendChild(dot);
                }

                const body = document.createElement('div');
                body.className = 'af-notif-dd-body';
                const msg = document.createElement('div');
                msg.className = 'af-notif-dd-msg';
                msg.textContent = item.message || 'System notification';
                const time = document.createElement('div');
                time.className = 'af-notif-dd-time';
                time.textContent = item.created_at_human || '';

                if (item.level_label) {
                    const level = document.createElement('div');
                    level.className = 'notif-level is-' + item.level;
                    const mark = document.createElement('i');
                    mark.className = 'notif-level-mark';
                    mark.setAttribute('aria-hidden', 'true');
                    level.append(mark, String(item.level_label));
                    body.appendChild(level);
                }
                body.append(msg, time);
                row.appendChild(body);
                notifList.appendChild(row);
            });
        }

        function renderNotifError() {
            if (!notifList) return;
            notifList.innerHTML = '';
            const wrap = document.createElement('div');
            wrap.className = 'af-notif-dd-empty';
            const text = document.createElement('div');
            text.textContent = 'Could not load notifications right now.';
            text.style.marginBottom = '8px';
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'af-btn af-btn-ghost is-sm';
            retry.textContent = 'Retry';
            retry.addEventListener('click', () => fetchNotifications({ renderList: true }));
            wrap.append(text, retry);
            notifList.appendChild(wrap);
        }

        async function fetchNotifications(options) {
            const opts = options || {};
            if (!notifBtn || notifLoading) return;
            const url = notifBtn.getAttribute('data-poll-url');
            if (!url) return;

            notifLoading = true;
            try {
                const res = await fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();
                updateUnreadIndicators(data.unread_count ?? 0);
                if (opts.renderList || notifDropdown?.classList.contains('open')) {
                    const list = Array.isArray(data.notifications)
                        ? data.notifications
                        : (Array.isArray(data.items) ? data.items : []);
                    renderNotifItems(list);
                    notifLoadedOnce = true;
                }
            } catch (e) {
                if (opts.renderList && !notifLoadedOnce) {
                    renderNotifError();
                }
            } finally {
                notifLoading = false;
            }
        }

        if (notifBtn && notifDropdown) {
            notifBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                closeAccountPopover();
                const open = notifDropdown.classList.toggle('open');
                notifBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) {
                    if (!notifLoadedOnce && notifList) {
                        window.LoadingRows?.show(notifList, 'Loading notifications…', 'notice');
                    }
                    fetchNotifications({ renderList: true });
                }
            });

            document.addEventListener('click', (e) => {
                if (!notifDropdown.contains(e.target) && !notifBtn.contains(e.target)) {
                    closeNotifDropdown();
                }
            });

            if (markAllBtn) {
                markAllBtn.addEventListener('click', async () => {
                    const url = notifBtn.getAttribute('data-mark-all-url');
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    if (!url) return;
                    markAllBtn.disabled = true;
                    // Shown as read at once, and put back when the server says no.
                    const unreadRows = Array.from(notifList?.querySelectorAll('.af-notif-dd-item.is-unread') || []);
                    const marks = [notifDot, notifBadge, markAllBtn].filter((el) => el && !el.hidden);
                    const showRead = (read) => {
                        unreadRows.forEach((row) => {
                            row.classList.toggle('is-unread', !read);
                            const dot = row.querySelector('.af-notif-dd-dot');
                            if (dot) dot.hidden = read;
                        });
                        marks.forEach((el) => { el.hidden = read; });
                    };
                    showRead(true);
                    try {
                        const res = await fetch(url, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': csrf,
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });
                        if (!res.ok) throw new Error('HTTP ' + res.status);
                        // Sync Admin Notifications page if currently open
                        document.querySelectorAll('.admin-inbox li.is-unread').forEach((li) => {
                            li.classList.remove('is-unread');
                            li.querySelector('.admin-inbox-title small')?.remove();
                        });
                    } catch (e) {
                        showRead(false);
                        showAfToast('Unable to mark notifications as read. Please try again.', 'error');
                    } finally {
                        markAllBtn.disabled = false;
                    }
                });
            }

            // Most alerts arrive over the live connection. While it is up, ask only every fifth minute for those sent in bulk.
            let bellTurns = 0;
            window.setInterval(() => {
                const live = window.Echo?.connector?.pusher?.connection?.state === 'connected';
                bellTurns += 1;
                if (document.visibilityState === 'visible' && (!live || bellTurns % 5 === 0)) {
                    fetchNotifications({ renderList: notifDropdown.classList.contains('open') });
                }
            }, 60000);
        }

        // 4. Generic Modal Triggers, Backdrop Dismissal & Focus Trap
        document.querySelectorAll('[data-open-af-modal]').forEach((btn) => {
            btn.addEventListener('click', () => {
                closeAccountPopover();
                closeNotifDropdown();
                const target = btn.getAttribute('data-open-af-modal');
                if (target) openAfModal(target);
            });
        });

        document.querySelectorAll('[data-close-modal]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const target = btn.getAttribute('data-close-modal');
                if (target === 'afConfirmModal') {
                    finishConfirm(false);
                } else if (target) {
                    closeAfModal(target);
                }
            });
        });

        document.querySelectorAll('.af-modal-backdrop').forEach((backdrop) => {
            backdrop.addEventListener('click', (e) => {
                if (e.target !== backdrop) return;
                if (backdrop.id === 'afConfirmModal') {
                    finishConfirm(false);
                } else {
                    closeAfModal(backdrop.id);
                }
            });
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                if (activeConfirmResolver) {
                    e.preventDefault();
                    finishConfirm(false);
                    return;
                }
                const topModal = modalStack[modalStack.length - 1];
                if (topModal && topModal.classList.contains('open')) {
                    e.preventDefault();
                    closeAfModal(topModal.id);
                    return;
                }
                closeAccountPopover();
                closeNotifDropdown();
                return;
            }

            if (e.key === 'Tab' && modalStack.length > 0) {
                const activeModal = modalStack[modalStack.length - 1];
                if (!activeModal || !activeModal.classList.contains('open')) return;
                const focusables = getFocusable(activeModal);
                if (focusables.length === 0) return;
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            }
        });

        // 5. Navigation Progress Bar with Export Guard & Safety Timeout
        const progress = document.getElementById('afNavProgress');
        let progressTimer = null;

        const clearNavProgress = () => {
            if (progressTimer) {
                window.clearTimeout(progressTimer);
                progressTimer = null;
            }
            progress?.classList.remove('is-active');
        };

        if (progress) {
            document.addEventListener('click', (e) => {
                const link = e.target.closest('a[href]');
                if (!link) return;
                const href = link.getAttribute('href') || '';
                if (
                    !href ||
                    href.startsWith('#') ||
                    href.startsWith('javascript:') ||
                    href.startsWith('mailto:') ||
                    href.startsWith('tel:') ||
                    link.target === '_blank' ||
                    link.hasAttribute('download') ||
                    link.hasAttribute('data-no-progress') ||
                    e.metaKey ||
                    e.ctrlKey ||
                    e.shiftKey ||
                    e.altKey ||
                    e.defaultPrevented
                ) {
                    return;
                }
                try {
                    const url = new URL(link.href, window.location.origin);
                    if (url.origin !== window.location.origin) return;
                    if (EXPORT_URL_RE.test(url.pathname)) return;
                    if (url.pathname === window.location.pathname && url.search === window.location.search) return;
                } catch (err) {
                    return;
                }
                clearNavProgress();
                progress.classList.add('is-active');
                progressTimer = window.setTimeout(clearNavProgress, 8000);
            });
            window.addEventListener('pageshow', clearNavProgress);
        }

        // 7. Connectivity Toasts
        window.addEventListener('offline', () => {
            showAfToast('You are offline. Changes will pause until your connection returns.', 'warning', 5200);
        });
        window.addEventListener('online', () => {
            showAfToast('Connection restored.', 'success', 3200);
        });
    });
})();
