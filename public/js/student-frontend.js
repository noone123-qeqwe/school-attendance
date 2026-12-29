/**
 * Smart Classroom Attendance — Student Frontend Runtime
 * Handles Dark Oxblood theme enforcement, collapsible sidebar,
 * Linear Command Palette (Ctrl+K), guarded shortcuts (Q/P), notifications,
 * accessible focus-trapped modals, live countdowns, toasts, and celebratory confetti.
 */
(function () {
    'use strict';

    const THEME_KEY = 'student_portal_theme';
    const SIDEBAR_KEY = 'sidebarMini';
    const FOCUSABLE_SELECTOR = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    /* ── 1. Theme Enforcement (Dark Oxblood Only) ─────────────────────────── */
    function enforceDarkTheme() {
        document.documentElement.setAttribute('data-student-theme', 'dark');
        document.documentElement.classList.add('dark');
        try {
            if (localStorage.getItem(THEME_KEY)) {
                localStorage.removeItem(THEME_KEY);
            }
        } catch (e) {}

        const metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) {
            metaTheme.setAttribute('content', '#0E0709');
        }
    }

    window.setStudentTheme = function () {
        enforceDarkTheme();
    };

    window.toggleStudentTheme = function () {
        enforceDarkTheme();
    };

    /* ── 2. Linear Toast Engine ───────────────────────────────────────────── */
    window.showToast = function (message, type = 'success', duration = 4200) {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const tone = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'success';
        const iconMap = {
            success: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--sf-emerald)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>',
            error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--sf-danger)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
            warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--sf-amber)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>',
            info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--sf-rose)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>',
        };

        const toast = document.createElement('div');
        toast.className = 'sf-toast is-' + tone;

        const iconSpan = document.createElement('span');
        iconSpan.style.display = 'inline-flex';
        iconSpan.innerHTML = iconMap[tone];

        const msgSpan = document.createElement('span');
        msgSpan.style.flex = '1';
        msgSpan.textContent = String(message ?? '');

        toast.append(iconSpan, msgSpan);
        container.appendChild(toast);
        const remove = () => {
            toast.classList.add('is-leaving');
            setTimeout(() => toast.remove(), 140);
        };
        toast.addEventListener('click', remove);
        setTimeout(remove, duration);
    };
    window.showPremiumToast = window.showToast;

    /* ── 3. Lightweight Zero-Dependency Confetti Burst ────────────────────── */
    window.sfConfettiBurst = function () {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const canvas = document.createElement('canvas');
        canvas.style.cssText = 'position:fixed;inset:0;width:100vw;height:100dvh;pointer-events:none;z-index:var(--sf-z-toast,2200);';
        canvas.width = window.innerWidth;
        canvas.height = window.innerHeight;
        document.body.appendChild(canvas);
        const ctx = canvas.getContext('2d');
        if (!ctx) { canvas.remove(); return; }

        const colors = ['#4E1C28', '#45C997', '#D8BEC4', '#F3F0EC', '#EAB354'];
        const particles = Array.from({ length: 64 }, () => ({
            x: canvas.width * 0.5,
            y: canvas.height * 0.42,
            vx: (Math.random() - 0.5) * 14,
            vy: (Math.random() - 0.85) * 13,
            w: 5 + Math.random() * 5,
            h: 3 + Math.random() * 4,
            rot: Math.random() * Math.PI * 2,
            vr: (Math.random() - 0.5) * 0.25,
            color: colors[Math.floor(Math.random() * colors.length)],
            alpha: 1,
        }));

        let frame = 0;
        const step = () => {
            frame++;
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            let alive = false;
            particles.forEach((p) => {
                p.x += p.vx;
                p.y += p.vy;
                p.vy += 0.28;
                p.vx *= 0.985;
                p.rot += p.vr;
                if (frame > 42) p.alpha -= 0.025;
                if (p.alpha > 0) {
                    alive = true;
                    ctx.save();
                    ctx.globalAlpha = Math.max(0, p.alpha);
                    ctx.translate(p.x, p.y);
                    ctx.rotate(p.rot);
                    ctx.fillStyle = p.color;
                    ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h);
                    ctx.restore();
                }
            });
            if (alive && frame < 120) requestAnimationFrame(step);
            else canvas.remove();
        };
        requestAnimationFrame(step);
    };

    /* ── 4. Collapsible Desktop Sidebar ───────────────────────────────────── */
    window.applyMini = function (collapsed) {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar) return;
        const isCollapsed = Boolean(collapsed) && !window.matchMedia('(max-width: 767.98px)').matches;
        sidebar.classList.toggle('collapsed', isCollapsed);
        document.body.classList.toggle('sf-sidebar-collapsed', isCollapsed);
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

    /* ── 5. Modals, Focus Trapping, Popovers & Confirm Dialogs ────────────── */
    const modalReturnFocus = new WeakMap();
    const modalTrapHandlers = new WeakMap();

    function getFocusableElements(container) {
        return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter((el) => {
            if (el.hasAttribute('hidden')) return false;
            const style = window.getComputedStyle(el);
            return style.display !== 'none' && style.visibility !== 'hidden' && el.offsetParent !== null;
        });
    }

    window.sfTrapFocus = function (container) {
        if (!container) return;
        window.sfReleaseFocusTrap(container);
        const handler = (e) => {
            if (e.key !== 'Tab') return;
            const focusables = getFocusableElements(container);
            if (!focusables.length) {
                e.preventDefault();
                return;
            }
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            if (e.shiftKey) {
                if (document.activeElement === first || !container.contains(document.activeElement)) {
                    e.preventDefault();
                    last.focus();
                }
            } else if (document.activeElement === last || !container.contains(document.activeElement)) {
                e.preventDefault();
                first.focus();
            }
        };
        modalTrapHandlers.set(container, handler);
        container.addEventListener('keydown', handler);
    };

    window.sfReleaseFocusTrap = function (container) {
        if (!container) return;
        const handler = modalTrapHandlers.get(container);
        if (handler) {
            container.removeEventListener('keydown', handler);
            modalTrapHandlers.delete(container);
        }
    };

    function syncModalBodyState() {
        const hasOpenOverlay = Boolean(document.querySelector('.sf-modal-backdrop.open, .sf-drawer.open'));
        document.body.style.overflow = hasOpenOverlay ? 'hidden' : '';
        document.body.classList.toggle('sf-modal-open', hasOpenOverlay);
    }

    function closeAllPopovers() {
        const accPopover = document.getElementById('sfAccountPopover');
        const accBtn = document.getElementById('sfSidebarAccountBtn');
        const notifDd = document.getElementById('sfNotifDropdown');
        const notifBtn = document.getElementById('topNavNotifBtn');
        accPopover?.classList.remove('open');
        accBtn?.setAttribute('aria-expanded', 'false');
        notifDd?.classList.remove('open');
        notifBtn?.setAttribute('aria-expanded', 'false');
    }

    window.openSfModal = function (id) {
        closeAllPopovers();
        const el = document.getElementById(id);
        if (!el) return;
        if (!el.classList.contains('open')) {
            modalReturnFocus.set(el, document.activeElement);
        }
        el.classList.add('open');
        el.setAttribute('aria-hidden', 'false');
        syncModalBodyState();
        window.sfTrapFocus(el);
        const focusables = getFocusableElements(el);
        const preferred = el.querySelector('input:not([type="hidden"]), select, textarea') || focusables[0];
        if (preferred) setTimeout(() => preferred.focus({ preventScroll: true }), 40);
    };

    window.closeSfModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        const wasOpen = el.classList.contains('open');
        el.classList.remove('open');
        el.setAttribute('aria-hidden', 'true');
        window.sfReleaseFocusTrap(el);
        syncModalBodyState();
        if (wasOpen) {
            const prev = modalReturnFocus.get(el);
            modalReturnFocus.delete(el);
            if (prev && typeof prev.focus === 'function' && document.contains(prev)) {
                setTimeout(() => prev.focus({ preventScroll: true }), 20);
            }
        }
    };

    window.sfConfirmPassword = function (options = {}) {
        return new Promise((resolve) => {
            const modal = document.getElementById('sfPasswordConfirmModal');
            const form = document.getElementById('sfPwdConfirmForm');
            const input = document.getElementById('sfPwdConfirmInput');
            const titleEl = document.getElementById('sfPwdModalTitle');
            const descEl = document.getElementById('sfPwdModalDesc');
            const submitBtn = document.getElementById('sfPwdModalSubmitBtn');
            const cancelBtn = document.getElementById('sfPwdModalCancelBtn');
            const closeBtn = document.getElementById('sfPwdModalCloseBtn');
            if (!modal || !form || !input) {
                resolve(null);
                return;
            }

            if (titleEl) titleEl.textContent = options.title || 'Confirm Your Password';
            if (descEl) descEl.textContent = options.message || 'Enter your account password to continue.';
            if (submitBtn) {
                submitBtn.textContent = options.confirmLabel || 'Continue';
                submitBtn.className = 'sf-btn ' + (options.danger ? 'sf-btn-danger' : 'sf-btn-primary');
            }
            input.value = '';
            input.type = 'password';
            window.enhancePasswordToggles?.(modal);

            let settled = false;
            const finish = (value) => {
                if (settled) return;
                settled = true;
                form.removeEventListener('submit', onSubmit);
                cancelBtn?.removeEventListener('click', onCancel);
                closeBtn?.removeEventListener('click', onCancel);
                modal.removeEventListener('click', onBackdrop);
                document.removeEventListener('keydown', onEsc, true);
                input.value = '';
                input.type = 'password';
                window.enhancePasswordToggles?.(modal);
                window.closeSfModal('sfPasswordConfirmModal');
                resolve(value);
            };
            const onSubmit = (e) => {
                e.preventDefault();
                const val = input.value;
                if (!val) {
                    input.focus();
                    return;
                }
                finish(val);
            };
            const onCancel = () => finish(null);
            const onBackdrop = (e) => { if (e.target === modal) finish(null); };
            const onEsc = (e) => { if (e.key === 'Escape') { e.stopPropagation(); finish(null); } };

            form.addEventListener('submit', onSubmit);
            cancelBtn?.addEventListener('click', onCancel);
            closeBtn?.addEventListener('click', onCancel);
            modal.addEventListener('click', onBackdrop);
            document.addEventListener('keydown', onEsc, true);

            window.openSfModal('sfPasswordConfirmModal');
        });
    };

    window.sfConfirmAction = function (options = {}) {
        return new Promise((resolve) => {
            const modal = document.getElementById('sfActionConfirmModal');
            const titleEl = document.getElementById('sfActionModalTitle');
            const descEl = document.getElementById('sfActionModalDesc');
            const submitBtn = document.getElementById('sfActionModalSubmitBtn');
            const cancelBtn = document.getElementById('sfActionModalCancelBtn');
            const closeBtn = document.getElementById('sfActionModalCloseBtn');
            if (!modal || !submitBtn) {
                resolve(false);
                return;
            }

            if (titleEl) titleEl.textContent = options.title || 'Confirm Action';
            if (descEl) descEl.textContent = options.message || 'Are you sure you want to continue?';
            submitBtn.textContent = options.confirmLabel || 'Confirm';
            submitBtn.className = 'sf-btn ' + (options.danger === false ? 'sf-btn-primary' : 'sf-btn-danger');

            let settled = false;
            const finish = (ok) => {
                if (settled) return;
                settled = true;
                submitBtn.removeEventListener('click', onConfirm);
                cancelBtn?.removeEventListener('click', onCancel);
                closeBtn?.removeEventListener('click', onCancel);
                modal.removeEventListener('click', onBackdrop);
                document.removeEventListener('keydown', onEsc, true);
                window.closeSfModal('sfActionConfirmModal');
                resolve(ok);
            };
            const onConfirm = () => finish(true);
            const onCancel = () => finish(false);
            const onBackdrop = (e) => { if (e.target === modal) finish(false); };
            const onEsc = (e) => { if (e.key === 'Escape') { e.stopPropagation(); finish(false); } };

            submitBtn.addEventListener('click', onConfirm);
            cancelBtn?.addEventListener('click', onCancel);
            closeBtn?.addEventListener('click', onCancel);
            modal.addEventListener('click', onBackdrop);
            document.addEventListener('keydown', onEsc, true);

            window.openSfModal('sfActionConfirmModal');
        });
    };

    /* ── 6. Notifications Bell Dropdown Polling ───────────────────────────── */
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

            const markBtn = document.getElementById('sfNotifMarkAllBtn');
            if (markBtn) markBtn.hidden = count <= 0;

            const list = document.getElementById('topNavNotifList');
            if (!list) return;
            const items = Array.isArray(data.notifications) ? data.notifications : [];
            if (!items.length) {
                list.innerHTML = '<div class="sf-notif-dd-empty">No notifications yet.</div>';
                return;
            }
            list.replaceChildren();
            items.forEach((n) => {
                const row = document.createElement('div');
                row.className = 'sf-notif-dd-item' + (n.is_read ? '' : ' is-unread');
                const dotEl = document.createElement('span');
                dotEl.className = 'sf-notif-dd-dot';
                if (n.is_read) dotEl.style.opacity = '0.25';

                const body = document.createElement('div');
                body.className = 'sf-notif-dd-body';
                const msg = document.createElement('div');
                msg.className = 'sf-notif-dd-msg';
                msg.textContent = String(n.message || '');
                const time = document.createElement('div');
                time.className = 'sf-notif-dd-time';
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
            // Silent retry on next open/poll
        } finally {
            notifFetching = false;
        }
    };

    /** Shows every alert as read right away, and returns the way back in case the server says no. */
    function showAllRead() {
        const rows = Array.from(document.querySelectorAll('.sf-notif-dd-item.is-unread'));
        const marks = ['topNavNotifDot', 'topNavNotifCount', 'sfNotifMarkAllBtn']
            .map((id) => document.getElementById(id))
            .filter((el) => el && !el.hidden);
        const paint = (read) => {
            rows.forEach((row) => {
                row.classList.toggle('is-unread', !read);
                const dot = row.querySelector('.sf-notif-dd-dot');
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
            if (!res.ok) throw new Error('HTTP ' + res.status);
            window.refreshNotificationBell();
        } catch (e) {
            undo();
            window.showToast?.('Could not mark notifications as read. Please retry.', 'error', 3400);
        } finally {
            markingAllRead = false;
        }
    };

    /* ── 7. Linear Command Palette (Ctrl+K) ───────────────────────────────── */
    function initCommandPalette() {
        const overlay = document.getElementById('cmdPaletteOverlay');
        const input = document.getElementById('cmdPaletteInput');
        const listEl = document.getElementById('cmdPaletteItems');
        if (!overlay || !input || !listEl) return;

        const items = Array.isArray(window.__SF_COMMANDS__) ? window.__SF_COMMANDS__ : [];
        let filtered = items.slice();
        let activeIdx = 0;

        function render() {
            listEl.replaceChildren();
            if (!filtered.length) {
                listEl.innerHTML = '<div class="sf-notif-dd-empty">No matching commands or courses.</div>';
                return;
            }
            filtered.forEach((item, idx) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.id = 'sfCmdOpt_' + idx;
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', idx === activeIdx ? 'true' : 'false');
                btn.className = 'sf-cmd-item' + (idx === activeIdx ? ' active' : '');
                btn.dataset.cmdIdx = String(idx);
                btn.innerHTML = `
                    <span class="sf-cmd-item-left">
                        <span class="sf-cmd-item-icon">${item.icon || ''}</span>
                        <span class="sf-cmd-item-copy">
                            <strong></strong>
                            <span></span>
                        </span>
                    </span>
                    <span class="sf-cmd-enter">↵</span>
                `;
                btn.querySelector('strong').textContent = item.label || '';
                btn.querySelector('span.sf-cmd-item-copy span').textContent = item.hint || '';
                btn.addEventListener('mouseenter', () => {
                    activeIdx = idx;
                    syncActive();
                });
                btn.addEventListener('click', () => execute(item));
                listEl.appendChild(btn);
            });
            input.setAttribute('aria-activedescendant', filtered.length ? ('sfCmdOpt_' + activeIdx) : '');
        }

        function syncActive() {
            listEl.querySelectorAll('.sf-cmd-item').forEach((el, idx) => {
                const isAct = idx === activeIdx;
                el.classList.toggle('active', isAct);
                el.setAttribute('aria-selected', isAct ? 'true' : 'false');
                if (isAct) el.scrollIntoView({ block: 'nearest' });
            });
            input.setAttribute('aria-activedescendant', filtered.length ? ('sfCmdOpt_' + activeIdx) : '');
        }

        function execute(item) {
            closePalette();
            if (!item) return;
            if (item.url) {
                window.location.assign(item.url);
            }
        }

        let palettePrevFocus = null;
        function openPalette() {
            closeAllPopovers();
            palettePrevFocus = document.activeElement;
            overlay.classList.add('open');
            overlay.setAttribute('aria-hidden', 'false');
            input.setAttribute('aria-expanded', 'true');
            syncModalBodyState();
            window.sfTrapFocus(overlay);
            input.value = '';
            filtered = items.slice();
            activeIdx = 0;
            render();
            setTimeout(() => input.focus({ preventScroll: true }), 20);
        }

        function closePalette() {
            const wasOpen = overlay.classList.contains('open');
            overlay.classList.remove('open');
            overlay.setAttribute('aria-hidden', 'true');
            input.setAttribute('aria-expanded', 'false');
            input.setAttribute('aria-activedescendant', '');
            window.sfReleaseFocusTrap(overlay);
            syncModalBodyState();
            if (wasOpen && palettePrevFocus && typeof palettePrevFocus.focus === 'function' && document.contains(palettePrevFocus)) {
                const prev = palettePrevFocus;
                setTimeout(() => prev.focus({ preventScroll: true }), 20);
            }
            palettePrevFocus = null;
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

    /* ── 8. Global Boot & Event Wiring ────────────────────────────────────── */
    document.addEventListener('DOMContentLoaded', () => {
        enforceDarkTheme();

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

        // Keyboard activation for focusable file-input <label for="..." tabindex="0">
        document.addEventListener('keydown', (e) => {
            if ((e.key === 'Enter' || e.key === ' ') && e.target instanceof HTMLLabelElement && e.target.hasAttribute('for')) {
                e.preventDefault();
                const targetInput = document.getElementById(e.target.getAttribute('for'));
                targetInput?.click();
            }
        });

        // Sidebar Account Popover with ARIA & arrow navigation
        const accBtn = document.getElementById('sfSidebarAccountBtn');
        const accPopover = document.getElementById('sfAccountPopover');
        if (accBtn && accPopover) {
            accBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                const willOpen = !accPopover.classList.contains('open');
                closeAllPopovers();
                if (willOpen) {
                    accPopover.classList.add('open');
                    accBtn.setAttribute('aria-expanded', 'true');
                    const firstItem = accPopover.querySelector('[role="menuitem"]');
                    if (firstItem) setTimeout(() => firstItem.focus({ preventScroll: true }), 20);
                }
            });
            accPopover.addEventListener('keydown', (e) => {
                const menuItems = Array.from(accPopover.querySelectorAll('[role="menuitem"]'));
                if (!menuItems.length) return;
                const idx = menuItems.indexOf(document.activeElement);
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    menuItems[(idx + 1) % menuItems.length].focus();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    menuItems[(idx - 1 + menuItems.length) % menuItems.length].focus();
                } else if (e.key === 'Home') {
                    e.preventDefault();
                    menuItems[0].focus();
                } else if (e.key === 'End') {
                    e.preventDefault();
                    menuItems[menuItems.length - 1].focus();
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    closeAllPopovers();
                    accBtn.focus();
                }
            });
        }

        // Notifications Bell Dropdown with ARIA state sync
        const notifBtn = document.getElementById('topNavNotifBtn');
        const notifDd = document.getElementById('sfNotifDropdown');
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
            if (!e.target.closest('#sfAccountPopover, #sfSidebarAccountBtn, #sfNotifDropdown, #topNavNotifBtn')) {
                closeAllPopovers();
            }
        });

        // Close modal backdrops on click outside or close buttons (skip promise-managed confirm modals)
        document.querySelectorAll('.sf-modal-backdrop').forEach((backdrop) => {
            if (backdrop.id === 'sfPasswordConfirmModal' || backdrop.id === 'sfActionConfirmModal') return;
            backdrop.addEventListener('click', (e) => {
                if (e.target === backdrop) window.closeSfModal(backdrop.id);
            });
        });

        document.querySelectorAll('[data-close-modal]').forEach((btn) => {
            btn.addEventListener('click', () => window.closeSfModal(btn.getAttribute('data-close-modal')));
        });

        // Global keyboard shortcuts (Ctrl+K, guarded Q for QR, P for PIN, Escape)
        document.addEventListener('keydown', (e) => {
            if (e.isComposing) return;

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                if (document.body.classList.contains('sf-gate-mode')) return;
                e.preventDefault();
                const overlay = document.getElementById('cmdPaletteOverlay');
                if (overlay?.classList.contains('open')) window.closeCommandPalette?.();
                else window.openCommandPalette?.();
                return;
            }

            if (e.key === 'Escape') {
                closeAllPopovers();
                window.closeCommandPalette?.();
                document.querySelectorAll('.sf-modal-backdrop.open').forEach((m) => {
                    if (m.id !== 'sfPasswordConfirmModal' && m.id !== 'sfActionConfirmModal') {
                        window.closeSfModal(m.id);
                    }
                });
                window.closeCourseDrawer?.();
                return;
            }

            const tag = document.activeElement?.tagName;
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || document.activeElement?.isContentEditable) return;
            if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) return;
            if (document.body.classList.contains('sf-scanner-mode') || document.body.classList.contains('sf-gate-mode')) return;
            if (document.querySelector('.sf-modal-backdrop.open, .sf-drawer.open, .sf-account-popover.open, .sf-notif-dropdown.open, .ppm-modal.show, .pwa-ios-modal.show, .pwa-update-banner.show')) return;

            const k = e.key.toLowerCase();
            if (k === 'q' && document.body.dataset.scanQrUrl) {
                window.location.assign(document.body.dataset.scanQrUrl);
            } else if (k === 'p' && document.body.dataset.scanPinUrl) {
                window.location.assign(document.body.dataset.scanPinUrl);
            }
        });

        // Haptic feedback helper
        window.triggerHaptic = function (type = 'light') {
            if (!('vibrate' in navigator) || !navigator.vibrate) return;
            try {
                if (type === 'light') navigator.vibrate(8);
                else if (type === 'medium') navigator.vibrate(16);
                else if (type === 'success') navigator.vibrate([12, 28, 18]);
                else if (type === 'error') navigator.vibrate([24, 36, 24]);
            } catch (e) {}
        };

        // Instant navigation feedback bar & pressed state for back buttons and portal links
        let navProgressSafetyTimer = null;
        window.sfStartNavProgress = function (triggerEl) {
            const bar = document.getElementById('sfNavProgress');
            if (bar) {
                bar.classList.remove('is-active');
                void bar.offsetWidth;
                bar.classList.add('is-active');
            }
            if (triggerEl && triggerEl.classList) {
                triggerEl.classList.add('is-navigating');
            }
            if (navProgressSafetyTimer) clearTimeout(navProgressSafetyTimer);
            navProgressSafetyTimer = setTimeout(() => window.sfStopNavProgress?.(), 15000);
        };

        window.sfStopNavProgress = function () {
            if (navProgressSafetyTimer) {
                clearTimeout(navProgressSafetyTimer);
                navProgressSafetyTimer = null;
            }
            document.getElementById('sfNavProgress')?.classList.remove('is-active');
            document.querySelectorAll('.is-navigating').forEach((el) => el.classList.remove('is-navigating'));
        };

        document.addEventListener('click', (e) => {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            const link = e.target.closest('a[href]');
            if (!link) return;
            if (link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
            const rawHref = (link.getAttribute('href') || '').trim();
            if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('javascript:') || rawHref.startsWith('mailto:') || rawHref.startsWith('tel:')) return;
            try {
                const dest = new URL(link.href, window.location.href);
                if (dest.origin !== window.location.origin) return;
                if (dest.pathname === window.location.pathname && dest.search === window.location.search && dest.hash) return;
            } catch (err) {
                return;
            }
            window.sfStartNavProgress(link);
        });

        window.addEventListener('pageshow', () => window.sfStopNavProgress());
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') window.sfStopNavProgress();
        });

        // Replace any broken avatar <img> inside header/sidebar/modal slots with crisp initials.
        document.addEventListener('error', (event) => {
            const img = event.target;
            if (!img || img.tagName !== 'IMG') return;
            const slot = img.closest('[data-avatar-slot], .sf-avatar');
            if (!slot) return;
            const raw = (slot.getAttribute('data-initials') || img.getAttribute('alt') || 'US').trim();
            const parts = raw.split(/\s+/).filter(Boolean);
            const initials = parts.length >= 2
                ? (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
                : raw.slice(0, 2).toUpperCase() || 'US';
            img.remove();
            slot.textContent = initials;
        }, true);

        // Unread dot is already server-rendered by SidebarComposer, and opening the bell
        // fetches immediately; poll every 120s only while tab is visible and Reverb WS isn't connected.
        if (document.body.dataset.notifPollUrl) {
            setInterval(() => {
                const wsState = window.Echo?.connector?.pusher?.connection?.state;
                if (document.visibilityState === 'visible' && wsState !== 'connected') {
                    window.refreshNotificationBell();
                }
            }, 120000);
        }
    });
})();
