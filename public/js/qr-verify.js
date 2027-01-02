const __QR_CFG__ = window.__QR_VERIFY_CONFIG__ || {};
var STUDENT_NUMBER = String(__QR_CFG__.studentNumber || '');
var QR_TOKEN = String(__QR_CFG__.qrToken || '');
var CSRF = document.querySelector('meta[name="csrf-token"]')?.content || String(__QR_CFG__.csrfToken || '');
var CLASSROOM_LAT = __QR_CFG__.classroomLat ?? null;
var CLASSROOM_LNG = __QR_CFG__.classroomLng ?? null;
var RADIUS_METERS = Number(__QR_CFG__.radiusMeters ?? 25);
var GPS_VERIFICATION_ENABLED = Boolean(__QR_CFG__.gpsVerificationEnabled);
var FACE_ADDITIONAL_FACTOR = __QR_CFG__.faceAdditionalFactor || 'none';

var fingerprintController = null;
window.addEventListener('pagehide', () => fingerprintController?.abort());
var fingerprintInProgress = false; // Add guard against multiple simultaneous calls
var HAS_FACE_METHOD = Boolean(__QR_CFG__.hasFaceMethod);
var HAS_FINGERPRINT = Boolean(__QR_CFG__.hasFingerprint);
var ACTIVE_METHOD = String(__QR_CFG__.activeMethod || (HAS_FACE_METHOD ? 'face' : 'fingerprint'));
var FACE_GUIDANCE_URL = __QR_CFG__.faceGuidanceUrl || null;
var activeStream = null;
var faceLighting = window.CameraLighting?.mount(document.getElementById('faceMatchLight'));
var faceAttempt = null;
var faceSubmitting = false;

function normalizeCoordinates(lat, lng) {
    if (window.GpsSampler) return window.GpsSampler.normalizeCoordinates(lat, lng);
    let latitude = Number(lat);
    let longitude = Number(lng);
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return null;

    if (Math.abs(latitude) > 90 && Math.abs(latitude) <= 180 && Math.abs(longitude) <= 90) {
        const t = latitude;
        latitude = longitude;
        longitude = t;
    }
    return Math.abs(latitude) <= 90 && Math.abs(longitude) <= 180 ? [latitude, longitude] : null;
}

function calculateDistance(lat1, lon1, lat2, lon2) {
    if (window.GpsSampler) return window.GpsSampler.distanceMeters(lat1, lon1, lat2, lon2);
    var c1 = normalizeCoordinates(lat1, lon1);
    var c2 = normalizeCoordinates(lat2, lon2);
    if (!c1 || !c2) return Infinity;
    lat1 = c1[0]; lon1 = c1[1];
    lat2 = c2[0]; lon2 = c2[1];

    var R = 6371000; // meters
    var dLat = (lat2 - lat1) * Math.PI / 180;
    var dLon = (lon2 - lon1) * Math.PI / 180;
    var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
            Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
            Math.sin(dLon / 2) * Math.sin(dLon / 2);
    a = Math.min(1.0, Math.max(0.0, a));
    var c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    return R * c;
}

function setIcon(bg, iconClass, iconColor) {
    var darkSurfaceMap = {
        '#ecfdf5': { bg: 'rgba(34, 197, 94, 0.16)', color: '#4ade80' },
        '#f0fdf4': { bg: 'rgba(34, 197, 94, 0.16)', color: '#4ade80' },
        '#fef2f2': { bg: 'rgba(239, 68, 68, 0.16)', color: '#f87171' },
        '#fff5f5': { bg: 'rgba(239, 68, 68, 0.16)', color: '#f87171' },
        '#fef3c7': { bg: 'rgba(245, 158, 11, 0.16)', color: '#fbbf24' },
        '#eff6ff': { bg: 'rgba(59, 130, 246, 0.16)', color: '#60a5fa' }
    };
    var mapped = darkSurfaceMap[(bg || '').toLowerCase()];
    var el = document.getElementById('vIcon');
    el.style.background = mapped ? mapped.bg : bg;
    el.replaceChildren();
    var iconEl = document.createElement('i');
    iconEl.className = iconClass;
    iconEl.style.color = mapped ? mapped.color : iconColor;
    iconEl.style.fontSize = '2rem';
    el.appendChild(iconEl);
}
function setSpinner() {
    var el = document.getElementById('vIcon');
    el.style.background = 'rgba(122, 26, 26, 0.24)';
    el.replaceChildren();
    var spin = document.createElement('div');
    spin.style.cssText = 'width:36px;height:36px;border:3.5px solid rgba(255, 255, 255,0.22);border-top-color:#ffffff;border-radius:50%;animation:spin .7s linear infinite;';
    el.appendChild(spin);
}
function revealStatusHeader() {
    var faceArea = document.getElementById('faceScanArea');
    if (faceArea) faceArea.style.display = 'none';
    ['vIcon', 'vTitle', 'vSub'].forEach(function (id) {
        var node = document.getElementById(id);
        if (node) node.style.display = '';
    });
}
function showMsg(type, text, iconClass, actionLink) {
    var el = document.getElementById('vMsg');
    el.className = 'v-msg ' + (type === 'ok' ? 'v-ok' : type === 'err' ? 'v-err' : 'v-info');
    el.replaceChildren();
    if (iconClass) {
        var ic = document.createElement('i');
        ic.className = iconClass + ' me-1';
        ic.setAttribute('aria-hidden', 'true');
        el.appendChild(ic);
    }
    el.appendChild(document.createTextNode(String(text || '')));
    if (actionLink && actionLink.href && actionLink.label) {
        el.appendChild(document.createTextNode(' '));
        var link = document.createElement('a');
        link.href = actionLink.href;
        link.textContent = actionLink.label;
        el.appendChild(link);
    }
    el.style.display = 'block';
}
document.getElementById('qrWithdrawConsentForm')?.addEventListener('submit', async function (e) {
    var form = this;
    if (form.dataset.confirmed === '1') return;
    e.preventDefault();
    var ok = typeof window.sfConfirmAction === 'function'
        ? await window.sfConfirmAction({
            title: 'Withdraw Face Attendance Consent',
            message: 'This will delete your enrolled face profile for classroom attendance. You can re-enroll anytime in Settings.',
            confirmLabel: 'Withdraw & Delete',
            danger: true
        })
        : window.confirm('Withdraw camera attendance consent and delete your enrolled face profile?');
    if (!ok) return;
    form.dataset.confirmed = '1';
    var btn = document.getElementById('qrWithdrawConsentBtn');
    if (btn) { btn.disabled = true; btn.textContent = 'Withdrawing…'; }
    form.submit();
});
function hideMsg() { document.getElementById('vMsg').style.display = 'none'; }
function setStep(step) {
    var dot2 = document.getElementById('dot2');
    var dot3 = document.getElementById('dot3');
    var line2 = document.getElementById('line2');
    if (step <= 2) {
        if (dot2) { dot2.className = 'sdot active'; dot2.textContent = '2'; }
        if (line2) line2.className = 'sline';
        if (dot3) { dot3.className = 'sdot pending'; dot3.textContent = '3'; }
        return;
    }
    if (step >= 3) {
        if (dot2) { dot2.className = 'sdot done'; dot2.innerHTML = '<i class="bi bi-check2"></i>'; }
        if (line2) line2.className = 'sline done';
        if (dot3) {
            dot3.className = step >= 4 ? 'sdot done' : 'sdot active';
            if (step >= 4) dot3.innerHTML = '<i class="bi bi-check2"></i>';
            else dot3.textContent = '3';
        }
    }
}

function resetBiometricStateForGps() {
    fingerprintController?.abort();
    fingerprintInProgress = false;
    faceSubmitting = false;
    if (typeof stopCamera === 'function') stopCamera();
    var selector = document.getElementById('methodSelector');
    if (selector) {
        selector.style.display = 'none';
        selector.querySelectorAll?.('button').forEach(function(b) { b.disabled = false; });
    }
    setStep(2);
}

let geoRetryDowngraded = false;
let locationWatcher = null;
let locationTimeoutId = null;
let fastFallbackTimer = null;
let bestLocation = null;
let bestAccuracy = Infinity;
let firstLocationReceived = false;

const GPS_TIMEOUT_MS = 15000;            // Time to obtain a fresh, reliable device fix
const GPS_FAST_FALLBACK_MS = 3000;       // Wait briefly for a confirming multi-fix lock
const GPS_QUICK_ACCEPT = 12;
var GPS_MAX_ACCEPTABLE_ACCURACY = RADIUS_METERS > 50
    ? Math.min(100, Math.max(50, Math.round(RADIUS_METERS * 0.65 * 10) / 10))
    : 50;
var GPS_MAX_FAST_ACCEPT = GPS_MAX_ACCEPTABLE_ACCURACY;
var GPS_MAX_SPREAD_METERS = Math.max(60, GPS_MAX_ACCEPTABLE_ACCURACY);

function syncGeofenceConfig(cfg) {
    if (!cfg || typeof cfg !== 'object') return;
    if (cfg.gps_verification_enabled !== undefined) {
        GPS_VERIFICATION_ENABLED = Boolean(cfg.gps_verification_enabled);
    }
    if (cfg.classroom_lat !== undefined) {
        CLASSROOM_LAT = cfg.classroom_lat === null ? null : Number(cfg.classroom_lat);
    }
    if (cfg.classroom_lng !== undefined) {
        CLASSROOM_LNG = cfg.classroom_lng === null ? null : Number(cfg.classroom_lng);
    }
    if (cfg.radius_meters !== undefined && cfg.radius_meters !== null && Number.isFinite(Number(cfg.radius_meters))) {
        RADIUS_METERS = Number(cfg.radius_meters);
    }
    GPS_MAX_ACCEPTABLE_ACCURACY = RADIUS_METERS > 50
        ? Math.min(100, Math.max(50, Math.round(RADIUS_METERS * 0.65 * 10) / 10))
        : 50;
    GPS_MAX_FAST_ACCEPT = GPS_MAX_ACCEPTABLE_ACCURACY;
    GPS_MAX_SPREAD_METERS = Math.max(60, GPS_MAX_ACCEPTABLE_ACCURACY);
}

function getVerifyCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || CSRF;
}

// The same rule as LocationIntegrityService::isInside.
function isInsideArea(distance, accuracy) {
    return distance <= RADIUS_METERS && accuracy <= RADIUS_METERS;
}

function isNearBoundary(distance, accuracy) {
    return !isInsideArea(distance, accuracy) && distance - accuracy <= RADIUS_METERS;
}

function validFreshPosition(pos, maxAgeMs) {
    var limitAge = maxAgeMs !== undefined ? maxAgeMs : 10000;
    if (window.GpsSampler) {
        return window.GpsSampler.isValidSample(pos, { maxAgeMs: limitAge, maxFutureMs: 10000 });
    }
    if (!pos || !pos.coords) return false;
    var c = pos.coords;
    var ts = Math.round(Number(pos.timestamp));
    var age = Date.now() - ts;
    var isNullIsland = Math.abs(c.latitude) < 0.0001 && Math.abs(c.longitude) < 0.0001;
    return !isNullIsland && Number.isFinite(ts) && age >= -10000 && age <= limitAge && Number.isFinite(c.latitude) &&
        Math.abs(c.latitude) <= 90 && Number.isFinite(c.longitude) &&
        Math.abs(c.longitude) <= 180 && Number.isFinite(c.accuracy) && c.accuracy > 0;
}

// Wait briefly for confirming independent fixes and fuse via inverse-variance centroid.
async function getFreshStablePosition(signal, options) {
    var opts = options || {};
    var maxAgeMs = opts.maxAgeMs !== undefined ? opts.maxAgeMs : 10000;
    if (!navigator.geolocation) {
        return { ok: false, fix: null, position: null, reason: 'unsupported', bestRawAccuracy: null };
    }
    if (!window.GpsSampler) {
        return new Promise(function(resolve) {
            if (signal?.aborted) {
                resolve({ ok: false, fix: null, position: null, reason: 'aborted', bestRawAccuracy: null });
                return;
            }
            var settled = false;
            var done = function(outcome) {
                if (settled) return;
                settled = true;
                resolve(outcome);
            };
            signal?.addEventListener('abort', function() {
                done({ ok: false, fix: null, position: null, reason: 'aborted', bestRawAccuracy: null });
            }, { once: true });
            navigator.geolocation.getCurrentPosition(
                function(pos) {
                    var acc = Number(pos?.coords?.accuracy);
                    if (validFreshPosition(pos, maxAgeMs) && acc <= GPS_MAX_ACCEPTABLE_ACCURACY) {
                        done({ ok: true, fix: null, position: pos, reason: 'fallback', bestRawAccuracy: acc });
                    } else {
                        done({ ok: false, fix: null, position: null, reason: Number.isFinite(acc) ? 'low_accuracy' : 'unavailable', bestRawAccuracy: Number.isFinite(acc) ? acc : null });
                    }
                },
                function(err) {
                    done({ ok: false, fix: null, position: null, reason: err && err.code === 1 ? 'permission_denied' : 'timeout', bestRawAccuracy: null });
                },
                { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );
        });
    }
    var startedAt = Date.now();
    var result = await window.GpsSampler.capturePosition({
        signal: signal,
        timeoutMs: 20000,
        settleMs: 4500,
        maxAgeMs: maxAgeMs,
        targetAccuracy: GPS_QUICK_ACCEPT,
        maxAcceptableAccuracy: GPS_MAX_ACCEPTABLE_ACCURACY,
        minClusterSamples: 2,
        allowSingleFallback: true,
        maxSamples: 5,
        requireClusterIfDisagreeing: true,
        maxSpreadMeters: GPS_MAX_SPREAD_METERS,
        // This check comes after the face or fingerprint. A reading that is not surely inside more time
        // to improve, because failing here means starting over: 10 s when it is surely outside, and 20 s when it
        // is unclear, as on upper floors and under trees. The rule itself stays the same.
        isConclusive: function(estimate) {
            if (RADIUS_METERS <= 0 || CLASSROOM_LAT === null || CLASSROOM_LNG === null) return true;
            var distance = calculateDistance(estimate.lat, estimate.lng, CLASSROOM_LAT, CLASSROOM_LNG);
            return isInsideArea(distance, estimate.acc)
                || (distance - estimate.acc > RADIUS_METERS && Date.now() - startedAt >= 9500);
        },
    });
    return {
        ok: Boolean(result.ok && result.fix),
        fix: result.fix || null,
        position: result.ok && result.fix ? result.fix.toGeolocationPosition() : null,
        reason: result.reason || (result.ok ? 'ok' : 'timeout'),
        bestRawAccuracy: Number.isFinite(result.bestRawAccuracy) ? result.bestRawAccuracy : null,
    };
}

var PAGE_STATUS = String(__QR_CFG__.pageStatus || 'ready');
var qrVerifyBooted = false;
function bootQrVerifyPage() {
    if (qrVerifyBooted) return;
    qrVerifyBooted = true;
    if (PAGE_STATUS !== 'setup') {
        startGPS();
    }
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootQrVerifyPage, { once: true });
} else if (document.readyState === 'complete') {
    bootQrVerifyPage();
} else {
    window.addEventListener('load', bootQrVerifyPage, { once: true });
}

function startGPS() {
    resetBiometricStateForGps();
    revealStatusHeader();

    if (!GPS_VERIFICATION_ENABLED || RADIUS_METERS <= 0) {
        setIcon('#ecfdf5', 'bi bi-check-circle-fill', '#059669');
        setStep(3);
        document.getElementById('vTitle').textContent = 'Location check is off';
        document.getElementById('vSub').textContent = 'Continue with the configured identity verification method.';
        startBiometric();
        return;
    }

    if (CLASSROOM_LAT === null || CLASSROOM_LNG === null) {
        showTeacherLocationMissingError();
        return;
    }

    geoRetryDowngraded = false;
    bestLocation = null;
    bestAccuracy = Infinity;
    if (locationWatcher !== null) {
        navigator.geolocation.clearWatch(locationWatcher);
        locationWatcher = null;
    }
    if (locationTimeoutId) {
        clearTimeout(locationTimeoutId);
        locationTimeoutId = null;
    }

    setSpinner();
    document.getElementById('vTitle').textContent = 'Getting accurate location...';
    document.getElementById('vSub').textContent = 'Finding your location...';
    hideMsg();
    document.getElementById('retryFpBtn').style.display = 'none';

    if (fastFallbackTimer) {
        clearTimeout(fastFallbackTimer);
        fastFallbackTimer = null;
    }

    if (!navigator.geolocation) {
        setIcon('#fef2f2', 'bi bi-geo-alt-fill', '#dc2626');
        document.getElementById('vTitle').textContent = 'No Location on This Device';
        document.getElementById('vSub').textContent = 'This device cannot share its location. Use a phone.';
        showMsg('err', 'Location is needed to check in.');
        return;
    }

    // Request a fresh high-accuracy location reading immediately before geofence verification
    requestLocation({ timeout: GPS_TIMEOUT_MS + 2500, enableHighAccuracy: true, maximumAge: 0 });
}

