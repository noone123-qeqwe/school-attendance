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
        if (student.verification_channel === 'peer_biometric') {
            return 'Peer Biometric' + (student.voucher_student_name ? ' · ' + student.voucher_student_name : '');
        }
        const method = String(student.verification_method || '').toLowerCase();
        if (method.includes('face')) return 'Face Selfie Verified';
        if (method === 'manual_override' || method === 'manual') return 'Manual Check-In';
        if (student.has_captured_selfie) return 'Selfie Verified';
        if (method === 'qr') return 'QR & Device Verified';
        return student.is_checked_in ? 'Verified Check-In' : 'Awaiting Check-In';
    }

    function statusMeta(status) {
        switch (status) {
            case 'Present':
                return { cls: 'is-present', icon: 'bi-check-circle-fill', label: 'Present' };
            case 'Late':
                return { cls: 'is-late', icon: 'bi-clock-fill', label: 'Late' };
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
            this.studentsById = new Map();
            this.seenCheckedInKeys = new Set();
            this.newArrivalIds = new Set();
            this.initialSyncCompleted = false;
            this.isInitialLoading = false;
            this.isQrDockOpen = false;
            this.lastStats = { total: 0, checkedIn: 0, present: 0, late: 0, outside: 0, escaped: 0, unmarked: 0 };
            this.consecutiveFailures = 0;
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
                classLabel: rootEl.querySelector('[data-lam-class-label]'),
                subjectLabel: rootEl.querySelector('[data-lam-subject-label]'),
                startedAt: rootEl.querySelector('[data-lam-started-at]'),
                remaining: rootEl.querySelector('[data-lam-remaining]'),
                presentCount: rootEl.querySelector('[data-lam-present-count]'),
                totalCount: rootEl.querySelector('[data-lam-total-count]'),
                kpiPresent: rootEl.querySelector('[data-lam-kpi-present]'),
                kpiLate: rootEl.querySelector('[data-lam-kpi-late]'),
                progressPct: rootEl.querySelector('[data-lam-progress-pct]'),
                barPresent: rootEl.querySelector('[data-lam-bar-present]'),
                barLate: rootEl.querySelector('[data-lam-bar-late]'),
                connPill: rootEl.querySelector('[data-lam-conn-pill]'),
                connText: rootEl.querySelector('[data-lam-conn-text]'),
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
                    }
                    if (action === 'projector' && typeof self.opts.onProjector === 'function') self.opts.onProjector();
                    if (action === 'extend' && typeof self.opts.onExtend === 'function') self.opts.onExtend();
                    if (action === 'end-session' && typeof self.opts.onEndSession === 'function') self.opts.onEndSession();
                    if (action === 'retry-sync') self.fetchNow();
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
                        self.opts.onOverrideStatus(sid, status, e);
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

            if (this.els.search) {
                this.els.search.addEventListener('input', function () {
                    self.searchQuery = String(self.els.search.value || '').trim().toLowerCase();
                    self.renderFeed();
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

        setFilter(filter) {
            this.activeFilter = filter || 'checked_in';
            this.root.querySelectorAll('[data-lam-filter]').forEach(function (btn) {
                const active = btn.dataset.lamFilter === filter;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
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
            this.lastStats = { total: 0, checkedIn: 0, present: 0, late: 0, outside: 0, escaped: 0, unmarked: 0 };
            this.consecutiveFailures = 0;
            this.isRunning = true;
            this.root.hidden = false;
            if (this.els.sessionPill) this.els.sessionPill.classList.remove('is-ended');
            if (this.els.sessionStatus) this.els.sessionStatus.textContent = 'Session Active';
            this.hideSyncBanner();
            this.setConnectionState(navigator.onLine ? 'live' : 'offline', navigator.onLine ? 'Live Sync' : 'Offline');

            // Auto-open non-blocking QR side-dock on desktop (>= 1024px); stay closed on mobile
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
                    self.fetchNow();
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
            this.closeQrDock();
            if (!opts.keepVisible) {
                this.root.hidden = true;
            }
        }

        setEndedState(message) {
            this.stop({ keepVisible: true });
            if (this.els.sessionPill) this.els.sessionPill.classList.add('is-ended');
            if (this.els.sessionStatus) this.els.sessionStatus.textContent = 'Session Ended';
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
                if (self.isRunning) self.fetchNow();
            }, 150);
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
                    throw new Error('Sync returned HTTP ' + res.status);
                }

                const payload = await res.json();
                this.consecutiveFailures = 0;
                this.hideSyncBanner();
                this.setConnectionState('live', 'Live Sync');
                this.applyPayload(payload);
            } catch (err) {
                if (err && err.name === 'AbortError') return;
                this.consecutiveFailures++;
                this.setConnectionState('reconnecting', 'Reconnecting…');
                if (this.consecutiveFailures >= 2) {
                    this.showSyncBanner('Temporary sync interruption. Retrying automatically in the background…');
                }
            } finally {
                if (this.inFlight === controller) this.inFlight = null;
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
            this.initialSyncCompleted = true;
            this.isInitialLoading = false;

            this.updateStats(payload.stats);
            this.renderFeed();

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

        updateStats(stats) {
            const total = Number(stats.total_students || 0);
            const present = Number(stats.present || 0);
            const late = Number(stats.late || 0);
            const outside = Number(stats.outside_area || 0);
            const escaped = Number(stats.escaped || 0);
            const clockedIn = stats.clocked_in !== undefined ? Number(stats.clocked_in) : (present + late + outside + escaped);
            const unmarked = Number(stats.absent !== undefined ? stats.absent : Math.max(0, total - clockedIn));
            const pct = total > 0 ? Math.min(100, Math.round((clockedIn / total) * 100)) : 0;
            const presentPct = total > 0 ? Math.min(100, Math.round((present / total) * 100)) : 0;
            const latePct = total > 0 ? Math.min(100 - presentPct, Math.round((late / total) * 100)) : 0;
            const alertsCount = outside + escaped;

            this.lastStats = {
                total: total,
                checkedIn: clockedIn,
                present: present,
                late: late,
                outside: outside,
                escaped: escaped,
                unmarked: unmarked,
            };

            if (this.els.presentCount) this.els.presentCount.textContent = String(clockedIn);
            if (this.els.totalCount) this.els.totalCount.textContent = String(total);
            if (this.els.kpiPresent) this.els.kpiPresent.textContent = String(present);
            if (this.els.kpiLate) this.els.kpiLate.textContent = String(late);
            if (this.els.progressPct) this.els.progressPct.textContent = pct + '%';
            if (this.els.barPresent) this.els.barPresent.style.width = presentPct + '%';
            if (this.els.barLate) this.els.barLate.style.width = latePct + '%';

            const countMap = {
                checked_in: clockedIn,
                present: present,
                late: late,
                alerts: alertsCount,
                unmarked: unmarked,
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
            } else if (this.activeFilter === 'alerts') {
                list = all.filter(function (s) { return s.status === 'Outside Area' || s.status === 'Escaped'; });
            } else if (this.activeFilter === 'unmarked') {
                list = all.filter(function (s) { return !s.is_checked_in; });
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
                    + '<p class="lam-empty-sub">Synchronizing enrolled class roster and real-time student check-ins.</p>'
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
                            ? 'Students scanning the Live QR panel on the right will appear here automatically with their verified selfie.'
                            : 'Students appear here automatically with their verified selfie as soon as they scan the QR code or enter the class code.')
                        : 'Switch filter tabs above to inspect other students in this session.');

                const secondaryAction = (isWaitingEmpty && !this.isQrDockOpen)
                    ? '<button type="button" class="lam-btn mt-1" data-lam-action="show-qr"><i class="bi bi-qr-code" aria-hidden="true"></i><span>Open QR Panel</span></button>'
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

            const html = list.map((student) => this.renderStudentCard(student)).join('');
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

        renderStudentCard(student) {
            const meta = statusMeta(student.status);
            const initials = getInitials(student.name);
            const isNew = this.newArrivalIds.has(student.id);
            const safeName = escapeHtml(student.name);
            const safeId = escapeHtml(student.student_number);
            const safeTime = escapeHtml(student.time);
            const methodText = escapeHtml(methodLabel(student));
            const hasPhoto = Boolean(student.selfie_url);

            const photoInner = hasPhoto
                ? '<img src="' + escapeHtml(student.selfie_url) + '" alt="' + safeName + ' selfie" class="lam-selfie-img" loading="lazy">'
                    + (student.has_captured_selfie
                        ? '<span class="lam-selfie-badge" title="Verified check-in selfie"><i class="bi bi-camera-fill" aria-hidden="true"></i></span>'
                        : '')
                : '<span class="lam-selfie-fallback" aria-hidden="true">' + escapeHtml(initials) + '</span>';

            const subMetaBits = [];
            if (isNew) {
                subMetaBits.push('<span class="lam-new-pill">Just arrived</span>');
            }
            subMetaBits.push('<span class="lam-method-chip ' + (student.has_captured_selfie ? 'is-selfie' : '') + '">' + methodText + '</span>');
            if (student.distance && student.is_checked_in) {
                subMetaBits.push('<span class="lam-mono"><i class="bi bi-geo-alt-fill me-1" aria-hidden="true"></i>' + escapeHtml(student.distance) + '</span>');
            }
            if (student.status === 'Outside Area' && student.outside_since) {
                subMetaBits.push('<span>Outside since ' + escapeHtml(student.outside_since) + '</span>');
            } else if (student.status === 'Escaped' && student.escaped_at) {
                subMetaBits.push('<span>Left at ' + escapeHtml(student.escaped_at) + '</span>');
            }

            const timeLabel = student.is_checked_in
                ? 'Checked in: ' + safeTime
                : 'Not yet checked in';

            const overrideMenu = this.canOverride
                ? '<div class="dropdown">'
                    + '<button type="button" class="lam-action-btn" data-bs-toggle="dropdown" aria-label="Change attendance status for ' + safeName + '">'
                    + '<i class="bi bi-three-dots-vertical" aria-hidden="true"></i>'
                    + '</button>'
                    + '<ul class="dropdown-menu dropdown-menu-end shadow-sm" style="background: #1a1014; border: 1px solid rgba(216,190,196,0.24); font-size: 0.84rem; padding: 6px; border-radius: 12px;">'
                    + '<li><a class="dropdown-item fw-semibold text-success" href="#" data-lam-override="Present" data-student-id="' + student.id + '" style="border-radius: 8px; padding: 6px 12px;"><i class="bi bi-check-circle me-2"></i>Mark Present</a></li>'
                    + '<li><a class="dropdown-item fw-semibold text-warning" href="#" data-lam-override="Late" data-student-id="' + student.id + '" style="border-radius: 8px; padding: 6px 12px;"><i class="bi bi-clock me-2"></i>Mark Late</a></li>'
                    + '<li><a class="dropdown-item fw-semibold" href="#" data-lam-override="Escaped" data-student-id="' + student.id + '" style="border-radius: 8px; padding: 6px 12px; color: #f87171;"><i class="bi bi-person-x me-2"></i>Mark Escaped</a></li>'
                    + '<li><a class="dropdown-item fw-semibold text-danger" href="#" data-lam-override="Absent" data-student-id="' + student.id + '" style="border-radius: 8px; padding: 6px 12px;"><i class="bi bi-x-circle me-2"></i>Mark Absent</a></li>'
                    + '</ul>'
                    + '</div>'
                : '';

            return '<article class="lam-student-card ' + meta.cls + (isNew ? ' is-new-arrival' : '') + '" data-lam-student-id="' + student.id + '">'
                + '<button type="button" class="lam-selfie-btn' + (hasPhoto ? '' : ' is-static') + '" '
                + (hasPhoto ? 'data-lam-selfie-preview="' + student.id + '" aria-label="View full selfie of ' + safeName + '"' : 'aria-label="' + safeName + '"')
                + ' data-fallback-initials="' + escapeHtml(initials) + '">'
                + photoInner
                + '</button>'
                + '<div class="lam-student-body">'
                + '<div class="lam-student-top-row">'
                + '<div class="lam-student-name">' + safeName + '</div>'
                + '<div class="lam-student-top-actions">'
                + '<span class="lam-status-badge ' + meta.cls + '"><i class="bi ' + meta.icon + '" aria-hidden="true"></i>' + escapeHtml(meta.label) + '</span>'
                + overrideMenu
                + '</div>'
                + '</div>'
                + '<div class="lam-student-mid-row">'
                + '<span class="lam-student-id lam-mono">Student ID: ' + safeId + '</span>'
                + '<span class="lam-checkin-time lam-mono">' + timeLabel + '</span>'
                + '</div>'
                + '<div class="lam-student-submeta">' + subMetaBits.join('') + '</div>'
                + '</div>'
                + '</article>';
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
