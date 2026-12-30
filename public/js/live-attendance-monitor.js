(function (global) {
    'use strict';

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ch];
        });
    }

    function getInitials(name) {
        const parts = String(name || 'ST').trim().split(/\s+/).filter(Boolean);
        if (parts.length === 0) return 'ST';
        if (parts.length === 1) return parts[0].substring(0, 2).toUpperCase();
        return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
    }

    function methodLabel(student) {
        if (student.released) {
            return student.has_captured_selfie ? 'Released · QR & Selfie' : 'Released · Checks complete';
        }
        if (student.needs_check) {
            return (student.monitoring_status === 'unreliable_gps' ? 'Weak GPS' : 'Phone not responding') + (student.last_verified ? ' · Last confirmed ' + student.last_verified : '');
        }
        if (student.verification_channel === 'peer_biometric') {
            const voucher = student.voucher_student_name ? ' · ' + student.voucher_student_name : '';
            const dist = student.distance ? ' · ' + student.distance + ' GPS' : '';
            return 'Peer Biometric' + voucher + dist;
        }
        const method = String(student.verification_method || '').toLowerCase();
        if (method === 'manual_override' || method === 'manual') {
            return student.status === 'Absent' ? 'Manual · Marked Absent' : 'Manual Check-in';
        }
        if (student.status === 'Outside Area') {
            if (student.distance) return 'GPS · ' + student.distance + ' (Outside)';
            return 'GPS · Outside' + (student.outside_since ? ' since ' + student.outside_since : '');
        }
        if (student.status === 'Escaped') {
            return 'GPS · Left' + (student.escaped_at ? ' at ' + student.escaped_at : '');
        }
        if (student.has_captured_selfie) {
            return student.distance
                ? 'QR & Selfie · ' + student.distance + ' GPS (Verified)'
                : 'QR & Selfie (Verified)';
        }
        if (student.is_checked_in) {
            if (student.distance) return 'QR · ' + student.distance + ' GPS (Verified)';
            if (method.includes('face')) return 'Face Selfie (Verified)';
            if (method === 'qr') return 'QR (Verified)';
            return 'Verified Check-in';
        }
        if (student.status === 'Absent') {
            return 'Marked Absent';
        }
        return 'Awaiting check-in';
    }

    function statusMeta(status) {
        switch (status) {
            case 'Present':
                return { cls: 'is-present', icon: 'bi-check-circle-fill', label: 'Present' };
            case 'Late':
                return { cls: 'is-late', icon: 'bi-clock-fill', label: 'Late' };
            case 'Absent':
                return { cls: 'is-absent', icon: 'bi-x-circle-fill', label: 'Absent' };
            case 'Outside Area':
                return { cls: 'is-outside', icon: 'bi-exclamation-diamond-fill', label: 'Outside Area' };
            case 'Escaped':
                return { cls: 'is-escaped', icon: 'bi-person-x-fill', label: 'Escaped' };
            default:
                return { cls: 'is-unmarked', icon: 'bi-dash-circle', label: 'Not Checked In' };
        }
    }

    class LiveAttendanceMonitor {
        constructor(rootEl, options) {
            this.root = rootEl;
            this.opts = Object.assign({
                pollIntervalMs: 4000,
                autoOpenQrOnDesktop: true,
                onShowQr: null,
                onQrDockChange: null,
                onProjector: null,
                onExtend: null,
                onRelease: null,
                onEndSession: null,
                onOverrideStatus: null,
                onNewCheckIn: null,
                onSessionEnded: null,
                onDataLoaded: null,
            }, options || {});

            this.role = rootEl.dataset.role || 'teacher';
            this.canOverride = rootEl.dataset.canOverride === '1';
            this.sessionId = rootEl.dataset.sessionId ? Number(rootEl.dataset.sessionId) : null;
            this.clockinsUrl = rootEl.dataset.clockinsUrl || '';
            this.activeFilter = 'checked_in';
            this.searchQuery = '';
            this.manualSearchQuery = '';
            this.manualScope = 'pending';
            this.studentsById = new Map();
            this.seenCheckedInKeys = new Set();
            this.newArrivalIds = new Set();
            this.initialSyncCompleted = false;
            this.isInitialLoading = false;
            this.isQrDockOpen = false;
            this.lastStats = {
                total: 0,
                checkedIn: 0,
                present: 0,
                late: 0,
                absent: 0,
                explicitAbsent: 0,
                outside: 0,
                escaped: 0,
                unmarked: 0,
            };
            this.consecutiveFailures = 0;
            this.pausedUntil = 0;
            this.pollTimer = null;
            this.debounceTimer = null;
            this.inFlight = null;
            this.isRunning = false;

            this.els = {
                stage: rootEl.querySelector('[data-lam-stage]'),
                feed: rootEl.querySelector('[data-lam-feed]'),
                qrDock: rootEl.querySelector('[data-lam-qr-dock]'),
                qrToggleBtn: rootEl.querySelector('[data-lam-qr-toggle-btn]'),
                qrToggleText: rootEl.querySelector('[data-lam-qr-toggle-text]'),
                qrToggleIcon: rootEl.querySelector('[data-lam-qr-toggle-icon]'),
                search: rootEl.querySelector('[data-lam-search]'),
                sessionPill: rootEl.querySelector('[data-lam-session-pill]'),
                sessionStatus: rootEl.querySelector('[data-lam-session-status]'),
                releaseBtn: rootEl.querySelector('[data-lam-action="release-checked-in"]'),
                classLabel: rootEl.querySelector('[data-lam-class-label]'),
                subjectLabel: rootEl.querySelector('[data-lam-subject-label]'),
                startedAt: rootEl.querySelector('[data-lam-started-at]'),
                remaining: rootEl.querySelector('[data-lam-remaining]'),
                presentCount: rootEl.querySelector('[data-lam-present-count]'),
                totalCount: rootEl.querySelector('[data-lam-total-count]'),
                kpiPresent: rootEl.querySelector('[data-lam-kpi-present]'),
                kpiLate: rootEl.querySelector('[data-lam-kpi-late]'),
                kpiAbsent: rootEl.querySelector('[data-lam-kpi-absent]'),
                kpiAbsentSub: rootEl.querySelector('[data-lam-kpi-absent-sub]'),
                progressPct: rootEl.querySelector('[data-lam-progress-pct]'),
                barPresent: rootEl.querySelector('[data-lam-bar-present]'),
                barLate: rootEl.querySelector('[data-lam-bar-late]'),
                connPill: rootEl.querySelector('[data-lam-conn-pill]'),
                connText: rootEl.querySelector('[data-lam-conn-text]'),
                leavingBanner: rootEl.querySelector('[data-lam-leaving-banner]'),
                leavingText: rootEl.querySelector('[data-lam-leaving-text]'),
                syncBanner: rootEl.querySelector('[data-lam-sync-banner]'),
                syncErrorText: rootEl.querySelector('[data-lam-sync-error-text]'),
                alertsTab: rootEl.querySelector('[data-lam-alerts-tab]'),
                lightbox: rootEl.querySelector('[data-lam-lightbox]'),
                lbImg: rootEl.querySelector('[data-lam-lb-img]'),
                lbName: rootEl.querySelector('[data-lam-lb-name]'),
                lbId: rootEl.querySelector('[data-lam-lb-id]'),
                lbTime: rootEl.querySelector('[data-lam-lb-time]'),
                lbStatus: rootEl.querySelector('[data-lam-lb-status]'),
                lbClose: rootEl.querySelector('[data-lam-lb-close]'),
                manualModal: rootEl.querySelector('[data-lam-manual-modal]'),
                manualClose: rootEl.querySelector('[data-lam-manual-close]'),
                manualSearch: rootEl.querySelector('[data-lam-manual-search]'),
                manualList: rootEl.querySelector('[data-lam-manual-list]'),
            };

            this.bindEvents();
        }

        bindEvents() {
            const self = this;

            this.root.addEventListener('click', function (e) {
                const closeQrBtn = e.target.closest('[data-lam-qr-close]');
                if (closeQrBtn) {
                    self.closeQrDock();
                    return;
                }

                // Close QR overlay when clicking dark backdrop on mobile/tablet (< 1024px)
                if (self.els.qrDock && e.target === self.els.qrDock && self.isQrDockOpen) {
                    self.closeQrDock();
                    return;
                }

                // Close Manual Check-in modal on backdrop click or close button
                if (e.target.closest('[data-lam-manual-close]')) {
                    self.closeManualModal();
                    return;
                }
                if (self.els.manualModal && e.target === self.els.manualModal) {
                    self.closeManualModal();
                    return;
                }

                const manualScopeBtn = e.target.closest('[data-lam-manual-scope]');
                if (manualScopeBtn) {
                    self.manualScope = manualScopeBtn.dataset.lamManualScope || 'pending';
                    self.root.querySelectorAll('[data-lam-manual-scope]').forEach(function (btn) {
                        btn.classList.toggle('is-active', btn.dataset.lamManualScope === self.manualScope);
                    });
                    self.renderManualList();
                    return;
                }

                const actionBtn = e.target.closest('[data-lam-action]');
                if (actionBtn) {
                    const action = actionBtn.dataset.lamAction;
                    if (action === 'toggle-qr') {
                        if (self.els.qrDock) {
                            self.toggleQrDock();
                        } else if (typeof self.opts.onShowQr === 'function') {
                            self.opts.onShowQr();
                        }
                    } else if (action === 'show-qr') {
                        if (self.els.qrDock) {
                            self.openQrDock();
                        } else if (typeof self.opts.onShowQr === 'function') {
                            self.opts.onShowQr();
                        }
                    } else if (action === 'open-manual-checkin') {
                        self.openManualModal();
                    }
                    if (action === 'projector' && typeof self.opts.onProjector === 'function') self.opts.onProjector();
                    if (action === 'release-checked-in' && typeof self.opts.onRelease === 'function') {
                        self.opts.onRelease();
                    }
                    if (action === 'release-student' && typeof self.opts.onRelease === 'function') {
                        const student = self.studentsById.get(Number(actionBtn.dataset.studentId));
                        if (student && student.can_release) self.opts.onRelease(student);
                    }
                    if (action === 'end-session' && typeof self.opts.onEndSession === 'function') self.opts.onEndSession();
                    if (action === 'hide-leaving') {
                        self.leavingHidden = true;
                        self.els.leavingBanner.hidden = true;
                    }
                    if (action === 'retry-sync') self.fetchNow();
                    return;
                }

                const kpiFilterCard = e.target.closest('[data-lam-kpi-filter]');
                if (kpiFilterCard && !e.target.closest('button')) {
                    self.setFilter(kpiFilterCard.dataset.lamKpiFilter);
                    return;
                }

                const filterBtn = e.target.closest('[data-lam-filter]');
                if (filterBtn) {
                    self.setFilter(filterBtn.dataset.lamFilter);
                    return;
                }

                const overrideBtn = e.target.closest('[data-lam-override]');
                if (overrideBtn && typeof self.opts.onOverrideStatus === 'function') {
                    e.preventDefault();
                    const sid = Number(overrideBtn.dataset.studentId);
                    const status = overrideBtn.dataset.lamOverride;
                    if (Number.isFinite(sid) && status) {
                        const rowWrap = overrideBtn.closest('.lam-manual-row');
                        const rowButtons = rowWrap ? rowWrap.querySelectorAll('button') : [];
                        rowButtons.forEach(function (b) { b.disabled = true; });
                        Promise.resolve(self.opts.onOverrideStatus(sid, status, e)).finally(function () {
                            rowButtons.forEach(function (b) { b.disabled = false; });
                        });
                    }
                    return;
                }

                const selfieBtn = e.target.closest('[data-lam-selfie-preview]');
                if (selfieBtn && !selfieBtn.classList.contains('is-static')) {
                    const sid = Number(selfieBtn.dataset.lamSelfiePreview);
                    const student = self.studentsById.get(sid);
                    if (student && student.selfie_url) {
                        self.openLightbox(student);
                    }
                }
            });

            this.root.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' && e.key !== ' ') return;
                const kpiFilterCard = e.target.closest('[data-lam-kpi-filter]');
                if (kpiFilterCard && e.target === kpiFilterCard) {
                    e.preventDefault();
                    self.setFilter(kpiFilterCard.dataset.lamKpiFilter);
                }
            });

            if (this.els.search) {
                this.els.search.addEventListener('input', function () {
                    self.searchQuery = String(self.els.search.value || '').trim().toLowerCase();
                    self.renderFeed();
                });
            }

            if (this.els.manualSearch) {
                this.els.manualSearch.addEventListener('input', function () {
                    self.manualSearchQuery = String(self.els.manualSearch.value || '').trim().toLowerCase();
                    self.renderManualList();
                });
            }

            if (this.els.lbClose) {
                this.els.lbClose.addEventListener('click', function () { self.closeLightbox(); });
            }
            if (this.els.lightbox) {
                this.els.lightbox.addEventListener('click', function (e) {
                    if (e.target === self.els.lightbox) self.closeLightbox();
                });
            }

            this._onKeyDown = function (e) {
                if (e.key !== 'Escape') return;
                if (self.els.manualModal && !self.els.manualModal.hidden) {
                    self.closeManualModal();
                    return;
                }
                if (self.els.lightbox && !self.els.lightbox.hidden) {
                    self.closeLightbox();
                    return;
                }
                if (self.isQrDockOpen && typeof window !== 'undefined' && (window.innerWidth || 1280) < 1024) {
                    self.closeQrDock();
                }
            };
            document.addEventListener('keydown', this._onKeyDown);

            this._onOnline = function () {
                if (!self.isRunning) return;
                self.setConnectionState('syncing', 'Reconnecting…');
                self.fetchNow();
            };
            this._onOffline = function () {
                if (!self.isRunning) return;
                self.setConnectionState('offline', 'Offline');
                self.showSyncBanner('You are offline. Live check-ins will automatically resynchronize when connectivity returns.');
            };
            this._onVisibility = function () {
                if (!document.hidden && self.isRunning) {
                    self.fetchNow();
                }
            };
            window.addEventListener('online', this._onOnline);
            window.addEventListener('offline', this._onOffline);
            document.addEventListener('visibilitychange', this._onVisibility);
        }

        openQrDock() {
            if (!this.els.qrDock) return;
            this.isQrDockOpen = true;
            this.els.qrDock.hidden = false;
            if (this.els.stage) this.els.stage.classList.add('has-qr-open');
            this.syncQrToggleButton();
            if (typeof this.opts.onQrDockChange === 'function') this.opts.onQrDockChange(true);
            if (typeof this.opts.onShowQr === 'function') this.opts.onShowQr();
            if (this.initialSyncCompleted && this.getFilteredStudents().length === 0) {
                this.renderFeed();
            }
        }

        closeQrDock() {
            if (!this.els.qrDock) return;
            this.isQrDockOpen = false;
            this.els.qrDock.hidden = true;
            if (this.els.stage) this.els.stage.classList.remove('has-qr-open');
            this.syncQrToggleButton();
            if (typeof this.opts.onQrDockChange === 'function') this.opts.onQrDockChange(false);
            if (this.initialSyncCompleted && this.getFilteredStudents().length === 0) {
                this.renderFeed();
            }
        }

        toggleQrDock() {
            if (this.isQrDockOpen) this.closeQrDock();
            else this.openQrDock();
        }

        syncQrToggleButton() {
            if (!this.els.qrToggleBtn) return;
            this.els.qrToggleBtn.classList.toggle('is-dock-active', this.isQrDockOpen);
            this.els.qrToggleBtn.setAttribute('aria-expanded', this.isQrDockOpen ? 'true' : 'false');
            if (this.els.qrToggleText) {
                this.els.qrToggleText.textContent = this.isQrDockOpen ? 'Hide QR Code' : 'Show QR Code';
            }
            if (this.els.qrToggleIcon) {
                this.els.qrToggleIcon.className = this.isQrDockOpen ? 'bi bi-eye-slash' : 'bi bi-qr-code';
            }
        }

        openLightbox(student) {
            if (!this.els.lightbox || !this.els.lbImg) return;
            const meta = statusMeta(student.status);
            this.els.lbImg.src = student.selfie_url;
            this.els.lbImg.alt = (student.name || 'Student') + ' verification selfie';
            if (this.els.lbName) this.els.lbName.textContent = student.name || 'Student';
            if (this.els.lbId) this.els.lbId.textContent = 'Student ID: ' + (student.student_number || '—');
            if (this.els.lbTime) this.els.lbTime.textContent = 'Checked in: ' + (student.time || '—');
            if (this.els.lbStatus) {
                this.els.lbStatus.className = 'lam-status-badge ' + meta.cls;
                this.els.lbStatus.textContent = meta.label;
            }
            this.els.lightbox.hidden = false;
            if (this.els.lbClose) this.els.lbClose.focus();
        }

        closeLightbox() {
            if (!this.els.lightbox) return;
            this.els.lightbox.hidden = true;
            if (this.els.lbImg) this.els.lbImg.removeAttribute('src');
        }

        openManualModal() {
            if (!this.els.manualModal || !this.canOverride) return;
            this.manualSearchQuery = '';
            if (this.els.manualSearch) this.els.manualSearch.value = '';
            const hasPending = Array.from(this.studentsById.values()).some(function (s) { return !s.is_checked_in; });
            this.manualScope = hasPending ? 'pending' : 'all';
            this.root.querySelectorAll('[data-lam-manual-scope]').forEach((btn) => {
                btn.classList.toggle('is-active', btn.dataset.lamManualScope === this.manualScope);
            });
            this.renderManualList();
            this.els.manualModal.hidden = false;
            if (this.els.manualSearch) this.els.manualSearch.focus();
        }

        closeManualModal() {
            if (!this.els.manualModal) return;
            this.els.manualModal.hidden = true;
        }

        renderManualList() {
            if (!this.els.manualList) return;
            const allStudents = Array.from(this.studentsById.values());
            const pendingCount = allStudents.filter(function (s) { return !s.is_checked_in; }).length;
            const pendingBadge = this.root.querySelector('[data-lam-manual-count="pending"]');
            const allBadge = this.root.querySelector('[data-lam-manual-count="all"]');
            if (pendingBadge) pendingBadge.textContent = String(pendingCount);
            if (allBadge) allBadge.textContent = String(allStudents.length);

            let list = allStudents;
            if (this.manualScope === 'pending') {
                list = list.filter(function (s) { return !s.is_checked_in; });
            }
            if (this.manualSearchQuery) {
                const q = this.manualSearchQuery;
                list = list.filter(function (s) {
                    return s.name.toLowerCase().includes(q)
                        || s.student_number.toLowerCase().includes(q)
                        || s.status.toLowerCase().includes(q);
                });
            }

            list.sort(function (a, b) {
                if (a.is_checked_in !== b.is_checked_in) return a.is_checked_in ? 1 : -1;
                return a.name.localeCompare(b.name);
            });

            if (list.length === 0) {
                this.els.manualList.innerHTML =
                    '<div class="lam-manual-empty">'
                    + (this.manualSearchQuery
                        ? 'No enrolled students match your search.'
                        : (this.manualScope === 'pending'
                            ? 'All enrolled students are already checked in! Switch to "All Enrolled" to adjust a status.'
                            : 'No enrolled students found for this subject.'))
                    + '</div>';
                return;
            }

            this.els.manualList.innerHTML = list.map(function (student) {
                const meta = statusMeta(student.status);
                const initials = getInitials(student.name);
                const safeName = escapeHtml(student.name);
                const safeId = escapeHtml(student.student_number);
                return '<div class="lam-manual-row" data-lam-manual-student="' + student.id + '">'
                    + '<div class="lam-manual-student">'
                    + '<span class="lam-manual-avatar ' + meta.cls + '">' + escapeHtml(initials) + '</span>'
                    + '<div class="lam-manual-info">'
                    + '<div class="lam-manual-name">' + safeName + '</div>'
                    + '<div class="lam-manual-meta">'
                    + '<span class="lam-mono">ID: ' + safeId + '</span>'
                    + '<span class="lam-status-badge ' + meta.cls + '">' + escapeHtml(meta.label) + '</span>'
                    + '</div>'
                    + '</div>'
                    + '</div>'
                    + '<div class="lam-manual-actions">'
                    + '<button type="button" class="lam-manual-act is-present' + (student.status === 'Present' ? ' is-current' : '') + '" data-lam-override="Present" data-student-id="' + student.id + '">Present</button>'
                    + '<button type="button" class="lam-manual-act is-late' + (student.status === 'Late' ? ' is-current' : '') + '" data-lam-override="Late" data-student-id="' + student.id + '">Late</button>'
                    + '<button type="button" class="lam-manual-act is-absent' + (student.status === 'Absent' ? ' is-current' : '') + '" data-lam-override="Absent" data-student-id="' + student.id + '">Absent</button>'
                    + '</div>'
                    + '</div>';
            }).join('');
        }

        setFilter(filter) {
            this.activeFilter = filter || 'checked_in';
            this.root.querySelectorAll('[data-lam-filter]').forEach(function (btn) {
                const active = btn.dataset.lamFilter === filter;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            this.root.querySelectorAll('[data-lam-kpi-filter]').forEach(function (card) {
                card.classList.toggle('is-selected', card.dataset.lamKpiFilter === filter);
            });
            this.renderFeed();
        }

        setConnectionState(state, label) {
            if (!this.els.connPill || !this.els.connText) return;
            this.els.connPill.classList.remove('is-reconnecting', 'is-offline');
            if (state === 'reconnecting' || state === 'syncing') {
                this.els.connPill.classList.add('is-reconnecting');
            } else if (state === 'offline') {
                this.els.connPill.classList.add('is-offline');
            }
            this.els.connText.textContent = label || 'Live Sync';
        }

        showSyncBanner(message) {
            if (!this.els.syncBanner) return;
            if (this.els.syncErrorText && message) this.els.syncErrorText.textContent = message;
            this.els.syncBanner.hidden = false;
        }

        hideSyncBanner() {
            if (this.els.syncBanner) this.els.syncBanner.hidden = true;
        }

        updateRemainingText(formatted) {
            if (this.els.remaining) {
                this.els.remaining.textContent = formatted || '--:--';
            }
        }

        start(config) {
            const cfg = config || {};
            if (cfg.sessionId) this.sessionId = Number(cfg.sessionId);
            if (cfg.clockinsUrl) this.clockinsUrl = cfg.clockinsUrl;
            if (cfg.startedAt && this.els.startedAt) this.els.startedAt.textContent = cfg.startedAt;
            if (cfg.classLabel && this.els.classLabel) this.els.classLabel.textContent = cfg.classLabel;
            if (cfg.subjectLabel && this.els.subjectLabel) this.els.subjectLabel.textContent = cfg.subjectLabel;

            this.root.dataset.sessionId = this.sessionId ? String(this.sessionId) : '';
            this.studentsById.clear();
            this.seenCheckedInKeys.clear();
            this.newArrivalIds.clear();
            this.initialSyncCompleted = false;
            this.isInitialLoading = true;
            this.lastStats = {
                total: 0,
                checkedIn: 0,
                present: 0,
                late: 0,
                absent: 0,
                explicitAbsent: 0,
                outside: 0,
                escaped: 0,
                unmarked: 0,
            };
            this.consecutiveFailures = 0;
            this.pausedUntil = 0;
            this.isRunning = true;
            this.root.hidden = false;
            if (this.els.sessionPill) this.els.sessionPill.classList.remove('is-ended');
            if (this.els.sessionStatus) this.els.sessionStatus.textContent = 'Session Active';
            if (this.els.releaseBtn) this.els.releaseBtn.hidden = true;
            this.leavingHidden = false;
            if (this.els.leavingBanner) this.els.leavingBanner.hidden = true;
            this.hideSyncBanner();
            this.setConnectionState(navigator.onLine ? 'live' : 'offline', navigator.onLine ? 'Live Sync' : 'Offline');

            // Auto-open non-blocking QR side-dock on desktop (>= 1024px) when enabled; stay closed on mobile
            if (this.els.qrDock) {
                const isDesktop = typeof window !== 'undefined' && Number(window.innerWidth || 0) >= 1024;
                if (this.opts.autoOpenQrOnDesktop && isDesktop) {
                    this.openQrDock();
                } else {
                    this.closeQrDock();
                }
            }

            if (this.pollTimer) window.clearInterval(this.pollTimer);
            const self = this;
            this.pollTimer = window.setInterval(function () {
                if (!document.hidden && self.isRunning && navigator.onLine) {
                    self.fetchWhenFree();
                }
            }, this.opts.pollIntervalMs);

            this.renderFeed();
            this.fetchNow();
        }

        stop(options) {
            const opts = options || {};
            this.isRunning = false;
            this.isInitialLoading = false;
            if (this.pollTimer) {
                window.clearInterval(this.pollTimer);
                this.pollTimer = null;
            }
            if (this.debounceTimer) {
                window.clearTimeout(this.debounceTimer);
                this.debounceTimer = null;
            }
            if (this.inFlight) {
                try { this.inFlight.abort(); } catch (_) {}
                this.inFlight = null;
            }
            this.closeLightbox();
            this.closeManualModal();
            this.closeQrDock();
            if (!opts.keepVisible) {
                this.root.hidden = true;
            }
        }

        setEndedState(message) {
            this.stop({ keepVisible: true });
            if (this.els.sessionPill) this.els.sessionPill.classList.add('is-ended');
            if (this.els.sessionStatus) this.els.sessionStatus.textContent = 'Session Ended';
            if (this.els.leavingBanner) this.els.leavingBanner.hidden = true;
            this.setConnectionState('offline', 'Ended');
            if (message) this.showSyncBanner(message);
        }

        getSummaryStats() {
            return Object.assign({}, this.lastStats);
        }

        scheduleRefresh() {
            if (!this.isRunning) return;
            if (this.debounceTimer) return;
            const self = this;
            this.debounceTimer = window.setTimeout(function () {
                self.debounceTimer = null;
                if (self.isRunning) self.fetchWhenFree(true);
            }, 150);
        }

        /**
         * Background updates. Stopping a request that is still on its way would mean a busy server
         * never gets to answer, so wait for it, and stay away while the server asks for a pause.
         * With `again`, something changed on the server and one more request follows the current one.
         */
        fetchWhenFree(again) {
            if (Date.now() < this.pausedUntil) return;
            if (this.inFlight && Date.now() - this.fetchStartedAt < 15000) {
                if (again) this.fetchAgain = true;
                return;
            }
            this.fetchNow();
        }

        /** Seconds from Retry-After, or longer and longer pauses (8, 16, then 30 seconds). */
        pauseUpdates(retryAfter) {
            const seconds = Number(retryAfter) > 0
                ? Math.min(Number(retryAfter), 60)
                : Math.min(30, 4 * Math.pow(2, Math.max(1, this.consecutiveFailures)));
            this.pausedUntil = Date.now() + seconds * 1000;
        }

        buildFetchUrl() {
            if (!this.clockinsUrl) return '';
            if (this.role === 'teacher' && this.sessionId) {
                const sep = this.clockinsUrl.includes('?') ? '&' : '?';
                return this.clockinsUrl + sep + 'session_id=' + encodeURIComponent(this.sessionId);
            }
            return this.clockinsUrl;
        }

        async fetchNow() {
            if (!this.isRunning) return;
            if (!navigator.onLine) {
                this.setConnectionState('offline', 'Offline');
                this.showSyncBanner('Device is offline. Waiting for internet connection to sync attendance…');
                return;
            }

            const url = this.buildFetchUrl();
            if (!url) return;

            if (this.inFlight) {
                try { this.inFlight.abort(); } catch (_) {}
            }
            const controller = typeof AbortController === 'function' ? new AbortController() : null;
            this.inFlight = controller;
            this.fetchStartedAt = Date.now();
            this.fetchAgain = false;

            try {
                const res = await fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: controller ? controller.signal : undefined,
                });

                if (controller && controller.signal.aborted) return;

                if (res.status === 401 || res.status === 419) {
                    this.setConnectionState('offline', 'Session Expired');
                    this.showSyncBanner('Your login session expired. Refresh the page and sign in again.');
                    return;
                }
                if (res.status === 403 || res.status === 410) {
                    if (typeof this.opts.onSessionEnded === 'function') {
                        this.opts.onSessionEnded();
                    }
                    return;
                }
                if (!res.ok) {
                    const failure = new Error('Sync returned HTTP ' + res.status);
                    failure.busy = res.status === 429 || res.status === 503;
                    failure.retryAfter = res.headers?.get?.('Retry-After');
                    throw failure;
                }

                const payload = await res.json();
                this.consecutiveFailures = 0;
                this.pausedUntil = 0;
                this.hideSyncBanner();
                this.setConnectionState('live', 'Live Sync');
                this.applyPayload(payload);
            } catch (err) {
                if (err && err.name === 'AbortError') return;
                this.consecutiveFailures++;
                if (err?.busy || this.consecutiveFailures >= 2) this.pauseUpdates(err?.retryAfter);
                this.setConnectionState('reconnecting', 'Reconnecting…');
                if (this.consecutiveFailures >= 2) {
                    this.showSyncBanner('Temporary sync interruption. Retrying automatically in the background…');
                }
            } finally {
                if (this.inFlight === controller) {
                    this.inFlight = null;
                    if (this.fetchAgain && this.isRunning) this.scheduleRefresh();
                }
            }
        }

        applyPayload(payload) {
            if (!payload || !payload.stats) return;

            if (payload.session) {
                if (payload.session.started_at && this.els.startedAt) {
                    this.els.startedAt.textContent = payload.session.started_at;
                }
                if (payload.session.class_label && this.els.classLabel) {
                    this.els.classLabel.textContent = payload.session.class_label;
                }
                if (payload.session.subject_name && this.els.subjectLabel) {
                    this.els.subjectLabel.textContent = payload.session.subject_name + ' (' + payload.session.subject_code + ')';
                }
                if (payload.session.active === false && typeof this.opts.onSessionEnded === 'function') {
                    this.opts.onSessionEnded();
                }
            }

            const incoming = Array.isArray(payload.clockins) ? payload.clockins : [];
            const nextMap = new Map();
            const arrivals = [];

            for (let i = 0; i < incoming.length; i++) {
                const row = incoming[i];
                const sid = Number(row.id);
                if (!Number.isFinite(sid) || sid <= 0) continue;

                if (nextMap.has(sid)) continue;

                const normalized = {
                    id: sid,
                    attendance_id: row.attendance_id ? Number(row.attendance_id) : null,
                    name: String(row.name || 'Student'),
                    student_number: String(row.student_number || '—'),
                    status: String(row.status || 'Missing'),
                    raw_status: String(row.raw_status || row.status || 'Missing'),
                    can_release: row.can_release === true && typeof this.opts.onRelease === 'function',
                    released: row.released === true,
                    needs_check: row.needs_check === true, monitoring_status: String(row.monitoring_status || ''),
                    is_checked_in: Boolean(row.is_checked_in || ['Present', 'Late', 'Outside Area', 'Escaped'].includes(row.status)),
                    time: String(row.time || '—'),
                    checked_in_at: row.checked_in_at ? Number(row.checked_in_at) : 0,
                    last_verified: row.last_verified ? String(row.last_verified) : '',
                    verification_method: row.verification_method ? String(row.verification_method) : '',
                    verification_channel: row.verification_channel ? String(row.verification_channel) : '',
                    voucher_student_name: row.voucher_student_name ? String(row.voucher_student_name) : '',
                    distance: row.distance ? String(row.distance) : '',
                    outside_since: row.outside_since ? String(row.outside_since) : '',
                    escaped_at: row.escaped_at ? String(row.escaped_at) : '',
                    has_captured_selfie: Boolean(row.has_captured_selfie),
                    selfie_url: row.selfie_url ? String(row.selfie_url) : null,
                    photo_source: String(row.photo_source || 'initials'),
                };

                nextMap.set(sid, normalized);

                if (normalized.is_checked_in && ['Present', 'Late'].includes(normalized.raw_status)) {
                    const arrivalKey = sid + ':' + normalized.raw_status;
                    if (this.initialSyncCompleted && !this.seenCheckedInKeys.has(arrivalKey)) {
                        arrivals.push(normalized);
                        this.newArrivalIds.add(sid);
                    }
                    this.seenCheckedInKeys.add(arrivalKey);
                }
            }

            this.studentsById = nextMap;
            if (this.els.releaseBtn) {
                this.els.releaseBtn.hidden = !Array.from(nextMap.values()).some((student) => student.can_release);
            }
            this.updateLeavingBanner(Array.from(nextMap.values()));
            this.initialSyncCompleted = true;
            this.isInitialLoading = false;

            this.updateStats(payload.stats);
            // A poll must not replace the row while the teacher is using its actions.
            if (!this.root.querySelector('.lam-dropdown-menu.show')) this.renderFeed();
            if (this.els.manualModal && !this.els.manualModal.hidden) {
                this.renderManualList();
            }

            if (arrivals.length > 0 && typeof this.opts.onNewCheckIn === 'function') {
                arrivals.forEach((st) => this.opts.onNewCheckIn(st));
            }
            if (typeof this.opts.onDataLoaded === 'function') {
                this.opts.onDataLoaded(payload, Array.from(nextMap.values()));
            }

            if (this.newArrivalIds.size > 0) {
                const self = this;
                window.setTimeout(function () {
                    self.newArrivalIds.clear();
                }, 2600);
            }
        }

        /** Asks about a dismissal when at least half of the watched students are outside at the same time. */
        updateLeavingBanner(students) {
            const banner = this.els.leavingBanner;
            if (!banner) return;
            const watched = students.filter((student) => student.can_release);
            const outside = watched.filter((student) => student.status === 'Outside Area').length;
            const leaving = outside >= 2 && outside * 2 >= watched.length;
            if (!leaving) this.leavingHidden = false;
            const show = leaving && !this.leavingHidden;
            if (show) {
                const text = outside + ' students are outside the room. Did you dismiss the class? Release it to keep their attendance. If they are still inside, set the room location again.';
                if (this.els.leavingText && this.els.leavingText.textContent !== text) this.els.leavingText.textContent = text;
                if (banner.hidden && typeof this.opts.onClassLeaving === 'function') this.opts.onClassLeaving(outside);
            }
            banner.hidden = !show;
        }

        updateStats(stats) {
            const total = Number(stats.total_students || 0);
            const present = Number(stats.present || 0);
            const late = Number(stats.late || 0);
            const outside = Number(stats.outside_area || 0);
            const escaped = Number(stats.escaped || 0);
            const clockedIn = stats.clocked_in !== undefined ? Number(stats.clocked_in) : (present + late + outside + escaped);
            const absentTotal = Number(stats.absent !== undefined ? stats.absent : Math.max(0, total - clockedIn));

            const allStudents = Array.from(this.studentsById.values());
            const explicitAbsent = allStudents.filter(function (s) { return s.status === 'Absent'; }).length;
            const pendingUnmarked = allStudents.length > 0
                ? allStudents.filter(function (s) { return !s.is_checked_in && s.status !== 'Absent'; }).length
                : absentTotal;

            const pct = total > 0 ? Math.min(100, Math.round((clockedIn / total) * 100)) : 0;
            const presentPct = total > 0 ? Math.min(100, Math.round((present / total) * 100)) : 0;
            const latePct = total > 0 ? Math.min(100 - presentPct, Math.round((late / total) * 100)) : 0;
            const alertsCount = outside + escaped + Number(stats.needs_check || 0);

            this.lastStats = {
                total: total,
                checkedIn: clockedIn,
                present: present,
                late: late,
                absent: absentTotal,
                explicitAbsent: explicitAbsent,
                outside: outside,
                escaped: escaped,
                unmarked: pendingUnmarked,
            };

            if (this.els.presentCount) this.els.presentCount.textContent = String(clockedIn);
            if (this.els.totalCount) this.els.totalCount.textContent = String(total);
            if (this.els.kpiPresent) this.els.kpiPresent.textContent = String(present);
            if (this.els.kpiLate) this.els.kpiLate.textContent = String(late);
            if (this.els.kpiAbsent) this.els.kpiAbsent.textContent = String(absentTotal);
            if (this.els.kpiAbsentSub) {
                if (explicitAbsent > 0 && pendingUnmarked > 0) {
                    this.els.kpiAbsentSub.textContent = explicitAbsent + ' marked · ' + pendingUnmarked + ' pending';
                } else if (explicitAbsent > 0) {
                    this.els.kpiAbsentSub.textContent = 'Marked absent';
                } else {
                    this.els.kpiAbsentSub.textContent = 'Not checked in';
                }
            }
            if (this.els.progressPct) this.els.progressPct.textContent = pct + '%';
            if (this.els.barPresent) this.els.barPresent.style.width = presentPct + '%';
            if (this.els.barLate) this.els.barLate.style.width = latePct + '%';

            const countMap = {
                checked_in: clockedIn,
                present: present,
                late: late,
                absent: absentTotal,
                alerts: alertsCount,
                unmarked: pendingUnmarked,
                all: total,
            };
            this.root.querySelectorAll('[data-lam-count]').forEach(function (el) {
                const key = el.dataset.lamCount;
                if (key in countMap) el.textContent = String(countMap[key]);
            });
            if (this.els.alertsTab) {
                this.els.alertsTab.hidden = alertsCount <= 0 && this.activeFilter !== 'alerts';
            }
        }

        getFilteredStudents() {
            const all = Array.from(this.studentsById.values());
            let list = all;

            if (this.activeFilter === 'checked_in') {
                list = all.filter(function (s) { return s.is_checked_in; });
            } else if (this.activeFilter === 'present') {
                list = all.filter(function (s) { return s.status === 'Present'; });
            } else if (this.activeFilter === 'late') {
                list = all.filter(function (s) { return s.status === 'Late'; });
            } else if (this.activeFilter === 'absent') {
                list = all.filter(function (s) { return !s.is_checked_in; });
            } else if (this.activeFilter === 'alerts') {
                list = all.filter(function (s) { return s.status === 'Outside Area' || s.status === 'Escaped' || s.needs_check; });
            } else if (this.activeFilter === 'unmarked') {
                list = all.filter(function (s) { return !s.is_checked_in && s.status !== 'Absent'; });
            }

            if (this.searchQuery) {
                const q = this.searchQuery;
                list = list.filter(function (s) {
                    return s.name.toLowerCase().includes(q)
                        || s.student_number.toLowerCase().includes(q)
                        || s.status.toLowerCase().includes(q);
                });
            }

            return list.slice().sort(function (a, b) {
                if (a.is_checked_in !== b.is_checked_in) return a.is_checked_in ? -1 : 1;
                if (a.is_checked_in && b.is_checked_in) {
                    if (a.checked_in_at !== b.checked_in_at) {
                        return b.checked_in_at - a.checked_in_at;
                    }
                    if ((a.attendance_id || 0) !== (b.attendance_id || 0)) {
                        return (b.attendance_id || 0) - (a.attendance_id || 0);
                    }
                } else {
                    const aExplicit = a.status === 'Absent' ? 0 : 1;
                    const bExplicit = b.status === 'Absent' ? 0 : 1;
                    if (aExplicit !== bExplicit) return aExplicit - bExplicit;
                }
                return a.name.localeCompare(b.name);
            });
        }

        renderFeed() {
            if (!this.els.feed) return;
            if (this.isInitialLoading && !this.initialSyncCompleted) {
                this.els.feed.setAttribute('aria-busy', 'true');
                this.els.feed.innerHTML =
                    '<div class="lam-empty">'
                    + '<div class="lam-loading-spinner" role="status" aria-label="Loading live attendance"></div>'
                    + '<h2 class="lam-empty-title">Starting Live Monitor…</h2>'
                    + '<p class="lam-empty-sub">Synchronizing the class student list and real-time student check-ins.</p>'
                    + '</div>';
                return;
            }
            this.els.feed.setAttribute('aria-busy', 'false');
            const list = this.getFilteredStudents();

            if (list.length === 0) {
                const isWaitingEmpty = this.activeFilter === 'checked_in' && !this.searchQuery;
                const title = this.searchQuery
                    ? 'No Matching Students'
                    : (isWaitingEmpty ? 'Waiting for Students' : 'No Students in This Filter');
                const sub = this.searchQuery
                    ? 'Try searching by another full name or Student ID.'
                    : (isWaitingEmpty
                        ? (this.isQrDockOpen
                            ? 'Students scanning the Live QR panel on the right will appear here automatically with their verified check-in.'
                            : 'Students appear here automatically as soon as they scan the QR code or enter the class attendance code.')
                        : 'Switch filter tabs above to inspect other students in this session.');

                const secondaryAction = (isWaitingEmpty && !this.isQrDockOpen)
                    ? '<button type="button" class="lam-btn mt-1" data-lam-action="show-qr"><i class="bi bi-qr-code" aria-hidden="true"></i><span>Show QR Code</span></button>'
                    : '';

                const readinessRow = isWaitingEmpty
                    ? '<div class="lam-empty-checks">'
                        + '<span><i class="bi bi-broadcast" aria-hidden="true"></i>Real-time sync active</span>'
                        + '<span><i class="bi bi-shield-check" aria-hidden="true"></i>Duplicate prevention on</span>'
                        + '<span><i class="bi bi-camera-fill" aria-hidden="true"></i>Verified selfies enabled</span>'
                        + '</div>'
                    : '';

                this.els.feed.innerHTML =
                    '<div class="lam-empty">'
                    + '<div class="lam-empty-radar" aria-hidden="true"><div class="lam-empty-icon"><i class="bi ' + (this.searchQuery ? 'bi-search' : 'bi-qr-code-scan') + '"></i></div></div>'
                    + '<h2 class="lam-empty-title">' + escapeHtml(title) + '</h2>'
                    + '<p class="lam-empty-sub">' + escapeHtml(sub) + '</p>'
                    + secondaryAction
                    + readinessRow
                    + '</div>';
                return;
            }

            const html = list.map((student) => this.renderStudentRow(student)).join('');
            this.els.feed.innerHTML = html;

            this.els.feed.querySelectorAll('img.lam-selfie-img').forEach(function (img) {
                img.addEventListener('error', function () {
                    const btn = img.closest('.lam-selfie-btn');
                    if (!btn) return;
                    const initials = btn.dataset.fallbackInitials || 'ST';
                    btn.classList.add('is-static');
                    btn.removeAttribute('data-lam-selfie-preview');
                    btn.innerHTML = '<span class="lam-selfie-fallback">' + escapeHtml(initials) + '</span>';
                }, { once: true });
            });
        }

        renderStudentRow(student) {
            const meta = statusMeta(student.status);
            const initials = getInitials(student.name);
            const isNew = this.newArrivalIds.has(student.id);
            const safeName = escapeHtml(student.name);
            const safeId = escapeHtml(student.student_number);
            const safeTime = escapeHtml(student.is_checked_in ? student.time : '—');
            const verifyText = escapeHtml(methodLabel(student));
            const hasPhoto = Boolean(student.selfie_url);

            const avatarInner = hasPhoto
                ? '<img src="' + escapeHtml(student.selfie_url) + '" alt="' + safeName + ' selfie" class="lam-selfie-img" loading="lazy">'
                    + (student.has_captured_selfie
                        ? '<span class="lam-selfie-badge" title="Verified check-in selfie"><i class="bi bi-camera-fill" aria-hidden="true"></i></span>'
                        : '')
                : '<span class="lam-selfie-fallback" aria-hidden="true">' + escapeHtml(initials) + '</span>';

            const verifyPill = hasPhoto && student.has_captured_selfie
                ? '<button type="button" class="lam-verify-pill is-clickable is-selfie" data-lam-selfie-preview="' + student.id + '" title="View verified check-in selfie">'
                    + '<i class="bi bi-camera-fill" aria-hidden="true"></i>'
                    + '<span>' + verifyText + '</span>'
                    + '</button>'
                : '<span class="lam-verify-pill ' + meta.cls + '">' + verifyText + '</span>';

            const releaseItem = student.can_release
                ? '<li><button type="button" class="dropdown-item lam-dd-item is-present" data-lam-action="release-student" data-student-id="' + student.id + '"><i class="bi bi-door-open me-2" aria-hidden="true"></i>Allow to Leave</button></li>'
                : '';
            const overrideMenu = this.canOverride
                ? '<div class="lam-row-actions dropdown dropup">'
                    + '<button type="button" class="lam-action-btn" data-bs-toggle="dropdown" aria-label="Change attendance status for ' + safeName + '">'
                    + '<i class="bi bi-three-dots-vertical" aria-hidden="true"></i>'
                    + '</button>'
                    + '<ul class="dropdown-menu dropdown-menu-end lam-dropdown-menu">'
                    + releaseItem
                    + '<li><a class="dropdown-item lam-dd-item is-present" href="#" data-lam-override="Present" data-student-id="' + student.id + '"><i class="bi bi-check-circle me-2" aria-hidden="true"></i>Mark Present</a></li>'
                    + '<li><a class="dropdown-item lam-dd-item is-late" href="#" data-lam-override="Late" data-student-id="' + student.id + '"><i class="bi bi-clock me-2" aria-hidden="true"></i>Mark Late</a></li>'
                    + '<li><a class="dropdown-item lam-dd-item is-absent" href="#" data-lam-override="Absent" data-student-id="' + student.id + '"><i class="bi bi-x-circle me-2" aria-hidden="true"></i>Mark Absent</a></li>'
                    + '<li><a class="dropdown-item lam-dd-item is-escaped" href="#" data-lam-override="Escaped" data-student-id="' + student.id + '"><i class="bi bi-person-x me-2" aria-hidden="true"></i>Mark Escaped</a></li>'
                    + '</ul>'
                    + '</div>'
                : '';

            const newBadge = isNew ? '<span class="lam-new-pill">New</span>' : '';
            const checkBadge = student.needs_check
                ? '<span class="lam-new-pill is-check" title="The phone cannot confirm this student is in class. Please look, then mark their status.">Check Student</span>'
                : '';

            return '<article class="lam-student-row ' + meta.cls + (isNew ? ' is-new-arrival' : '') + (this.canOverride ? ' has-actions' : '') + '" data-lam-student-id="' + student.id + '">'
                + '<div class="lam-row-identity">'
                + '<button type="button" class="lam-selfie-btn lam-row-avatar ' + meta.cls + (hasPhoto ? '' : ' is-static') + '" '
                + (hasPhoto ? 'data-lam-selfie-preview="' + student.id + '" aria-label="View full selfie of ' + safeName + '"' : 'aria-label="' + safeName + '"')
                + ' data-fallback-initials="' + escapeHtml(initials) + '">'
                + avatarInner
                + '</button>'
                + '<div class="lam-row-name-wrap">'
                + '<span class="lam-student-name">' + safeName + '</span>'
                + newBadge
                + checkBadge
                + '</div>'
                + '</div>'
                + '<div class="lam-row-id lam-mono">ID: ' + safeId + '</div>'
                + '<div class="lam-row-time lam-mono">' + safeTime + '</div>'
                + '<div class="lam-row-verify">' + verifyPill + '</div>'
                + '<div class="lam-row-status">'
                + '<span class="lam-status-badge ' + meta.cls + '">' + escapeHtml(meta.label) + '</span>'
                + '</div>'
                + overrideMenu
                + '</article>';
        }

        renderStudentCard(student) {
            return this.renderStudentRow(student);
        }
    }

    LiveAttendanceMonitor._helpers = {
        escapeHtml: escapeHtml,
        getInitials: getInitials,
        methodLabel: methodLabel,
        statusMeta: statusMeta,
    };

    if (typeof global !== 'undefined') {
        global.LiveAttendanceMonitor = LiveAttendanceMonitor;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = LiveAttendanceMonitor;
    }
})(typeof window !== 'undefined' ? window : globalThis);