function requestLocation(options) {
    var clearGpsTimers = function() {
        if (locationWatcher !== null) {
            navigator.geolocation.clearWatch(locationWatcher);
            locationWatcher = null;
        }
        if (locationTimeoutId) {
            clearTimeout(locationTimeoutId);
            locationTimeoutId = null;
        }
        if (fastFallbackTimer) {
            clearTimeout(fastFallbackTimer);
            fastFallbackTimer = null;
        }
    };

    clearGpsTimers();
    bestLocation = null;
    bestAccuracy = Infinity;
    var locationReadings = [];
    var bestEstimate = null;
    var locationAccepted = false;

    var acceptBestLocation = function(pos, accuracyLabel) {
        if (locationAccepted) return;
        locationAccepted = true;
        clearGpsTimers();

        var lat = pos.coords.latitude;
        var lng = pos.coords.longitude;
        var accuracy = pos.coords.accuracy || 0;

        console.log('GPS Accepted:', lat, lng, 'Accuracy:', accuracy + 'm');
        document.getElementById('latInput').value = lat;
        document.getElementById('lngInput').value = lng;
        document.getElementById('accuracyInput').value = accuracy;

        // Check if student is within teacher laptop geofence
        if (RADIUS_METERS > 0) {
            if (CLASSROOM_LAT === null || CLASSROOM_LNG === null) {
                showTeacherLocationMissingError();
                return;
            }

            // Handle weak or inaccurate GPS signals gracefully instead of incorrectly reporting too far away
            if (!Number.isFinite(accuracy) || accuracy <= 0 || accuracy > GPS_MAX_ACCEPTABLE_ACCURACY ||
                (Math.abs(lat) < 0.0001 && Math.abs(lng) < 0.0001)) {
                showWeakGpsError(accuracy);
                return;
            }

            var dist = calculateDistance(lat, lng, CLASSROOM_LAT, CLASSROOM_LNG);
            console.debug('Teacher laptop proximity check:', { rawDistanceMeters: dist, finalDistanceMeters: dist, allowedRadiusMeters: RADIUS_METERS });

            if (!isInsideArea(dist, accuracy)) {
                if (isNearBoundary(dist, accuracy) || dist <= RADIUS_METERS) showLocationUncertainError(dist, accuracy);
                else showOutsideClassroomError(dist, RADIUS_METERS);
                return;
            }
        }

        setIcon('#f0fdf4', 'bi bi-geo-alt-fill', '#16a34a');
        setStep(3);
        document.getElementById('vTitle').textContent = 'Inside Classroom';
        document.getElementById('vSub').textContent = 'Location verified. Verifying identity...';
        showMsg('ok', 'You are in the room.', 'bi bi-check-circle');
        setTimeout(function() { startBiometric(); }, 800);
    };

    var onSuccess = function(pos) {
        if (locationAccepted) return;
        console.log('GPS Success:', pos.coords.latitude, pos.coords.longitude, 'Accuracy:', pos.coords.accuracy + 'm');

        if (!validFreshPosition(pos)) return;
        if (pos.coords.accuracy < bestAccuracy) {
            bestAccuracy = pos.coords.accuracy;
            bestLocation = pos;
        }

        var candidatePos = pos;
        var evalAcc = pos.coords.accuracy;
        var clustered = false;
        var sampleCount = 1;

        var nowMs = Date.now();
        locationReadings = locationReadings.filter(function(r) {
            var age = nowMs - r.timestamp;
            return age >= -10000 && age <= 10000;
        });

        if (pos.coords.accuracy <= GPS_MAX_ACCEPTABLE_ACCURACY) {
            var normalized = window.GpsSampler
                ? window.GpsSampler.normalizeSample(pos)
                : { lat: pos.coords.latitude, lng: pos.coords.longitude, acc: pos.coords.accuracy, timestamp: Math.round(Number(pos.timestamp)) };
            if (normalized && !locationReadings.some(function(r) {
                return r.timestamp === normalized.timestamp && r.lat === normalized.lat && r.lng === normalized.lng;
            })) {
                locationReadings.push(normalized);
                locationReadings.sort(function(a, b) { return a.acc - b.acc; });
                if (locationReadings.length > 5) locationReadings.pop();
            }
        }
        if (window.GpsSampler) {
            bestEstimate = locationReadings.length
                ? window.GpsSampler.fuseCluster(locationReadings, { maxSpreadMeters: GPS_MAX_SPREAD_METERS })
                : null;
            if (bestEstimate) {
                candidatePos = bestEstimate.toGeolocationPosition();
                evalAcc = bestEstimate.acc;
                clustered = bestEstimate.clustered;
                sampleCount = bestEstimate.sampleCount;
            }
        }

        var isWithinBounds = false;
        if (RADIUS_METERS > 0 && CLASSROOM_LAT !== null && CLASSROOM_LNG !== null) {
            var rawDist = calculateDistance(candidatePos.coords.latitude, candidatePos.coords.longitude, CLASSROOM_LAT, CLASSROOM_LNG);
            isWithinBounds = isInsideArea(rawDist, evalAcc);
        } else {
            isWithinBounds = true;
        }

        if (isWithinBounds && clustered && sampleCount >= 2 && evalAcc <= GPS_MAX_ACCEPTABLE_ACCURACY) {
            var label = clustered ? 'Location confirmed (' + sampleCount + '-fix average)' : 'Location confirmed';
            acceptBestLocation(candidatePos, label);
            return;
        }

        if (pos.coords.accuracy <= GPS_MAX_FAST_ACCEPT) {
            // The first check may already have run before this fix arrived. A still phone can stay
            // silent afterwards, so check again instead of letting a good reading expire unused.
            if (fastFallbackTimer === null) {
                fastFallbackTimer = setTimeout(checkSettledLocation, GPS_FAST_FALLBACK_MS);
            }
            showMsg('info', 'Finding your exact place...', 'bi bi-info-circle');
            return;
        }

        showMsg('info', 'Weak signal. Move near a window...', 'bi bi-info-circle');
    };

    var onError = function(err) {
        if (locationAccepted) return;
        // Ignore transient POSITION_UNAVAILABLE (code 2) while the 15s watch timer is still running
        // so already-collected indoor samples are not wiped prematurely.
        if (err && err.code === 2 && locationTimeoutId !== null) {
            showMsg('info', 'Finding your location...', 'bi bi-info-circle');
            return;
        }
        clearGpsTimers();

        if (!geoRetryDowngraded && err && (err.code === 3 || err.code === 2) && !bestLocation) {
            geoRetryDowngraded = true;
            console.warn('Geolocation timed out without a fix; retrying...');
            showMsg('info', 'Location fix was not fast enough. Retrying...', 'bi bi-info-circle');
            requestLocation({ timeout: GPS_TIMEOUT_MS + 2500, enableHighAccuracy: true, maximumAge: 0 });
            return;
        }

        setIcon('#fef2f2', 'bi bi-geo-alt-fill', '#dc2626');
        document.getElementById('vTitle').textContent = 'Location Failed';
        var reason = '';
        switch(err.code) {
            case 1:
                reason = 'Location permission denied. Please allow location access and try again.';
                break;
            case 2:
                reason = 'Your phone could not find your place. Check that location is on.';
                break;
            case 3:
                reason = 'Location request timed out. Please try again.';
                break;
            default:
                reason = 'Location error occurred. Please try again.';
        }
        document.getElementById('vSub').textContent = reason;
        showMsg('err', reason + (geoRetryDowngraded ? ' (retry failed)' : ''), 'bi bi-exclamation-circle');
        var btn = document.getElementById('retryFpBtn');
        btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Retry Location Check';
        btn.onclick = function() { startGPS(); };
        btn.style.display = 'flex';
    };

    var checkSettledLocation = function() {
        fastFallbackTimer = null;
        if (locationAccepted) return;
        var fastNow = Date.now();
        locationReadings = locationReadings.filter(function(r) {
            var age = fastNow - r.timestamp;
            return age >= -10000 && age <= 10000;
        });
        bestEstimate = (window.GpsSampler && locationReadings.length)
            ? window.GpsSampler.fuseCluster(locationReadings, { maxSpreadMeters: GPS_MAX_SPREAD_METERS })
            : null;
        var fastCandidate = (bestEstimate && bestEstimate.consistent && bestEstimate.acc <= GPS_MAX_FAST_ACCEPT)
            ? bestEstimate.toGeolocationPosition()
            : (!window.GpsSampler && bestLocation && validFreshPosition(bestLocation) && bestLocation.coords.accuracy <= GPS_MAX_FAST_ACCEPT
                ? bestLocation
                : null);
        if (fastCandidate) {
            if (RADIUS_METERS > 0 && CLASSROOM_LAT !== null && CLASSROOM_LNG !== null) {
                var earlyDist = calculateDistance(fastCandidate.coords.latitude, fastCandidate.coords.longitude, CLASSROOM_LAT, CLASSROOM_LNG);
                if (isInsideArea(earlyDist, fastCandidate.coords.accuracy)) {
                    var fastLabel = (bestEstimate && bestEstimate.clustered)
                        ? 'Location confirmed (' + bestEstimate.sampleCount + '-fix average)'
                        : 'Location confirmed';
                    acceptBestLocation(fastCandidate, fastLabel);
                    return;
                }
                console.log('Fast fallback: location appears outside at 3s (' + Math.round(earlyDist) + 'm); continuing to watch for refined fix...');
            } else {
                acceptBestLocation(fastCandidate, 'Using best available location');
            }
        }
    };

    fastFallbackTimer = setTimeout(checkSettledLocation, GPS_FAST_FALLBACK_MS);
    locationWatcher = navigator.geolocation.watchPosition(onSuccess, onError, options);

    locationTimeoutId = setTimeout(function() {
        if (locationAccepted) return;
        clearGpsTimers();

        var timeoutNow = Date.now();
        var retainedReadings = locationReadings.filter(function(r) {
            var age = timeoutNow - r.timestamp;
            return age >= -10000 && age <= (GPS_TIMEOUT_MS + 2000);
        });
        locationReadings = retainedReadings.filter(function(r) {
            var age = timeoutNow - r.timestamp;
            return age >= -10000 && age <= 10000;
        });
        bestEstimate = (window.GpsSampler && locationReadings.length)
            ? window.GpsSampler.fuseCluster(locationReadings, { maxSpreadMeters: GPS_MAX_SPREAD_METERS })
            : null;

        if (bestEstimate && bestEstimate.consistent && bestEstimate.acc <= GPS_MAX_ACCEPTABLE_ACCURACY) {
            var timeoutLabel = bestEstimate.clustered
                ? 'Using ' + bestEstimate.sampleCount + '-fix average'
                : 'Location confirmed';
            acceptBestLocation(bestEstimate.toGeolocationPosition(), timeoutLabel);
            return;
        }
        if (!window.GpsSampler && bestLocation && validFreshPosition(bestLocation) && bestLocation.coords.accuracy <= GPS_MAX_ACCEPTABLE_ACCURACY) {
            acceptBestLocation(bestLocation, 'Location confirmed');
            return;
        }
        if (!bestEstimate && retainedReadings.length && window.GpsSampler) {
            // A consistent fix arrived early on a stationary phone (e.g., outside classroom / boundary overlap)
            // and timed out without a newer fix: classify its actual distance/boundary outcome instead of
            // misleadingly claiming "readings did not agree".
            var priorEstimate = window.GpsSampler.fuseCluster(retainedReadings, { maxSpreadMeters: GPS_MAX_SPREAD_METERS });
            if (priorEstimate && priorEstimate.consistent && priorEstimate.acc <= GPS_MAX_ACCEPTABLE_ACCURACY
                && RADIUS_METERS > 0 && CLASSROOM_LAT !== null && CLASSROOM_LNG !== null) {
                var priorDist = calculateDistance(priorEstimate.lat, priorEstimate.lng, CLASSROOM_LAT, CLASSROOM_LNG);
                if (!isInsideArea(priorDist, priorEstimate.acc)) {
                    if (isNearBoundary(priorDist, priorEstimate.acc) || priorDist <= RADIUS_METERS) {
                        showLocationUncertainError(priorDist, priorEstimate.acc);
                    } else {
                        showOutsideClassroomError(priorDist, RADIUS_METERS);
                    }
                    return;
                }
            }
        }
        if (!bestEstimate && bestLocation && Number.isFinite(bestAccuracy) && bestAccuracy > GPS_MAX_ACCEPTABLE_ACCURACY) {
            showWeakGpsError(bestAccuracy);
            return;
        }

        if (bestLocation || bestEstimate) {
            setIcon('#fef3c7', 'bi bi-geo-alt-fill', '#d97706');
            document.getElementById('vTitle').textContent = 'Location Not Stable Yet';
            document.getElementById('vSub').textContent = 'Your phone could not find your exact place.';
            showMsg('err', 'Move near a window, stay still and try again. If it keeps happening, tell your teacher.');
            var retryBtn = document.getElementById('retryFpBtn');
            retryBtn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Retry Location Check';
            retryBtn.onclick = function() { startGPS(); };
            retryBtn.style.display = 'flex';
            return;
        }

        onError({ code: 3 });
    }, GPS_TIMEOUT_MS);
}

