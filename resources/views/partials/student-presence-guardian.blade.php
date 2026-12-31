{{-- Student Presence Guardian: Continuous In-Classroom Presence Verification --}}
@auth
@if(auth()->user()->isStudent() || auth()->user()->hasRole('student'))
<div id="studentPresenceGuardian" class="presence-guardian-float" style="display: none;">
    <div id="presenceCard" style="background: var(--sf-surface, #180C10); border: 1px solid var(--sf-border-accent, rgba(216, 190, 196, 0.30)); border-radius: 14px; padding: 12px 14px; box-shadow: var(--sf-shadow-modal, 0 16px 36px rgba(0, 0, 0, 0.55)); color: var(--sf-text, #F3F0EC);">
        <div class="d-flex align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2" style="min-width: 0;">
                <span id="presencePulseDot" style="width: 10px; height: 10px; border-radius: 50%; background: #4ade80; display: inline-block; box-shadow: 0 0 10px #4ade80; flex-shrink: 0; animation: presencePulse 2s infinite;"></span>
                <div style="min-width: 0;">
                    <div class="d-flex align-items-center flex-wrap" style="gap: 2px 8px;">
                        <span id="presenceTitle" style="font-size: 0.82rem; font-weight: 800; letter-spacing: 0.3px; line-height: 1.3; color: var(--sf-text, #F8F4F5);">Classroom Presence Active</span>
                        <span id="presenceSubjectBadge" class="badge" style="background: rgba(207,164,111,0.2); color: #e2bd89; font-size: 0.75rem; border: 1px solid rgba(207,164,111,0.3); font-weight: 700;">Class</span>
                    </div>
                    <div id="presenceSubtitle" style="font-size: 0.75rem; color: var(--sf-text-secondary, #B8AAAE); margin-top: 1px;">Verifying physical attendance...</div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                <button type="button" id="presencePingBtn" onclick="window.studentPresenceGuardian && window.studentPresenceGuardian.pingNow(true)" class="btn btn-sm presence-action-btn" style="background: rgba(207,164,111,0.15); color: var(--sf-text, #F8F4F5); border: 1px solid rgba(207,164,111,0.3); border-radius: 12px; min-width: 44px; min-height: 44px; padding: 0; display: inline-flex; align-items: center; justify-content: center; font-size: 0.85rem; font-weight: 700;" title="Refresh Presence Fix" aria-label="Refresh presence location">
                    <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
                </button>
                <button type="button" id="presenceToggleBtn" onclick="window.studentPresenceGuardian && window.studentPresenceGuardian.toggleCollapse()" class="btn btn-sm presence-action-btn" style="background: rgba(255,255,255,0.04); color: var(--sf-text-soft, #DCD0D3); border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; min-width: 44px; min-height: 44px; padding: 0; display: inline-flex; align-items: center; justify-content: center; font-size: 0.85rem;" aria-label="Toggle presence details" aria-expanded="false" aria-controls="presenceDetails">
                    <i id="presenceToggleIcon" class="bi bi-chevron-down" aria-hidden="true"></i>
                </button>
                <button type="button" id="presenceCloseBtn" onclick="window.studentPresenceGuardian && window.studentPresenceGuardian.close()" class="btn btn-sm presence-action-btn" style="background: rgba(255,255,255,0.04); color: var(--sf-text-soft, #DCD0D3); border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; min-width: 44px; min-height: 44px; padding: 0; display: inline-flex; align-items: center; justify-content: center; font-size: 0.85rem;" title="Close" aria-label="Close">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        {{-- Collapsible Details Section --}}
        <div id="presenceDetails" style="display: none; margin-top: 10px; padding-top: 10px; border-top: 1px solid rgba(207, 164, 111, 0.15); font-size: 0.75rem; color: #b39b82;">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span>Allowed Radius:</span>
                <span id="presenceRadiusVal" style="color: #f3e7cd; font-weight: 700;">{{ \App\Services\LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS }}m</span>
            </div>
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span>Current Distance:</span>
                <span id="presenceDistanceVal" style="color: #f3e7cd; font-weight: 700;">Inside</span>
            </div>
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span>Last Verified:</span>
                <span id="presenceLastCheckedVal" style="color: #f3e7cd; font-weight: 700;">Just now</span>
            </div>
            <div id="presenceGraceContainer" style="display: none; margin-top: 8px; background: rgba(245, 158, 11, 0.15); border: 1px solid rgba(245, 158, 11, 0.4); border-radius: 10px; padding: 8px 10px; color: #fbbf24;">
                <div class="d-flex align-items-center gap-1 fw-bold mb-1">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <span>Grace Period Active</span>
                </div>
                <div style="font-size: 0.75rem; color: #fde68a;">
                    Return to classroom within: <strong id="presenceGraceCountdown" style="font-size: 0.8rem; font-family: monospace; color: #fff;">05:00</strong> to prevent attendance from being marked as <strong>ESCAPED</strong>.
                </div>
            </div>
            <div id="presenceEscapedBanner" style="display: none; margin-top: 8px; background: rgba(239, 68, 68, 0.18); border: 1px solid rgba(239, 68, 68, 0.5); border-radius: 10px; padding: 8px 10px; color: #fca5a5;">
                <div class="d-flex align-items-center gap-1 fw-bold mb-1" style="color: #f87171;">
                    <i class="bi bi-person-x-fill"></i>
                    <span>Status Changed: ESCAPED</span>
                </div>
                <div style="font-size: 0.75rem;">
                    You remained outside the allowed attendance area. Your attendance has been finalized as Escaped. Please see your teacher.
                </div>
            </div>
        </div>
    </div>