async function submitAttendance(payload, signal, finishFaceDiagnostic = () => {}, prefetchedGps = null) {
    var token = QR_TOKEN;
    var isFace = (payload && payload.biometric_method === 'face');

    var requiresGps = GPS_VERIFICATION_ENABLED && RADIUS_METERS > 0;
    if (requiresGps) {
        if (!isFace) {
            document.getElementById('vTitle').textContent = 'Checking your location...';
            document.getElementById('vSub').textContent = 'Please stay still for a moment.';
        } else {
            setCameraStatus('Confirming your location…', 'pulsing');
            document.getElementById('faceLivenessStatus').textContent = 'Samples ready';
        }
    }

    var gpsMaxAgeMs = isFace ? 6000 : 10000;
    var freshResult = null;
    if (requiresGps) {
        if (prefetchedGps) {
            freshResult = await prefetchedGps;
        }
        if (!freshResult?.position || !validFreshPosition(freshResult.position, gpsMaxAgeMs)) {
            freshResult = await getFreshStablePosition(signal, { maxAgeMs: gpsMaxAgeMs });
        }
    }
    if (signal?.aborted) { finishFaceDiagnostic('cancelled'); return; }
    var freshPosition = freshResult?.position || null;

    if (requiresGps && (!freshPosition || !freshPosition.coords ||
        !validFreshPosition(freshPosition, gpsMaxAgeMs) ||
        !Number.isFinite(freshPosition.coords.latitude) ||
        !Number.isFinite(freshPosition.coords.longitude) ||
        Math.abs(freshPosition.coords.latitude) > 90 ||
        Math.abs(freshPosition.coords.longitude) > 180 ||
        (Math.abs(freshPosition.coords.latitude) < 0.0001 && Math.abs(freshPosition.coords.longitude) < 0.0001) ||
        !Number.isFinite(freshPosition.coords.accuracy) ||
        freshPosition.coords.accuracy <= 0 || freshPosition.coords.accuracy > GPS_MAX_ACCEPTABLE_ACCURACY)) {
        if (isFace) { finishFaceDiagnostic('error'); resetFaceSubmission(); }
        var failAcc = freshPosition?.coords?.accuracy ?? freshResult?.bestRawAccuracy;
        var failMsg = freshResult?.reason === 'permission_denied'
            ? 'Location is blocked. Allow it in your settings and try again.'
            : (freshResult?.reason === 'unstable'
                ? 'Your phone could not find your exact place. Hold still near a window and try again.'
                : null);
        showWeakGpsError(failAcc, failMsg);
        return;
    }

    var latitude = freshPosition ? freshPosition.coords.latitude : null;
    var longitude = freshPosition ? freshPosition.coords.longitude : null;
    var accuracy = freshPosition ? freshPosition.coords.accuracy : null;
    if (freshPosition) {
        document.getElementById('latInput').value = latitude;
        document.getElementById('lngInput').value = longitude;
        document.getElementById('accuracyInput').value = accuracy;
    }

    if (GPS_VERIFICATION_ENABLED && RADIUS_METERS > 0) {
        if (CLASSROOM_LAT === null || CLASSROOM_LNG === null) {
            if (isFace) resetFaceSubmission();
            showTeacherLocationMissingError();
            return;
        }
        var currentDistance = calculateDistance(latitude, longitude, CLASSROOM_LAT, CLASSROOM_LNG);
        if (!isInsideArea(currentDistance, accuracy)) {
            if (isFace) resetFaceSubmission();
            if (isNearBoundary(currentDistance, accuracy) || currentDistance <= RADIUS_METERS) showLocationUncertainError(currentDistance, accuracy);
            else showOutsideClassroomError(currentDistance, RADIUS_METERS);
            return;
        }
    }

    var devKey = (typeof window.getOrCreateDeviceKey === 'function')
        ? window.getOrCreateDeviceKey()
        : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');

    var dKeyEl = document.getElementById('deviceKeyInput');
    var dFpEl = document.getElementById('deviceFingerprintInput');
    if (dKeyEl && devKey) dKeyEl.value = devKey;
    if (dFpEl && devKey) dFpEl.value = devKey;

    var reqData = {
        token: token,
        latitude: latitude,
        longitude: longitude,
        accuracy: accuracy,
        location_timestamp_ms: freshPosition ? freshPosition.timestamp : null,
        location_is_mock: window.AndroidDeviceBridge?.isLocationMocked?.() === true,
        device_key: devKey,
        device_fingerprint: devKey
    };

    if (isFace) {
        reqData.biometric_method = 'face';
        reqData.face_challenge = payload.face_challenge;
        if (payload.frames_by_index) reqData.frames_by_index = payload.frames_by_index;
        else reqData.live_frames = payload.live_frames;
        if (payload.turn_frames) reqData.turn_frames = payload.turn_frames;
        if (payload.credential) reqData.credential = payload.credential;
    } else {
        reqData.credential = payload;
    }

    if (isFace) {
        setCameraStatus('Checking your samples…', 'pulsing');
        document.getElementById('faceLivenessStatus').textContent = 'Checking liveness and identity…';
    }
    var xhr2 = new XMLHttpRequest();
    xhr2.open('POST', __QR_CFG__.routes?.verifyComplete || '/qr/verify-complete', true);
    xhr2.withCredentials = true;
    xhr2.setRequestHeader('X-CSRF-TOKEN', getVerifyCsrfToken());
    xhr2.setRequestHeader('Content-Type', 'application/json');
    xhr2.setRequestHeader('Accept', 'application/json');
    xhr2.onload = function() {
        var response;
        try {
            response = JSON.parse(xhr2.responseText);
        } catch (e) {
            finishFaceDiagnostic('error');
            var fallbackErrMsg = xhr2.status === 419
                ? 'Your session expired. Refresh this page and try again.'
                : (xhr2.status === 429
                    ? 'Too many verification attempts. Wait a few seconds and try again.'
                    : 'Unable to read server response. Please try again.');
            if (isFace) handleFaceError(fallbackErrMsg, null, xhr2.status !== 419);
            else showFpError(fallbackErrMsg);
            return;
        }

        finishFaceDiagnostic(xhr2.status === 200 && response?.success
            ? (response.face_verified ? 'verified' : 'already_recorded')
            : (xhr2.status >= 500 ? 'error' : 'rejected'));
        if (response && response.gps_config) {
            syncGeofenceConfig(response.gps_config);
        }

        if (xhr2.status === 200 && response.success) {
            fingerprintInProgress = false;
            try { sessionStorage.removeItem('sf_presence_none_until'); } catch (_) {}

            setStep(4);

            if (isFace) {
                var oval = document.getElementById('faceOvalGuide');
                if (oval) oval.className = 'face-oval-guide matched';
                var checkEl = document.getElementById('faceSuccessCheck');
                if (checkEl) checkEl.style.display = 'flex';
                var laser = document.getElementById('faceLaserLine');
                if (laser) laser.style.display = 'none';

                document.getElementById('faceLivenessStatus').textContent = response.face_verified ? 'Liveness passed' : 'Attendance already recorded';
                setCameraStatus(response.face_verified ? 'Liveness and identity verified' : 'Attendance already recorded', '');
                showMsg('ok', response.face_verified ? 'Attendance recorded.' : 'Attendance was already recorded.');

                stopCamera();
                setTimeout(function() {
                    window.location.href = response.redirect || '/home';
                }, 250);
            } else {
                var isVerifiedFp = Boolean(window.DevicePasskeys?.fingerprintAvailable?.());
                setIcon('#f0fdf4', isVerifiedFp ? 'bi bi-fingerprint' : 'bi bi-shield-check', '#16a34a');
                document.getElementById('vTitle').textContent = 'Identity Verified';
                document.getElementById('vSub').textContent = 'Clocking you in now...';
                showMsg('ok', isVerifiedFp ? 'Fingerprint verified.' : 'Identity verified.', 'bi bi-check-circle');
                window.location.href = response.redirect || '/home';
            }
            return;
        }

        if (response.error_type === 'teacher_location_unavailable') {
            if (isFace) resetFaceSubmission();
            showTeacherLocationMissingError();
            return;
        }

        if (response.error_type === 'unreliable_gps' || response.error_type === 'location_required') {
            if (isFace) resetFaceSubmission();
            showWeakGpsError(response.accuracy || accuracy, response.message);
            return;
        }

        if (response.error_type === 'location_uncertain') {
            if (isFace) resetFaceSubmission();
            showLocationUncertainError(response.distance, response.accuracy || accuracy, null, response.message);
            return;
        }

        if (response.error_type === 'stale_location' || response.error_type === 'location_jump_review') {
            if (isFace) resetFaceSubmission();
            showLocationUncertainError(response.distance, accuracy, response.error_type === 'stale_location'
                ? 'Location Reading Expired'
                : 'Location Verification Needed', response.message);
            return;
        }

        if (response.error_type === 'geofence_or_session_changed') {
            if (isFace) resetFaceSubmission();
            showLocationUncertainError(null, null, 'Session Settings Updated', response.message || 'Your teacher changed the class location. Tap Retry Location Check to continue.');
            return;
        }

        if (response.error_type === 'outside_classroom') {
            if (isFace) resetFaceSubmission();
            showOutsideClassroomError(response.distance || 0, response.radius || RADIUS_METERS);
            return;
        }

        if (isFace) {
            handleFaceError(response.message || 'Face verification failed. Please try again.', response.code,
                response.code === 'FACE_VERIFICATION_BUSY');
        } else if (faceInsteadOf(response)) {
            showFaceInstead(faceInsteadOf(response));
        } else {
            showFpError(response.message || 'Clock-in failed. Please try again.', scanAgainLink(response.code));
        }
    };
    xhr2.onerror = function() {
        finishFaceDiagnostic('error');
        if (isFace) handleFaceError('No internet. Check your connection and try again.', null, true);
        else showFpError('No internet. Check your connection and try again.');
    };
    xhr2.onabort = function() {
        finishFaceDiagnostic('cancelled');
        fingerprintInProgress = false;
        faceSubmitting = false;
    };
    xhr2.timeout = 35000;
    xhr2.ontimeout = xhr2.onerror;
    signal?.addEventListener('abort', () => xhr2.abort(), { once: true });
    xhr2.send(JSON.stringify(reqData));
}

function startBiometric() {
    var selector = document.getElementById('methodSelector');
    if (selector) selector.style.display = 'flex';

    // The face check was fine and only the place was not. No need to scan again.
    if (canSendAgain()) {
        sendFaceCheck();
        return;
    }

    // Never automatically invoke a biometric prompt without explicit user interaction.
    if (ACTIVE_METHOD === 'face' && HAS_FACE_METHOD) {
        showFaceIntro();
    } else if (HAS_FINGERPRINT) {
        showFingerprintReady();
    } else if (HAS_FACE_METHOD) {
        showFaceIntro();
    } else {
        showMsg('err', 'No biometric method is registered on your account. Register a device in Settings or ask your teacher for help.');
    }
}

function switchMethod(method) {
    if (faceSubmitting || fingerprintInProgress) return;
    ACTIVE_METHOD = method;

    var btnFace = document.getElementById('btnMethodFace');
    var btnFp = document.getElementById('btnMethodFp');
    [[btnFace, 'face'], [btnFp, 'fingerprint']].forEach(([button, name]) => {
        button?.classList.toggle('active', method === name);
        button?.setAttribute('aria-pressed', String(method === name));
    });
    ['faceSetupOption', 'fingerprintSetupOption'].forEach(id => {
        const option = document.getElementById(id);
        if (option) option.style.display = 'none';
    });

    hideMsg();
    if (method === 'face' ? !HAS_FACE_METHOD : !HAS_FINGERPRINT) {
        showMethodSetup(method);
    } else if (method === 'face') {
        fingerprintController?.abort();
        document.getElementById('retryFpBtn').style.display = 'none';
        document.getElementById('vIcon').style.display = 'none';
        document.getElementById('vTitle').style.display = 'none';
        document.getElementById('vSub').style.display = 'none';
        showFaceIntro();
    } else {
        stopCamera();
        document.getElementById('faceScanArea').style.display = 'none';
        showFingerprintReady();
    }
}

function showMethodSetup(method) {
    const face = method === 'face';
    fingerprintController?.abort();
    stopCamera();
    const scanArea = document.getElementById('faceScanArea');
    if (scanArea) scanArea.style.display = 'none';
    document.getElementById('retryFpBtn').style.display = 'none';
    revealStatusHeader();
    setIcon('rgba(96, 165, 250, 0.16)', face ? 'bi bi-person-bounding-box' : 'bi bi-fingerprint', '#60a5fa');
    document.getElementById('vTitle').textContent = face ? 'No face saved yet' : 'No fingerprint saved yet';
    document.getElementById('vSub').textContent = face
        ? 'Set up your face to use it for check-in.'
        : 'Set up your fingerprint to use it for check-in.';
    const option = document.getElementById(face ? 'faceSetupOption' : 'fingerprintSetupOption');
    if (option) option.style.display = 'block';
}

// The server decides this too; here it saves the student a fingerprint that would be refused.
function fingerprintNeedsFace() {
    if (!HAS_FACE_METHOD) return null;
    if (__QR_CFG__.fingerprintFaceReason) return ['Show your face this time', __QR_CFG__.fingerprintFaceReason];
    if (__QR_CFG__.fingerprintAppOnly && window.AndroidDeviceBridge?.isNativeApp?.() !== true) {
        return ['Fingerprint works in the app', __QR_CFG__.fingerprintAppOnlyText];
    }
    return null;
}

// The server may refuse a fingerprint that the page still offered.
function faceInsteadOf(response) {
    if (!HAS_FACE_METHOD) return null;
    return response.code === 'FACE_REQUIRED' ? ['Show your face this time', response.message]
        : response.code === 'FINGERPRINT_APP_ONLY' ? ['Fingerprint works in the app', response.message] : null;
}

function scanAgainLink(code) {
    const href = __QR_CFG__.routes?.scan;
    return code === 'SCAN_EXPIRED' && href ? { href, label: 'Scan the code again' } : undefined;
}

function showFaceInstead([title, text]) {
    fingerprintController?.abort();
    fingerprintInProgress = false;
    stopCamera();
    revealStatusHeader();
    hideMsg();
    setIcon('rgba(96, 165, 250, 0.16)', 'bi bi-person-bounding-box', '#60a5fa');
    document.getElementById('vTitle').textContent = title;
    document.getElementById('vSub').textContent = text;
    const btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-person-bounding-box" aria-hidden="true"></i> Use my face';
    btn.onclick = () => switchMethod('face');
    btn.style.display = 'flex';
}

async function showFingerprintReady() {
    const faceInstead = fingerprintNeedsFace();
    if (faceInstead) {
        showFaceInstead(faceInstead);
        return;
    }
    fingerprintController?.abort();
    fingerprintInProgress = false;
    stopCamera();
    var scanArea = document.getElementById('faceScanArea');
    if (scanArea) scanArea.style.display = 'none';
    document.getElementById('vIcon').style.display = 'flex';
    document.getElementById('vTitle').style.display = 'block';
    document.getElementById('vSub').style.display = 'block';
    hideMsg();

    var btn = document.getElementById('retryFpBtn');
    setSpinner();
    document.getElementById('vTitle').textContent = 'Checking device compatibility';
    document.getElementById('vSub').textContent = 'Verifying whether this device supports platform authentication…';
    btn.style.display = 'none';

    var capability = await (window.DevicePasskeys?.check('get') || { available: false, reason: 'unsupported' });
    if (ACTIVE_METHOD !== 'fingerprint') return;

    if (!capability.available) {
        setIcon('#fef3c7', 'bi bi-exclamation-triangle', '#d97706');
        document.getElementById('vTitle').textContent = 'Device Authentication Unavailable';
        document.getElementById('vSub').textContent = window.DevicePasskeys?.message(capability, 'get')
            || 'This device or browser does not support built-in fingerprint verification.';
        showMsg('err', (HAS_FACE_METHOD
            ? 'Tap Face above or ask your teacher for assistance.'
            : 'Ask your teacher for an approved check-in fallback.'), 'bi bi-info-circle');
        btn.style.display = 'none';
        return;
    }

    var modality = window.DevicePasskeys?.authModality?.(capability);
    var isNativeFp = modality === 'fingerprint_only';
    var isWebPasskey = modality === 'device_passkey';
    // The Android app offers this on phones that also have face unlock. Its prompt accepts only
    // biometrics Android rates as strong, never the screen lock, so it asks for more than the browser does.
    var isAppBiometric = modality === 'device_biometric' && capability.androidBridge === true;
    if (!isNativeFp && !isWebPasskey && !isAppBiometric) {
        setIcon('#fef3c7', 'bi bi-exclamation-triangle', '#d97706');
        document.getElementById('vTitle').textContent = 'Fingerprint Verification Unavailable';
        document.getElementById('vSub').textContent = (window.DevicePasskeys?.fingerprintUnavailableReason?.(capability)
            || 'Fingerprint-only verification is unavailable on this device.').replace(/\s*Sign in with your password instead\.$/, '');
        showMsg('err', HAS_FACE_METHOD
            ? 'Tap Face above or ask your teacher to mark your attendance.'
            : 'Ask your teacher to mark your attendance.', 'bi bi-info-circle');
        btn.style.display = 'none';
        return;
    }

    setIcon('rgba(52, 211, 153, 0.14)', 'bi bi-fingerprint', '#34d399');
    document.getElementById('vTitle').textContent = 'Ready for Fingerprint Verification';
    document.getElementById('vSub').textContent = isAppBiometric
        ? 'Tap the button below, then follow the prompt on your phone.'
        : capability.disclaimer
        || 'Tap the button below to verify with your registered fingerprint.';
    btn.innerHTML = '<i class="bi bi-fingerprint"></i> Verify fingerprint';
    btn.onclick = function() { doFingerprint(false); };
    btn.style.display = 'flex';
}