</div>

<script @cspNonce>
(function() {
    'use strict';

    class StudentPresenceGuardian {
        constructor() {
            this.container = document.getElementById('studentPresenceGuardian');
            this.card = document.getElementById('presenceCard');
            this.pulseDot = document.getElementById('presencePulseDot');
            this.titleEl = document.getElementById('presenceTitle');
            this.subTitleEl = document.getElementById('presenceSubtitle');
            this.badgeEl = document.getElementById('presenceSubjectBadge');
            this.radiusVal = document.getElementById('presenceRadiusVal');
            this.distanceVal = document.getElementById('presenceDistanceVal');
            this.lastCheckedVal = document.getElementById('presenceLastCheckedVal');
            this.detailsEl = document.getElementById('presenceDetails');
            this.graceContainer = document.getElementById('presenceGraceContainer');
            this.graceCountdownEl = document.getElementById('presenceGraceCountdown');
            this.escapedBanner = document.getElementById('presenceEscapedBanner');
            this.toggleIcon = document.getElementById('presenceToggleIcon');
            this.pingBtn = document.getElementById('presencePingBtn');

            this.activeSession = null;
            this.timer = null;
            this.countdownTimer = null;
            this.remainingGraceSeconds = 0;
            this.isChecking = false;
            this.isCollapsed = true;
            this.noneCacheKey = 'sf_presence_none_until';
            this.closedKey = 'sf_presence_closed';

            this.init();
        }

        init() {
            // Defer initial presence check so page navigation & first paint never wait on a background poll.
            setTimeout(() => {
                if (!document.hidden) {
                    this.syncActiveSession(false);
                }
                // In the app, start before the student locks the phone again.
            }, typeof window.AndroidDeviceBridge?.startClassLocation === 'function' ? 0 : 1200);

            // Set up lifecycle listeners (app reopen, visibility change, online) with cooldown
            this.lastPingAt = 0;
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    if (this.activeSession) {
                        this.syncAppCheck();
                        if (!this.shouldRunGpsHeartbeats(this.activeSession)) {
                            if (this.activeSession.monitoring_status === 'disabled' && Date.now() - this.lastPingAt >= 15000) {
                                this.lastPingAt = Date.now();
                                this.syncActiveSession(true);
                            }
                        } else if (Date.now() - this.lastPingAt >= 15000) {
                            this.pingNow(false);
                        }
                    } else {
                        this.syncActiveSession(false);
                    }
                }
                this.syncLiveDistance();
            });

            window.addEventListener('online', () => {
                if (this.activeSession && !document.hidden) {
                    if (!this.shouldRunGpsHeartbeats(this.activeSession)) {
                        if (this.activeSession.monitoring_status === 'disabled') {
                            this.syncActiveSession(true);
                        }
                    } else {
                        this.pingNow(false);
                    }
                }
            });
        }

        async syncActiveSession(force = false) {
            if (!force && document.hidden) return;
            if (!force) {
                try {
                    const skipUntil = Number(sessionStorage.getItem(this.noneCacheKey) || 0);
                    if (skipUntil > Date.now()) {
                        if (!this.resyncTimer) {
                            this.resyncTimer = setTimeout(() => {
                                this.resyncTimer = null;
                                this.syncActiveSession(false);
                            }, Math.max(1000, skipUntil - Date.now() + 250));
                        }
                        return;
                    }
                } catch (e) {}
            } else {
                if (this.resyncTimer) { clearTimeout(this.resyncTimer); this.resyncTimer = null; }
                try { sessionStorage.removeItem(this.noneCacheKey); } catch (e) {}
            }

            try {
                const res = await fetch('{{ route("student.presence.active") }}', {
                    headers: { 'Accept': 'application/json' }
                });
                if (!res.ok) return;

                const data = await res.json();
                if (data && data.has_active_session) {
                    try { sessionStorage.removeItem(this.noneCacheKey); } catch (e) {}
                    this.startMonitoring(data);
                } else {
                    try { sessionStorage.setItem(this.noneCacheKey, String(Date.now() + 90000)); } catch (e) {}
                    this.stopMonitoring();
                }
            } catch (err) {
                console.warn('[PresenceGuardian] Session sync error:', err);
            }
        }

        shouldRunGpsHeartbeats(sessionData) {
            if (!sessionData) return false;
            const radius = Number(sessionData.radius ?? 0);
            const mStatus = String(sessionData.monitoring_status || '');
            if (!Number.isFinite(radius) || radius <= 0) return false;
            if (sessionData.status === 'Escaped') return false;
            return !['disabled', 'peer_verified', 'manual_verified', 'completed', 'escaped'].includes(mStatus);
        }

        maxAcceptableAccuracyForRadius(radius) {
            const numericRadius = Number(radius ?? 50);
            if (!Number.isFinite(numericRadius) || numericRadius <= 50) return 50;
            return Math.min(100, Math.max(50, Math.round(numericRadius * 0.65 * 10) / 10));
        }

        scheduleDisabledSync() {
            if (this.timer) { clearInterval(this.timer); this.timer = null; }
            this.timer = setInterval(() => {
                if (!document.hidden && this.activeSession?.monitoring_status === 'disabled') {
                    this.syncActiveSession(true);
                }
            }, 45000);
        }

        startMonitoring(sessionData) {
            if (this.endHideTimer) { clearTimeout(this.endHideTimer); this.endHideTimer = null; }
            this.activeSession = sessionData;
            this.consecutiveLocalGpsFailures = 0;

            if (this.badgeEl) this.badgeEl.textContent = sessionData.subject_code || 'Class';
            if (this.radiusVal) {
                const rad = Number(sessionData.radius);
                this.radiusVal.textContent = (Number.isFinite(rad) && rad > 0) ? `${Math.round(rad)}m` : 'Off';
            }

            this.updateUiState(sessionData);
            this.syncAppCheck();

            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
            if (!this.shouldRunGpsHeartbeats(sessionData)) {
                // Lightweight state sync for disabled-geofence sessions so mid-session geofence
                // activation (0 -> >0) or session close is picked up without page reload.
                if (sessionData.monitoring_status === 'disabled' && sessionData.status !== 'Escaped') {
                    this.scheduleDisabledSync();
                }
                return;
            }

            // Periodic presence check every 45 seconds (paused while tab is hidden)
            this.timer = setInterval(() => {
                if (!document.hidden && this.shouldRunGpsHeartbeats(this.activeSession)) {
                    this.pingNow(false);
                }
            }, 45000);

            // Trigger immediate presence check
            if (!document.hidden) {
                this.pingNow(false);
            }
        }

        stopMonitoring() {
            if (this.timer) { clearInterval(this.timer); this.timer = null; }
            if (this.countdownTimer) { clearInterval(this.countdownTimer); this.countdownTimer = null; }
            if (this.resyncTimer) { clearTimeout(this.resyncTimer); this.resyncTimer = null; }
            if (this.endHideTimer) { clearTimeout(this.endHideTimer); this.endHideTimer = null; }
            this.activeSession = null;
            this.syncLiveDistance();
            this.syncAppCheck();
            if (this.container) this.container.style.display = 'none';
        }

        // Follows the student between the server checks, so the distance changes as they walk.
        // Runs only while the page is open on screen, because it keeps the GPS on.
        syncLiveDistance() {
            const wanted = !document.hidden && this.shouldRunGpsHeartbeats(this.activeSession)
                && typeof navigator.geolocation?.watchPosition === 'function' && !!window.GpsSampler;
            if (wanted && this.liveWatchId == null) {
                this.liveWatchId = navigator.geolocation.watchPosition(
                    (position) => this.onLivePosition(position), () => {},
                    { enableHighAccuracy: true, timeout: 20000, maximumAge: 2000 }
                );
            } else if (!wanted && this.liveWatchId != null) {
                navigator.geolocation.clearWatch(this.liveWatchId);
                this.liveWatchId = null;
                this.live = null;
            }
        }

        hasFreshLiveDistance() {
            return !!this.live && Date.now() - this.live.at < 10000;
        }

        onLivePosition(position) {
            const session = this.activeSession;
            if (!this.shouldRunGpsHeartbeats(session) || session.classroom_lat == null || session.classroom_lng == null) return;
            const fix = window.GpsSampler.normalizeSample(position);
            if (!fix || fix.acc > this.maxAcceptableAccuracyForRadius(session.radius)) return;

            const measured = window.GpsSampler.distanceMeters(fix.lat, fix.lng, Number(session.classroom_lat), Number(session.classroom_lng));
            // GPS wanders a few meters even when the phone lies still, so small changes are smoothed.
            const last = this.hasFreshLiveDistance() ? this.live.distance : null;
            const distance = last === null || Math.abs(measured - last) > 2 * fix.acc
                ? measured
                : last + (measured - last) * (fix.acc <= 10 ? 0.6 : 0.35);
            this.live = { distance, at: Date.now(), checked: this.live ? this.live.checked : distance };
            this.showLiveDistance();

            // Tell the server, and so the teacher, soon after the student really moved.
            const radius = Number(session.radius);
            const moved = Math.abs(distance - this.live.checked) >= 10
                || (distance > radius) !== (this.live.checked > radius);
            if (moved && !this.isChecking && Date.now() - (this.lastPingAt || 0) >= 15000) this.pingNow(false);
        }

        showLiveDistance() {
            const meters = Math.round(this.live.distance);
            if (this.distanceVal) this.distanceVal.textContent = `${meters}m`;
            const status = this.activeSession.monitoring_status || 'active';
            if (this.subTitleEl && ['active', 'warning'].includes(status)) {
                this.subTitleEl.textContent = this.distanceText(meters, this.activeSession.status);
            }
        }

        distanceText(meters, status) {
            if (this.activeSession?.monitoring_status === 'warning') return `${meters}m away. Return to classroom immediately.`;
            const radius = Number(this.activeSession?.radius);
            return radius > 0 && meters > radius
                ? `${meters}m from class. Stay within ${Math.round(radius)}m.`
                : `In class (${meters}m) • Status: ${status || 'Present'}`;
        }

        // How much the student needs to see the panel. Closing it hides this level and the calmer
        // ones for this class; the location checks go on, and anything more serious opens it again.
        noticeLevel() {
            const session = this.activeSession || {};
            const status = String(session.monitoring_status || '');
            if (session.status === 'Escaped' || status === 'escaped') return 4;
            if (status === 'warning') return 3;
            if (this.locationBlocked) return 2;
            return status === 'disabled' || Number(session.radius) === 0 ? 0 : 1;
        }

        readClosed() {
            try { return JSON.parse(sessionStorage.getItem(this.closedKey) || 'null'); } catch (e) { return null; }
        }

        writeClosed(level) {
            this.closed = { session: this.activeSession?.session_id, level };
            try { sessionStorage.setItem(this.closedKey, JSON.stringify(this.closed)); } catch (e) {}
        }

        close() {
            if (!this.activeSession) return;
            this.writeClosed(this.noticeLevel());
            this.refreshVisibility();
        }

        refreshVisibility() {
            if (!this.activeSession || !this.container) return;
            this.closed = this.closed || this.readClosed();
            const level = this.noticeLevel();
            const hidden = !!this.closed && this.closed.session === this.activeSession.session_id && level <= this.closed.level;
            // Back to normal after a closed warning: the next warning must show again.
            if (hidden && level < this.closed.level) this.writeClosed(level);
            this.container.style.display = hidden ? 'none' : 'block';
            if (this.pingBtn) this.pingBtn.style.display = level === 0 ? 'none' : 'inline-flex';
        }

        // The installed app goes on checking while the phone is locked, until the session ends.
        syncAppCheck() {
            const app = window.AndroidDeviceBridge;
            if (typeof app?.startClassLocation !== 'function') return;
            const session = this.activeSession;
            try {
                if (!this.shouldRunGpsHeartbeats(session) || !Number(session.session_ends_at)) {
                    app.stopClassLocation();
                    return;
                }
                const key = (typeof window.getOrCreateDeviceKey === 'function')
                    ? window.getOrCreateDeviceKey()
                    : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');
                app.startClassLocation(JSON.stringify({
                    session_id: Number(session.session_id),
                    ends_at: Number(session.session_ends_at),
                    subject: session.subject_name || session.subject_code || '',
                    csrf: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                    device_key: key,
                }));
            } catch (e) {}
        }

        // Vibrates at every check while the student is outside, until they return or close the warning.
        vibrateIfOutside() {
            const level = this.noticeLevel();
            const before = this.lastLevel || 0;
            this.lastLevel = level;
            const escapedNow = level === 4 && before === 3;
            if (!escapedNow && (level !== 3 || this.container?.style.display === 'none')) return;
            if (!escapedNow && Date.now() - (this.lastVibratedAt || 0) < 20000) return;
            this.lastVibratedAt = Date.now();
            try {
                // The app can also vibrate a phone that is set to silent.
                const app = window.AndroidDeviceBridge;
                if (typeof app?.vibrateAlert === 'function') app.vibrateAlert();
                else navigator.vibrate?.([500, 200, 500, 200, 800]);
            } catch (e) {}
        }

        toggleCollapse() {
            this.isCollapsed = !this.isCollapsed;
            if (this.detailsEl) {
                this.detailsEl.style.display = this.isCollapsed ? 'none' : 'block';
            }
            if (this.toggleIcon) {
                window.Motion.swapIcon(this.toggleIcon.parentElement, () => {
                    this.toggleIcon.className = this.isCollapsed ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
                });
            }
            const toggleBtn = document.getElementById('presenceToggleBtn');
            if (toggleBtn) {
                toggleBtn.setAttribute('aria-expanded', this.isCollapsed ? 'false' : 'true');
            }
        }

        async pingNow(isManual = false) {
            if (!this.activeSession || this.isChecking) return;
            if (!this.shouldRunGpsHeartbeats(this.activeSession)) {
                if (isManual && this.activeSession.monitoring_status === 'disabled') {
                    await this.syncActiveSession(true);
                }
                return;
            }
            if (!isManual && document.hidden) return;
            this.lastPingAt = Date.now();

            if (isManual && this.pingBtn) {
                this.pingBtn.disabled = true;
                this.pingBtn.innerHTML = '<span class="spinner-border spinner-border-sm" style="width: 12px; height: 12px;"></span>';
            }

            this.isChecking = true;
            if (this.live) this.live.checked = this.live.distance;

            try {
                if (!navigator.geolocation) {
                    this.handleLocationError('Geolocation not supported by device/browser');
                    return;
                }

                if (window.GpsSampler) {
                    const maxAcc = this.maxAcceptableAccuracyForRadius(this.activeSession?.radius);
                    const result = await window.GpsSampler.capturePosition({
                        timeoutMs: 8000,
                        settleMs: 4000,
                        targetAccuracy: 12,
                        maxAcceptableAccuracy: maxAcc,
                        maxSpreadMeters: Math.max(60, maxAcc),
                        maxSamples: 4,
                        minClusterSamples: 2,
                        allowSingleFallback: true,
                        requireClusterIfDisagreeing: true,
                        fallbackToBestCoarse: true,
                    });

                    if (result.ok && result.fix) {
                        this.consecutiveLocalGpsFailures = 0;
                        await this.sendVerificationPayload({
                            latitude: result.fix.lat,
                            longitude: result.fix.lng,
                            accuracy: result.fix.acc,
                            timestamp: result.fix.timestamp,
                        });
                        return;
                    }

                    // Only report punitive hardware/permission failures; transient low accuracy/instability retries cleanly.
                    if (result.reason === 'permission_denied' || result.reason === 'unsupported' || result.reason === 'unavailable') {
                        const fallbackErr = result.error || {
                            code: result.reason === 'permission_denied' ? 1 : 2,
                            message: result.reason === 'permission_denied'
                                ? 'Location permission denied'
                                : 'Location unavailable',
                        };
                        const serverUpdated = await this.reportLocationFailure(fallbackErr);
                        if (!serverUpdated) {
                            this.handleLocationError(fallbackErr.message, fallbackErr.code);
                        }
                        return;
                    }

                    // Tell the server the phone is still here, so weak signal is not mistaken for silence.
                    if (await this.reportLocationFailure({ code: 3, message: result.reason })) return;

                    this.consecutiveLocalGpsFailures = (this.consecutiveLocalGpsFailures || 0) + 1;
                    if (this.activeSession?.monitoring_status !== 'warning') {
                        this.updateUiState({
                            status: this.activeSession?.status || 'Present',
                            monitoring_status: 'unreliable_gps',
                            message: Number.isFinite(result.bestRawAccuracy)
                                ? window.GpsSampler.locationAdvice(result.bestRawAccuracy) || `Weak GPS signal (±${Math.round(result.bestRawAccuracy)}m). Retrying on next check.`
                                : 'GPS signal temporarily unstable. Retrying on next check.',
                        });
                    }
                    // Periodically sync server state during prolonged local GPS outages so server-side
                    // warning/grace/Escaped transitions surface immediately instead of hiding silently.
                    if (this.consecutiveLocalGpsFailures >= 2) {
                        this.consecutiveLocalGpsFailures = 0;
                        await this.syncActiveSession(true);
                    }
                    return;
                }

                await new Promise((resolve) => {
                    navigator.geolocation.getCurrentPosition(
                        async (position) => {
                            this.consecutiveLocalGpsFailures = 0;
                            await this.sendVerificationPayload({
                                latitude: position.coords.latitude,
                                longitude: position.coords.longitude,
                                accuracy: position.coords.accuracy,
                                timestamp: position.timestamp,
                            });
                            resolve();
                        },
                        async (error) => {
                            if (error && error.code === 3) {
                                if (await this.reportLocationFailure(error)) {
                                    resolve();
                                    return;
                                }
                                this.consecutiveLocalGpsFailures = (this.consecutiveLocalGpsFailures || 0) + 1;
                                if (this.consecutiveLocalGpsFailures >= 2) {
                                    this.consecutiveLocalGpsFailures = 0;
                                    await this.syncActiveSession(true);
                                }
                            } else {
                                const serverUpdated = await this.reportLocationFailure(error);
                                if (!serverUpdated) {
                                    this.handleLocationError(error?.message, error?.code);
                                }
                            }
                            resolve();
                        },
                        { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
                    );
                });
            } finally {
                this.isChecking = false;
                if (isManual && this.pingBtn) {
                    this.pingBtn.disabled = false;
                    this.pingBtn.innerHTML = '<i class="bi bi-geo-alt-fill" aria-hidden="true"></i>';
                }
            }
        }

        async reportLocationFailure(error) {
            if (!this.activeSession) return;
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const errCode = { 1: 'permission_denied', 3: 'weak_signal' }[error?.code] || 'position_unavailable';
            const devKey = (typeof window.getOrCreateDeviceKey === 'function')
                ? window.getOrCreateDeviceKey()
                : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');
            try {
                const res = await fetch('{{ route("student.presence.verify") }}', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': token,
                        'X-Device-Key': devKey,
                        'X-Device-Fingerprint': devKey
                    },
                    body: JSON.stringify({
                        session_id: this.activeSession.session_id,
                        error_code: errCode,
                        error_message: error ? error.message : 'Location access failed',
                        device_key: devKey,
                        device_fingerprint: devKey
                    })
                });

                const data = await res.json().catch(() => ({}));
                if (data && (data.session_active === false || data.monitoring_status === 'completed')) {
                    this.handleSessionEnded(data);
                    return true;
                }
                if (data && (data.success || data.monitoring_status)) {
                    this.updateUiState(data);
                    return true;
                }
            } catch (e) {
                console.warn('[PresenceGuardian] Error reporting failure:', e);
            }
            return false;
        }

        async sendVerificationPayload(coords) {
            if (!this.activeSession) return;
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const devKey = (typeof window.getOrCreateDeviceKey === 'function')
                ? window.getOrCreateDeviceKey()
                : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');
            try {
                const res = await fetch('{{ route("student.presence.verify") }}', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': token,
                        'X-Device-Key': devKey,
                        'X-Device-Fingerprint': devKey
                    },
                    body: JSON.stringify({
                        session_id: this.activeSession.session_id,
                        latitude: coords.latitude,
                        longitude: coords.longitude,
                        accuracy: coords.accuracy,
                        location_timestamp_ms: Math.round(Number(coords.timestamp)),
                        location_is_mock: window.AndroidDeviceBridge?.isLocationMocked?.() === true,
                        device_key: devKey,
                        device_fingerprint: devKey
                    })
                });

                const data = await res.json().catch(() => ({}));

                if (!res.ok) {
                    console.warn('[PresenceGuardian] Verification server error:', data);
                    return;
                }

                if (data.session_active === false || data.monitoring_status === 'completed') {
                    this.handleSessionEnded(data);
                    return;
                }

                this.updateUiState(data);
            } catch (e) {
                console.warn('[PresenceGuardian] Network ping failure:', e);
            }
        }

        handleLocationError(msg, code) {
            const isDenied = (code === 1 || code === 'permission_denied');
            if (this.subTitleEl) {
                this.subTitleEl.textContent = isDenied 
                    ? 'GPS permission denied. Enable location to avoid Escape.' 
                    : 'Location unavailable. Please check GPS signal.';
            }
            if (this.distanceVal) {
                this.distanceVal.textContent = isDenied ? 'Permission Denied' : 'GPS Unavailable';
            }
            this.locationBlocked = true;
            this.refreshVisibility();
        }

        handleSessionEnded(data) {
            if (this.timer) { clearInterval(this.timer); this.timer = null; }
            if (this.countdownTimer) { clearInterval(this.countdownTimer); this.countdownTimer = null; }
            if (this.resyncTimer) { clearTimeout(this.resyncTimer); this.resyncTimer = null; }
            if (this.endHideTimer) { clearTimeout(this.endHideTimer); this.endHideTimer = null; }
            if (this.activeSession) {
                this.activeSession.monitoring_status = 'completed';
            }
            this.syncLiveDistance();
            this.syncAppCheck();
            if (this.pulseDot) {
                this.pulseDot.style.background = '#94a3b8';
                this.pulseDot.style.boxShadow = 'none';
                this.pulseDot.style.animation = 'none';
            }
            const released = data.session_active === true && data.monitoring_status === 'completed';
            if (this.card) this.card.style.borderColor = 'var(--sf-border-accent, rgba(216, 190, 196, 0.30))';
            if (this.titleEl) {
                this.titleEl.style.color = 'var(--sf-text, #F8F4F5)';
                this.titleEl.textContent = released ? 'Departure Approved' : 'Attendance Session Concluded';
            }
            if (this.subTitleEl) {
                this.subTitleEl.style.color = 'var(--sf-text-secondary, #B8AAAE)';
                this.subTitleEl.textContent = released
                    ? `Location checks have stopped. Attendance saved as ${data.status}.`
                    : `Final Status: ${data.status || 'Recorded'}`;
            }
            if (this.distanceVal) this.distanceVal.textContent = 'Off';
            if (this.escapedBanner) this.escapedBanner.style.display = 'none';
            if (this.graceContainer) this.graceContainer.style.display = 'none';

            this.endHideTimer = setTimeout(() => {
                this.endHideTimer = null;
                this.stopMonitoring();
            }, 6000);
        }

        updateUiState(data) {
            const nowTime = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            if (this.lastCheckedVal) this.lastCheckedVal.textContent = nowTime;

            // The server answers with the distance of a few seconds ago. The live one is newer.
            const rawDist = this.hasFreshLiveDistance() ? this.live.distance : data.distance !== undefined && data.distance !== null
                ? data.distance
                : (data.last_distance !== undefined && data.last_distance !== null ? data.last_distance : null);
            const numericDist = rawDist !== null && Number.isFinite(Number(rawDist)) ? Math.round(Number(rawDist)) : null;

            if (numericDist !== null && this.distanceVal) {
                this.distanceVal.textContent = `${numericDist}m`;
            }

            if (this.activeSession && data) {
                if (data.status !== undefined) this.activeSession.status = data.status;
                if (data.monitoring_status !== undefined) this.activeSession.monitoring_status = data.monitoring_status;
                if (data.classroom_lat != null && data.classroom_lng != null) {
                    this.activeSession.classroom_lat = data.classroom_lat;
                    this.activeSession.classroom_lng = data.classroom_lng;
                }
                if (data.radius !== undefined) {
                    this.activeSession.radius = data.radius;
                    if (this.radiusVal) {
                        const rad = Number(data.radius);
                        this.radiusVal.textContent = (Number.isFinite(rad) && rad > 0) ? `${Math.round(rad)}m` : 'Off';
                    }
                }
            }

            this.syncLiveDistance();
            this.locationBlocked = false;
            this.refreshVisibility();
            this.vibrateIfOutside();

            if (data.status === 'Escaped' || data.monitoring_status === 'escaped') {
                // ESCAPED STATE
                this.syncAppCheck();
                if (this.timer) { clearInterval(this.timer); this.timer = null; }
                if (this.card) this.card.style.border = '1px solid rgba(239, 68, 68, 0.6)';
                if (this.pulseDot) {
                    this.pulseDot.style.background = '#ef4444';
                    this.pulseDot.style.animation = 'presenceDangerPulse 1.5s infinite';
                }
                if (this.titleEl) {
                    this.titleEl.textContent = 'Attendance Status: ESCAPED';
                    this.titleEl.style.color = '#f87171';
                }
                if (this.subTitleEl) {
                    this.subTitleEl.textContent = 'Outside allowed area beyond grace period.';
                    this.subTitleEl.style.color = '#fca5a5';
                }
                if (this.graceContainer) this.graceContainer.style.display = 'none';
                if (this.escapedBanner) this.escapedBanner.style.display = 'block';
                if (this.countdownTimer) clearInterval(this.countdownTimer);
                return;
            }

            if (data.session_active === false || data.monitoring_status === 'completed') {
                this.handleSessionEnded(data);
                return;
            }

            const hasExplicitZeroRadius = data.radius !== undefined && data.radius !== null && data.radius !== '' && Number(data.radius) === 0;
            if (data.monitoring_status === 'disabled' || hasExplicitZeroRadius) {
                if (this.card) this.card.style.border = '1px solid rgba(96, 165, 250, 0.45)';
                if (this.pulseDot) {
                    this.pulseDot.style.background = '#60a5fa';
                    this.pulseDot.style.animation = 'none';
                }
                if (this.titleEl) {
                    this.titleEl.textContent = 'Location checks are off';
                    this.titleEl.style.color = '#93c5fd';
                }
                if (this.subTitleEl) {
                    this.subTitleEl.textContent = `Status: ${data.status || 'Present'}`;
                    this.subTitleEl.style.color = '#b39b82';
                }
                if (this.distanceVal) this.distanceVal.textContent = 'Off';
                if (this.graceContainer) this.graceContainer.style.display = 'none';
                if (this.escapedBanner) this.escapedBanner.style.display = 'none';
                if (this.countdownTimer) clearInterval(this.countdownTimer);
                this.scheduleDisabledSync();
                return;
            }

            if (data.monitoring_status === 'peer_verified' || data.monitoring_status === 'manual_verified') {
                if (this.timer) { clearInterval(this.timer); this.timer = null; }
                if (this.card) this.card.style.border = '1px solid rgba(207, 164, 111, 0.45)';
                if (this.pulseDot) {
                    this.pulseDot.style.background = '#4ade80';
                    this.pulseDot.style.animation = 'none';
                }
                if (this.titleEl) {
                    this.titleEl.textContent = data.monitoring_status === 'peer_verified'
                        ? 'Verified via Peer Snap'
                        : 'Verified by Teacher';
                    this.titleEl.style.color = '#f3e7cd';
                }
                if (this.subTitleEl) {
                    this.subTitleEl.textContent = `Status: ${data.status || 'Present'} • GPS heartbeats not required.`;
                    this.subTitleEl.style.color = '#b39b82';
                }
                if (this.graceContainer) this.graceContainer.style.display = 'none';
                if (this.escapedBanner) this.escapedBanner.style.display = 'none';
                if (this.countdownTimer) clearInterval(this.countdownTimer);
                return;
            }

            if (data.monitoring_status === 'unreliable_gps') {
                if (this.card) this.card.style.border = '1px solid rgba(245, 158, 11, 0.45)';
                if (this.pulseDot) {
                    this.pulseDot.style.background = '#f59e0b';
                    this.pulseDot.style.animation = 'presencePulse 2s infinite';
                }
                if (this.titleEl) {
                    this.titleEl.textContent = 'GPS Signal Weak — Retrying';
                    this.titleEl.style.color = '#fbbf24';
                }
                if (this.subTitleEl) {
                    this.subTitleEl.textContent = data.message || 'Stay in class; your teacher may be asked to check you.';
                    this.subTitleEl.style.color = '#fde68a';
                }
                if (this.graceContainer) this.graceContainer.style.display = 'none';
                if (this.escapedBanner) this.escapedBanner.style.display = 'none';
                if (this.countdownTimer) clearInterval(this.countdownTimer);
                return;
            }

            if (data.monitoring_status === 'warning') {
                // WARNING / OUTSIDE AREA STATE
                if (this.card) this.card.style.border = '1px solid rgba(245, 158, 11, 0.6)';
                if (this.pulseDot) {
                    this.pulseDot.style.background = '#f59e0b';
                    this.pulseDot.style.animation = 'presenceWarningPulse 1.2s infinite';
                }
                if (this.titleEl) {
                    this.titleEl.textContent = 'Warning: Outside Attendance Area';
                    this.titleEl.style.color = '#fbbf24';
                }
                if (this.subTitleEl) {
                    this.subTitleEl.textContent = numericDist !== null
                        ? this.distanceText(numericDist, data.status)
                        : (data.message || 'Location alert active. Keep GPS enabled inside the classroom.');
                    this.subTitleEl.style.color = '#fde68a';
                }
                if (this.escapedBanner) this.escapedBanner.style.display = 'none';
                if (this.graceContainer) this.graceContainer.style.display = 'block';

                if (data.remaining_grace_seconds !== undefined) {
                    this.startGraceCountdown(data.remaining_grace_seconds);
                }
                return;
            }

            // NORMAL / INSIDE AREA STATE
            if (this.card) this.card.style.border = '1px solid rgba(207, 164, 111, 0.35)';
            if (this.pulseDot) {
                this.pulseDot.style.background = '#4ade80';
                this.pulseDot.style.animation = 'presencePulse 2s infinite';
            }
            if (this.titleEl) {
                this.titleEl.textContent = 'Classroom Presence Verified';
                this.titleEl.style.color = '#f3e7cd';
            }
            if (this.subTitleEl) {
                this.subTitleEl.textContent = numericDist !== null ? this.distanceText(numericDist, data.status) : 'Presence confirmed inside classroom.';
                this.subTitleEl.style.color = '#b39b82';
            }
            if (this.graceContainer) this.graceContainer.style.display = 'none';
            if (this.escapedBanner) this.escapedBanner.style.display = 'none';
            if (this.countdownTimer) clearInterval(this.countdownTimer);
        }

        startGraceCountdown(seconds) {
            this.remainingGraceSeconds = Math.max(0, Math.floor(Number(seconds) || 0));
            if (this.countdownTimer) {
                clearInterval(this.countdownTimer);
                this.countdownTimer = null;
            }

            const renderRemaining = () => {
                const mins = Math.floor(this.remainingGraceSeconds / 60);
                const secs = this.remainingGraceSeconds % 60;
                const formatted = `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
                if (this.graceCountdownEl) this.graceCountdownEl.textContent = formatted;
            };

            renderRemaining();
            if (this.remainingGraceSeconds <= 0) {
                return;
            }

            this.countdownTimer = setInterval(() => {
                if (this.remainingGraceSeconds <= 1) {
                    this.remainingGraceSeconds = 0;
                    renderRemaining();
                    clearInterval(this.countdownTimer);
                    this.countdownTimer = null;
                    if (!this.isChecking) {
                        this.pingNow(false);
                    }
                    return;
                }
                this.remainingGraceSeconds--;
                renderRemaining();
            }, 1000);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        window.studentPresenceGuardian = new StudentPresenceGuardian();
    });
})();
</script>
@endif
@endauth