let faceGuidanceModulePromise = null;
function loadFaceGuidance() {
    if (!FACE_GUIDANCE_URL) return Promise.reject(new Error('Face detection assets are not available.'));
    if (!faceGuidanceModulePromise) {
        faceGuidanceModulePromise = import(FACE_GUIDANCE_URL).catch(err => {
            faceGuidanceModulePromise = null;
            throw err;
        });
    }
    return faceGuidanceModulePromise;
}

function warmFaceGuidance() {
    if (!FACE_GUIDANCE_URL) return;
    loadFaceGuidance().then(mod => mod?.warmupDetector?.()).catch(() => {});
}

// Start fetching & compiling MediaPipe WASM/TFLite while GPS check runs (no camera access).
if (HAS_FACE_METHOD && FACE_GUIDANCE_URL && __QR_CFG__.pageStatus !== 'setup') {
    if (typeof window.requestIdleCallback === 'function') {
        window.requestIdleCallback(warmFaceGuidance, { timeout: 1500 });
    } else {
        setTimeout(warmFaceGuidance, 150);
    }
}

function showFaceIntro() {
    fingerprintController?.abort();
    stopCamera();
    warmFaceGuidance();
    document.getElementById('faceScanArea').style.display = 'block';
    document.getElementById('faceAttendanceNotice').hidden = false;
    document.getElementById('faceCapturePanel').hidden = true;
    document.getElementById('btnCancelFace').hidden = true;
    document.getElementById('btnRetryFace').hidden = true;
    document.getElementById('retryFpBtn').style.display = 'none';
    ['vIcon', 'vTitle', 'vSub'].forEach(id => document.getElementById(id).style.display = 'none');
    hideMsg();
}

async function startFaceScan() {
    if (faceSubmitting) return;
    const faceDiagnosticStartedAt = performance.now();
    let finishFaceDiagnostic = () => {};
    showFaceIntro();
    unsentFaceCheck = null;
    const attempt = new AbortController();
    faceAttempt = attempt;
    const { signal } = attempt;
    const video = document.getElementById('faceCameraVideo');
    const progress = document.getElementById('faceCaptureProgress');
    const progressLabel = document.getElementById('faceProgressLabel');
    const instruction = document.getElementById('facePoseInstruction');
    const confirmation = document.getElementById('faceCaptureConfirmation');
    const status = document.getElementById('faceLivenessStatus');
    document.getElementById('faceAttendanceNotice').hidden = true;
    document.getElementById('faceCapturePanel').hidden = false;
    document.getElementById('btnCancelFace').hidden = false;
    const ovalGuide = document.getElementById('faceOvalGuide');
    if (ovalGuide) {
        ovalGuide.className = 'face-oval-guide';
        ovalGuide.dataset.state = 'invalid';
    }
    document.getElementById('faceSuccessCheck').style.display = 'none';
    progress.max = 5;
    progress.value = 0;
    progressLabel.textContent = '0/5 samples captured';
    confirmation.textContent = '';
    instruction.textContent = 'Show your face to the camera.';
    status.textContent = 'Liveness check pending';
    setCameraStatus('Starting camera…', 'adjust');
    const startupTimeout = setTimeout(() => {
        if (signal.aborted) return;
        handleFaceError(activeStream ? 'Loading took too long. Check your connection and try again.'
            : 'The camera took too long to start. Check that the camera is allowed, then try again.');
    }, 30000);
    signal.addEventListener('abort', () => clearTimeout(startupTimeout), { once: true });

    try {
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error('This browser cannot open the camera. Use device verification or ask your teacher for help.');
        }

        // Overlap camera initialization, MediaPipe detector startup, and challenge fetch.
        const devKey = typeof window.getOrCreateDeviceKey === 'function' ? window.getOrCreateDeviceKey() : '';
        const guidanceReady = loadFaceGuidance().then(async mod => {
            finishFaceDiagnostic = mod.beginFaceVerificationDiagnostic?.('attendance', faceDiagnosticStartedAt) || (() => {});
            if (signal.aborted) finishFaceDiagnostic('cancelled');
            else signal.addEventListener('abort', () => finishFaceDiagnostic('cancelled'), { once: true });
            return {
                guidance: mod,
                detector: await (typeof mod.acquireDetector === 'function' ? mod.acquireDetector() : mod.createDetector()),
            };
        });
        const optionsReady = fetch(__QR_CFG__.routes?.verifyOptions || '/qr/verify-options', {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: {
                'X-CSRF-TOKEN': getVerifyCsrfToken(),
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                ...(devKey ? { 'X-Device-Key': devKey, 'X-Device-Fingerprint': devKey } : {}),
            },
            body: JSON.stringify({ token: QR_TOKEN, biometric_method: 'face' }),
        }).then(async response => ({
            response,
            options: await response.json().catch(() => ({})),
            optionsIssuedAt: performance.now(),
        }));
        guidanceReady.catch(() => {});
        optionsReady.catch(() => {});

        const cameraStartedAt = performance.now();
        const stream = await window.FaceCameraCapture.open();
        const cameraInitMs = performance.now() - cameraStartedAt;
        if (signal.aborted) {
            stream.getTracks().forEach(track => track.stop());
            return;
        }
        activeStream = stream;
        if (document.hidden) throw new Error('The camera paused. Start a new check.');
        video.srcObject = stream;
        stream.getVideoTracks().forEach(track => track.addEventListener('ended', () => {
            if (!signal.aborted) handleFaceError('The camera was disconnected. Try again or use device verification.');
        }, { once: true }));
        await Promise.all([video.play(), window.FaceCameraCapture.requestContinuousAutofocus(stream.getVideoTracks?.()[0])]);
        window.FaceCameraCapture.fitPreview?.(video);
        signal.throwIfAborted();
        faceLighting?.start(stream, {
            video,
            stage: video?.parentElement,
            surround: video?.closest?.('.v-card, .qr-verify-card'),
        });
        setCameraStatus('Preparing face detection…', 'searching');

        const [{ guidance, detector }, { response, options, optionsIssuedAt }] = await Promise.all([guidanceReady, optionsReady]);
        signal.throwIfAborted();
        clearTimeout(startupTimeout);
        if (options.gps_config) syncGeofenceConfig(options.gps_config);
        const challenge = options.face_challenge;
        if (!response.ok || !challenge?.id || challenge.poses?.length !== 5 || !challenge.expires_in) {
            throw Object.assign(new Error(options.message || 'Unable to start the camera check. Please scan the QR again.'), { refusal: options.code });
        }
        const chunkUrl = __QR_CFG__.routes?.verifyFaceChunk || null;
        const streamer = (chunkUrl && typeof guidance.createChunkStreamer === 'function')
            ? guidance.createChunkStreamer({
                url: chunkUrl,
                signal,
                headers: {
                    'X-CSRF-TOKEN': getVerifyCsrfToken(),
                    ...(devKey ? { 'X-Device-Key': devKey, 'X-Device-Fingerprint': devKey } : {}),
                },
                buildBody: framesByIndex => ({
                    token: QR_TOKEN,
                    face_challenge: challenge.id,
                    frames_by_index: framesByIndex,
                }),
            })
            : null;
        const frames = await guidance.captureSequence({
            video,
            controlsAfter: video.parentElement,
            lighting: faceLighting,
            cameraInitMs,
            canvas: document.getElementById('faceCaptureCanvas'),
            detector,
            poses: challenge.poses,
            // The same hands-free scan as sign-in. The stricter one starts over at every small shake of a hand-held phone.
            livenessMode: true,
            quickCapture: true,
            getReadyMs: 3000,
            allowManual: false,
            confirmReview: false,
            signal,
            expiresIn: challenge.expires_in,
            startedAt: optionsIssuedAt,
            onGuide(message, state, direction) {
                const ovalState = state === 'valid' || state === 'detected' || state === 'review' ? 'valid'
                    : state === 'adjust' ? 'adjust' : 'invalid';
                if (ovalGuide) ovalGuide.dataset.state = ovalState;
                if (instruction.textContent !== direction) instruction.textContent = direction;
                setCameraStatus(message, ovalState);
            },
            onProgress(count) {
                progress.value = count;
                progressLabel.textContent = count + '/5 samples captured';
                if (ovalGuide && count >= 5) ovalGuide.dataset.state = 'complete';
                confirmation.textContent = count ? 'Sample ' + count + ' of 5 validated.' : '';
            },
            onChunk: frames => streamer?.enqueue(0, frames),
            onReset: () => streamer?.abort(),
            streamer,
        });
        signal.throwIfAborted();
        const turnFrames = challenge.turns?.length ? await guidance.captureHeadTurns({
            video,
            canvas: document.getElementById('faceCaptureCanvas'),
            turns: challenge.turns,
            signal,
            expiresIn: challenge.expires_in,
            startedAt: optionsIssuedAt,
            onGuide(message, state, done, side) {
                if (ovalGuide) ovalGuide.dataset.state = state;
                const direction = done ? 'Hold on…' : side ? 'Turn toward the arrow and hold.' : 'Look straight at the camera.';
                if (instruction.textContent !== direction) instruction.textContent = direction;
                setCameraStatus(message, state);
            },
            onProgress(done, total) {
                progress.max = total;
                progress.value = done;
                progressLabel.textContent = done + '/' + total + ' head turns';
                confirmation.textContent = done ? 'Turn ' + done + ' of ' + total + ' done.' : '';
            },
        }) : null;
        signal.throwIfAborted();
        closeFaceStream();
        let credential = null;
        if (['fingerprint', 'fingerprint_and_device'].includes(FACE_ADDITIONAL_FACTOR)) {
            setCameraStatus('Confirm with your registered device.', 'pulsing');
            credential = await window.DevicePasskeys.verifyFingerprint({ ...options, timeout: 20000 }, signal);
        }
        signal.throwIfAborted();
        faceSubmitting = true;
        document.getElementById('btnCancelFace').hidden = true;
        document.querySelectorAll('#methodSelector button').forEach(button => button.disabled = true);
        status.textContent = 'Preparing samples…';
        // Measure fresh location in parallel with remaining chunk upload and minimum ticket age.
        const prefetchedGps = (GPS_VERIFICATION_ENABLED && RADIUS_METERS > 0)
            ? getFreshStablePosition(signal, { maxAgeMs: 6000 }).catch(() => null)
            : null;
        // Waits until the ticket is old enough: the server refuses a scan that is finished too soon.
        const framePayload = await guidance.buildFaceLoginPayload({
            frames, streamer, startedAt: optionsIssuedAt, minElapsedMs: challenge.min_elapsed_ms, signal,
        });
        // The server waits 45 seconds longer than the page's own limit (FaceAttendanceChallenge::SEND_SECONDS).
        unsentFaceCheck = {
            until: optionsIssuedAt + (Number(challenge.expires_in) + 35) * 1000,
            payload: {
                biometric_method: 'face',
                face_challenge: challenge.id,
                ...framePayload,
                ...(turnFrames ? { turn_frames: turnFrames } : {}),
                credential,
            },
        };
        await submitAttendance(unsentFaceCheck.payload, signal, finishFaceDiagnostic, prefetchedGps);
    } catch (error) {
        finishFaceDiagnostic(signal.aborted ? 'cancelled' : 'error');
        if (!signal.aborted) {
            const message = error.name === 'NotAllowedError'
                ? 'Camera or device permission was declined. Try again or ask your teacher for help.'
                : (error instanceof TypeError ? 'The camera check could not connect. Try again or use device verification.' : error.message);
            handleFaceError(message || 'The camera check could not start. Try again or use device verification.', error.refusal);
        }
    }
}

// A finished face check that has not been accepted or refused yet, because of the internet or the location.
var unsentFaceCheck = null;
function canSendAgain() {
    return Boolean(unsentFaceCheck) && performance.now() < unsentFaceCheck.until;
}

async function sendFaceCheck() {
    const attempt = new AbortController();
    stopCamera();
    faceAttempt = attempt;
    faceSubmitting = true;
    ['vIcon', 'vTitle', 'vSub'].forEach(id => document.getElementById(id).style.display = 'none');
    document.getElementById('retryFpBtn').style.display = 'none';
    document.getElementById('faceScanArea').style.display = 'block';
    document.getElementById('faceAttendanceNotice').hidden = true;
    document.getElementById('faceCapturePanel').hidden = false;
    ['btnCancelFace', 'btnRetryFace'].forEach(id => document.getElementById(id).hidden = true);
    document.querySelectorAll('#methodSelector button').forEach(button => button.disabled = true);
    hideMsg();
    setCameraStatus('Sending your face check…', 'pulsing');
    try {
        await submitAttendance(unsentFaceCheck.payload, attempt.signal);
    } catch (_) {
        if (!attempt.signal.aborted) handleFaceError('The face check could not be sent. Try again.', null, true);
    }
}

function showSendAgain(message) {
    revealStatusHeader();
    setIcon('#fef3c7', 'bi bi-wifi-off', '#d97706');
    document.getElementById('vTitle').textContent = 'Not Sent Yet';
    document.getElementById('vSub').textContent = 'Your face check is saved for a moment. You do not need to scan again.';
    showMsg('err', message);
    const btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Send again';
    btn.onclick = () => canSendAgain() ? sendFaceCheck()
        : handleFaceError('Too much time passed. Start a new scan.');
    btn.style.display = 'flex';
}

function closeFaceStream() {
    faceLighting?.stop();
    activeStream?.getTracks().forEach(track => track.stop());
    activeStream = null;
    const video = document.getElementById('faceCameraVideo');
    if (video) video.srcObject = null;
    const canvas = document.getElementById('faceCaptureCanvas');
    if (canvas) canvas.width = 0;
}

function stopCamera() {
    faceAttempt?.abort();
    faceAttempt = null;
    closeFaceStream();
}

function setCameraStatus(text, state) {
    const message = document.getElementById('cameraStatusText');
    if (message && message.textContent !== text) message.textContent = text;
    const dot = document.getElementById('cameraStatusDot');
    const nextClass = 'status-dot ' + (state || '');
    if (dot && dot.className !== nextClass) dot.className = nextClass;
}

function resetFaceSubmission() {
    faceSubmitting = false;
    stopCamera();
    document.getElementById('btnCancelFace').hidden = true;
    document.getElementById('btnRetryFace').hidden = false;
    document.querySelectorAll('#methodSelector button').forEach(button => button.disabled = false);
}

// `unsent`: the server gave no answer about this check, so it can be sent once more.
function handleFaceError(message, code, unsent = false) {
    resetFaceSubmission();
    if (unsent && canSendAgain()) {
        showSendAgain(message);
        return;
    }
    unsentFaceCheck = null;
    document.getElementById('faceScanArea').style.display = 'block';
    document.getElementById('retryFpBtn').style.display = 'none';
    ['vIcon', 'vTitle', 'vSub'].forEach(id => document.getElementById(id).style.display = 'none');
    // The camera cannot help here, so do not offer it.
    document.getElementById('btnRetryFace').hidden = ['SCAN_EXPIRED', 'CLASS_ENDED', 'FACE_ATTEMPTS_EXHAUSTED'].includes(code);
    // The next scan asks for what this one was missing.
    if (code) faceGuidanceModulePromise?.then(mod => mod.noteScanResult?.(code)).catch(() => {});
    const oval = document.getElementById('faceOvalGuide');
    if (oval) {
        oval.className = 'face-oval-guide mismatch';
        oval.dataset.state = 'invalid';
    }
    document.getElementById('faceLivenessStatus').textContent = ({
        LIVENESS_FAILED: 'Liveness check failed',
        LIVENESS_UNCERTAIN: 'Liveness inconclusive',
        HEAD_TURN_FAILED: 'Head turns not confirmed',
        HEAD_TURN_REQUIRED: 'Head turns not confirmed',
        LIVE_POSE_MISMATCH: 'Face positioning needs adjustment',
        BIOMETRIC_MISMATCH: 'Face did not match.',
        IDENTITY_UNCERTAIN: 'Face match inconclusive.',
        SCAN_EXPIRED: 'Scan the code again',
        CLASS_ENDED: 'Check-in is closed',
        FACE_ATTEMPTS_EXHAUSTED: 'Please wait',
    })[code] || 'Camera check incomplete';
    setCameraStatus('Camera check unsuccessful', 'err');
    showMsg('err', message, undefined, scanAgainLink(code));
}

window.addEventListener('pagehide', function () {
    stopCamera();
    if (faceGuidanceModulePromise) {
        faceGuidanceModulePromise.then(mod => mod?.disposeDetector?.()).catch(() => {});
    }
});
document.addEventListener('visibilitychange', function () {
    if (document.hidden && faceAttempt && activeStream && !faceSubmitting) {
        handleFaceError('The camera paused when you left this page. Start a new check to continue.');
    }
});
window.addEventListener('pageshow', function (event) {
    if (event.persisted && ACTIVE_METHOD === 'face' && HAS_FACE_METHOD) {
        if (faceSubmitting) resetFaceSubmission();
        showFaceIntro();
    }
});
async function doFingerprint() {
    if (fingerprintInProgress) return;
    fingerprintController?.abort();
    const controller = new AbortController();
    fingerprintController = controller;
    const signal = controller.signal;
    fingerprintInProgress = true;
    unsentFaceCheck = null;
    stopCamera();
    const scanArea = document.getElementById('faceScanArea');
    if (scanArea) scanArea.style.display = 'none';
    document.getElementById('vIcon').style.display = 'flex';
    document.getElementById('vTitle').style.display = 'block';
    document.getElementById('vSub').style.display = 'block';
    document.getElementById('retryFpBtn').style.display = 'none';
    setSpinner();
    document.getElementById('vTitle').textContent = 'Verify your fingerprint';
    document.getElementById('vSub').textContent = 'Preparing your device prompt…';
    hideMsg();

    let lookupTimer;
    try {
        const capability = await window.DevicePasskeys.check('get');
        if (signal.aborted) return;
        if (!capability.available) {
            showFpError(window.DevicePasskeys.message(capability, 'get') || 'Device verification is unavailable on this browser.');
            return;
        }
        lookupTimer = setTimeout(() => {
            controller.abort();
            showFpError('The verification request timed out. Check your connection and try again.');
        }, 15000);
        const devKey = window.getOrCreateDeviceKey?.() || localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '';
        const response = await fetch(__QR_CFG__.routes?.verifyOptions || '/qr/verify-options', {
            method: 'POST', credentials: 'same-origin', signal,
            headers: { 'X-CSRF-TOKEN': getVerifyCsrfToken(), 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ token: QR_TOKEN, device_key: devKey, device_fingerprint: devKey })
        });
        const opts = await response.json().catch(() => ({}));
        if (opts.gps_config) syncGeofenceConfig(opts.gps_config);
        clearTimeout(lookupTimer);
        if (signal.aborted) return;
        if (!response.ok || !opts.success || !opts.challenge) {
            if (faceInsteadOf(opts)) showFaceInstead(faceInsteadOf(opts));
            else showFpError(opts.message || 'Could not start verification for this attendance session. Try again or scan the current QR code.', scanAgainLink(opts.code));
            return;
        }
        var scanButton = document.getElementById('retryFpBtn');
        var requestScan = async function() {
            if (signal.aborted) return;
            fingerprintInProgress = true;
            scanButton.style.display = 'none';
            document.getElementById('vTitle').textContent = 'Awaiting device verification';
            document.getElementById('vSub').textContent = 'Follow the native biometric or screen-lock prompt shown by your device.';
            try {
                var credentialData = await window.DevicePasskeys.verifyFingerprint(opts, signal);
                if (signal.aborted) return;
                setIcon('#f0fdf4', 'bi bi-shield-check', '#16a34a');
                document.getElementById('vTitle').textContent = 'Validating on server';
                document.getElementById('vSub').textContent = 'Confirming your cryptographic verification and recording attendance…';
                document.getElementById('credentialInput').value = JSON.stringify(credentialData);
                await submitAttendance(credentialData, signal);
            } catch (err) {
                if (signal.aborted) return;
                var classified = window.DevicePasskeys?.classifyError
                    ? window.DevicePasskeys.classifyError(err, 'verify')
                    : { message: 'Device verification could not finish. Try again.' };
                var extraAction = err.name === 'NotFoundError'
                    ? { href: __QR_CFG__.routes?.fingerprintSetup || '/settings/biometrics/fingerprint', label: 'Register this device' }
                    : (['NotAllowedError', 'InvalidStateError'].includes(err.name)
                        ? { href: __QR_CFG__.routes?.fingerprintSetup || '/settings/biometrics/fingerprint', label: 'Manage registered devices' }
                        : null);
                showFpError(classified.message, extraAction);
            }
        };
        if (window.DevicePasskeys.needsTap('get', opts)) {
            var readyAt = performance.now();
            fingerprintInProgress = false;
            document.getElementById('vTitle').textContent = 'Ready to verify';
            document.getElementById('vSub').textContent = 'Tap below to open your device authentication prompt.';
            scanButton.textContent = 'Open device prompt';
            scanButton.style.display = 'flex';
            scanButton.onclick = function() {
                if (performance.now() - readyAt >= 45000) doFingerprint();
                else requestScan();
            };
        } else {
            requestScan();
        }
    } catch (error) {
        if (!signal.aborted) showFpError('Could not prepare the fingerprint prompt. Check your connection and try again.');
    } finally {
        clearTimeout(lookupTimer);
    }
}

window.addEventListener('pageshow', event => {
    if (event.persisted && fingerprintController?.signal.aborted && ACTIVE_METHOD === 'fingerprint') {
        showFpError('The previous fingerprint check ended. Start a new check to continue.');
    }
});

function submitForm(msg) {
    revealStatusHeader();
    setIcon('#fef2f2', 'bi bi-exclamation-circle', '#dc2626');
    document.getElementById('vTitle').textContent = 'Unable to Clock In';
    document.getElementById('vSub').textContent = msg;
    showMsg('err', msg, 'bi bi-exclamation-circle');
}

function showTeacherLocationMissingError() {
    resetBiometricStateForGps();
    revealStatusHeader();
    setIcon('#fef3c7', 'bi bi-laptop', '#d97706');
    document.getElementById('vTitle').textContent = 'Teacher Location Unavailable';
    document.getElementById('vSub').textContent = 'Reference location for this session has not been set.';
    showMsg('err', "The teacher's laptop location is not available for this session. Please ask your teacher to enable location on their laptop.", 'bi bi-exclamation-triangle-fill');
    var btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Refresh Page';
    btn.onclick = function() { window.location.reload(); };
    btn.style.display = 'flex';
}

function showWeakGpsError(acc, customMessage) {
    resetBiometricStateForGps();
    revealStatusHeader();
    setIcon('#fef2f2', 'bi bi-geo', '#dc2626');
    document.getElementById('vTitle').textContent = 'Weak Location Signal';
    var numericAcc = Number(acc);
    if (!customMessage && window.GpsSampler && window.GpsSampler.locationAdvice) {
        customMessage = window.GpsSampler.locationAdvice(numericAcc) || undefined;
    }
    document.getElementById('vSub').textContent = customMessage || 'Your phone cannot find your exact place.';
    showMsg('err', customMessage || 'Turn on precise location and Wi-Fi, move near a window and try again. If it keeps happening, tell your teacher.', 'bi bi-exclamation-triangle-fill');
    var btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Retry Location Check';
    btn.onclick = function() { startGPS(); };
    btn.style.display = 'flex';
}

function showLocationUncertainError(dist, accuracy, customTitle, customMessage) {
    resetBiometricStateForGps();
    revealStatusHeader();
    setIcon('#fef3c7', 'bi bi-geo-alt-fill', '#d97706');
    document.getElementById('vTitle').textContent = customTitle || 'Location Needs Another Check';
    var numericDist = Number(dist);
    var message = customMessage || (!Number.isFinite(numericDist) || numericDist <= RADIUS_METERS
        ? 'Your phone cannot find your exact place in here. Move near a window, stay still and try again. If it keeps happening, tell your teacher.'
        : 'Your phone shows you about ' + Math.round(numericDist) + ' m from the room. You must be within ' + RADIUS_METERS + ' m. Go inside, stay still and try again. If you are already in the room, tell your teacher.');
    document.getElementById('vSub').textContent = 'You are not checked in yet.';
    showMsg('err', message, 'bi bi-exclamation-triangle-fill');
    var btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Retry Location Check';
    btn.onclick = function() { startGPS(); };
    btn.style.display = 'flex';
}

function showOutsideClassroomError(dist, limit) {
    resetBiometricStateForGps();
    revealStatusHeader();
    setIcon('#fef2f2', 'bi bi-geo-alt-fill', '#dc2626');
    document.getElementById('vTitle').textContent = 'Failed to Scan';
    const away = window.GpsSampler?.distanceText(dist) ?? Math.round(dist) + ' m';
    const message = 'You are ' + away + ' from the room' + (Math.round(dist) >= 1000 ? ' in a straight line' : '')
        + '. You must be within ' + limit + ' m. If you are already in the room, ask your teacher to check its place on the map.';
    document.getElementById('vSub').textContent = 'You are outside the classroom (' + away + ' away).';
    showMsg('err', message, 'bi bi-x-circle-fill');
    var btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Retry Location Check';
    btn.onclick = function() { startGPS(); };
    btn.style.display = 'flex';

    showOutsideRangePopup({
        distance: dist,
        radius: limit,
        message: message
    });
}

function showOutsideRangePopup(data) {
    const modal = document.getElementById('outsideRangePopupModal');
    if (!modal) return;

    const rawDist = (data.distance !== undefined && data.distance !== null) ? Number(data.distance) : 
                    ((data.dist !== undefined && data.dist !== null) ? Number(data.dist) : null);
    const rawRadius = (data.radius !== undefined && data.radius !== null) ? Number(data.radius) : 
                      ((data.limit !== undefined && data.limit !== null) ? Number(data.limit) : 50);

    const dist = (rawDist !== null && !isNaN(rawDist)) ? Math.round(rawDist) : null;
    const radius = !isNaN(rawRadius) ? Math.round(rawRadius) : 25;

    const distEl = document.getElementById('outsideRangeDetectedDist');
    const radEl = document.getElementById('outsideRangeAllowedRadius');
    const msgEl = document.getElementById('outsideRangeMessage');

    if (distEl) distEl.textContent = dist !== null ? (window.GpsSampler?.distanceText(rawDist) ?? dist + ' m') : 'Out of range';
    if (radEl) radEl.textContent = radius + ' m';
    if (msgEl && data.message) {
        msgEl.textContent = data.message;
    }

    modal.style.display = 'flex';
    modal.querySelector?.('button')?.focus({ preventScroll: true });
    modal.onkeydown = (event) => { if (event.key === 'Escape') closeOutsideRangePopup(); };
    if (window.triggerHaptic) window.triggerHaptic('error');
}

function closeOutsideRangePopup() {
    const modal = document.getElementById('outsideRangePopupModal');
    if (modal) modal.style.display = 'none';
}

function retryScanFromOutsidePopup() {
    closeOutsideRangePopup();
    startGPS();
}

function showFpError(msg, actionLink) {
    fingerprintInProgress = false; // Reset the flag on error
    revealStatusHeader();
    setIcon('#fef2f2', 'bi bi-fingerprint', '#dc2626');
    document.getElementById('vTitle').textContent = 'Fingerprint Verification Required';
    document.getElementById('vSub').textContent = 'You must verify your fingerprint to clock in.';
    showMsg('err', msg, 'bi bi-exclamation-circle', actionLink);
    var btn = document.getElementById('retryFpBtn');
    btn.innerHTML = '<i class="bi bi-fingerprint"></i> Try fingerprint again';
    btn.onclick = function() { doFingerprint(); };
    btn.style.display = 'flex';
}