/**
 * Offline Attendance Module
 * ─────────────────────────
 * IndexedDB-based offline attendance recording with automatic sync.
 * Only available to authenticated teachers.
 *
 * Usage:
 *   OfflineAttendance.init({ csrfToken, teacherId });
 *   OfflineAttendance.saveRecord({ ... });
 *   OfflineAttendance.syncNow();
 */
(function(window) {
    'use strict';

    const DB_NAME = 'offline_attendance_db';
    const DB_VERSION = 2;
    const STORE_RECORDS = 'pending_records';
    const STORE_ROSTER = 'roster_cache';
    const SYNC_ENDPOINT = '/teacher/offline-attendance/sync';
    const ROSTER_ENDPOINT = '/teacher/offline-attendance/roster';
    const PING_ENDPOINT = '/api/ping';
    const BATCH_SIZE = 20;
    const PING_TIMEOUT_MS = 10000;       // Tolerate slower local / cold-start responses
    const PING_INTERVAL_MS = 30000;      // Check connectivity every 30s while tab is visible
    const INITIAL_PING_DELAY_MS = 2500;  // Avoid racing initial dashboard requests
    const OFFLINE_FAILURE_THRESHOLD = 2; // Require 2 consecutive failed probes before marking offline
    const RETRY_BASE_MS = 30000;         // 30s base retry
    const MAX_RETRY_MS = 300000;         // 5 min max
    const SYNCED_RETENTION_DAYS = 7;     // Auto-clean synced records after 7 days

    let db = null;
    let csrfToken = '';
    let teacherId = null;
    // Start aligned with the browser's online signal, then verify with the server probe.
    let connectionState = (typeof navigator !== 'undefined' && navigator.onLine === false) ? 'offline' : 'online'; // 'online' | 'offline' | 'syncing'
    let pingTimer = null;
    let initialPingTimer = null;
    let syncTimer = null;
    let connectivityRetryAttempt = 0;
    let consecutivePingFailures = 0;
    let isSyncing = false;
    let initialized = false;

    // ──────────────────────────────────────────────
    //  IndexedDB Setup
    // ──────────────────────────────────────────────
    function openDB() {
        return new Promise(function(resolve, reject) {
            if (db) { resolve(db); return; }
            var request = indexedDB.open(DB_NAME, DB_VERSION);
            request.onupgradeneeded = function(e) {
                var database = e.target.result;
                if (!database.objectStoreNames.contains(STORE_RECORDS)) {
                    var store = database.createObjectStore(STORE_RECORDS, { keyPath: 'local_id', autoIncrement: true });
                    store.createIndex('sync_status', 'sync_status', { unique: false });
                    store.createIndex('subject_code', 'subject_code', { unique: false });
                    store.createIndex('date', 'date', { unique: false });
                    store.createIndex('created_at', 'created_at', { unique: false });
                }
                // Version 1 cached rosters by subject code alone. Their owner
                // cannot be recovered, so discard that cache during upgrade.
                if (database.objectStoreNames.contains(STORE_ROSTER)) {
                    database.deleteObjectStore(STORE_ROSTER);
                }
                database.createObjectStore(STORE_ROSTER, { keyPath: 'cache_key' });
            };
            request.onsuccess = function(e) {
                db = e.target.result;
                resolve(db);
            };
            request.onerror = function(e) {
                console.error('[OfflineAttendance] IndexedDB error:', e.target.error);
                reject(e.target.error);
            };
        });
    }

    // ──────────────────────────────────────────────
    //  Record CRUD
    // ──────────────────────────────────────────────
    function saveBatch(recordsList) {
        return openDB().then(function(database) {
            return new Promise(function(resolve, reject) {
                if (!recordsList || recordsList.length === 0) {
                    resolve([]);
                    return;
                }
                var tx = database.transaction(STORE_RECORDS, 'readwrite');
                var store = tx.objectStore(STORE_RECORDS);
                var reqAll = store.getAll();
                reqAll.onsuccess = function() {
                    var existingRecords = reqAll.result || [];
                    var saved = [];

                    recordsList.forEach(function(record) {
                        var targetSubject = String(record.subject_code || '').toUpperCase();
                        var targetDate = String(record.date || '');
                        var targetUserId = String(record.user_id || '');
                        var tid = record.teacher_id || teacherId;

                        var existing = existingRecords.find(function(r) {
                            return (r.sync_status === 'pending' || r.sync_status === 'failed') &&
                                String(r.teacher_id || '') === String(tid || '') &&
                                String(r.user_id) === targetUserId &&
                                String(r.subject_code || '').toUpperCase() === targetSubject &&
                                String(r.date) === targetDate;
                        });

                        var data;
                        if (existing) {
                            data = Object.assign({}, existing, record, {
                                teacher_id: tid || existing.teacher_id,
                                sync_status: 'pending',
                                updated_at: new Date().toISOString(),
                            });
                            store.put(data);
                        } else {
                            data = Object.assign({}, record, {
                                teacher_id: tid,
                                sync_status: 'pending',
                                sync_attempts: 0,
                                sync_error: null,
                                created_at: new Date().toISOString(),
                                updated_at: new Date().toISOString(),
                            });
                            var addReq = store.add(data);
                            addReq.onsuccess = function(e) {
                                data.local_id = e.target.result;
                            };
                        }
                        saved.push(data);
                    });

                    tx.oncomplete = function() {
                        resolve(saved);
                        updateUI();
                        dispatchEvent('offline-attendance-saved', saved);
                    };
                    tx.onerror = function() { reject(tx.error); };
                    tx.onabort = function() { reject(tx.error || new Error('Offline batch save interrupted.')); };
                };
                reqAll.onerror = function() { reject(reqAll.error); };
            });
        });
    }

    function saveRecord(record) {
        return saveBatch([record]).then(function(savedList) {
            return savedList[0];
        });
    }

    function getPendingRecords() {
        return openDB().then(function(database) {
            return new Promise(function(resolve, reject) {
                var tx = database.transaction(STORE_RECORDS, 'readonly');
                var store = tx.objectStore(STORE_RECORDS);
                var index = store.index('sync_status');
                var req = index.getAll('pending');
                req.onsuccess = function() {
                    var list = req.result || [];
                    if (teacherId) {
                        resolve(list.filter(function(rec) {
                            return String(rec.teacher_id) === String(teacherId);
                        }));
                    } else {
                        resolve(list);
                    }
                };
                req.onerror = function() { reject(req.error); };
            });
        });
    }

    function getFailedRecords() {
        return openDB().then(function(database) {
            return new Promise(function(resolve, reject) {
                var tx = database.transaction(STORE_RECORDS, 'readonly');
                var store = tx.objectStore(STORE_RECORDS);
                var index = store.index('sync_status');
                var req = index.getAll('failed');
                req.onsuccess = function() {
                    var list = req.result || [];
                    if (teacherId) {
                        resolve(list.filter(function(rec) {
                            return String(rec.teacher_id) === String(teacherId);
                        }));
                    } else {
                        resolve(list);
                    }
                };
                req.onerror = function() { reject(req.error); };
            });
        });
    }

    function getPendingCount() {
        return Promise.all([getPendingRecords(), getFailedRecords()]).then(function(results) {
            return results[0].length + results[1].length;
        });
    }

    function getAutomaticSyncRecords() {
        return Promise.all([getPendingRecords(), getFailedRecords()]).then(function(results) {
            return results[0].concat(results[1].filter(function(record) {
                // Records from an older queue schema remain retryable by default.
                return record.sync_retryable !== false;
            }));
        });
    }

    function updateRecordStatus(localId, status, error, retryable, requiresAuthentication) {
        return openDB().then(function(database) {
            return new Promise(function(resolve, reject) {
                var tx = database.transaction(STORE_RECORDS, 'readwrite');
                var store = tx.objectStore(STORE_RECORDS);
                var req = store.get(localId);
                req.onsuccess = function() {
                    var rec = req.result;
                    if (!rec) { resolve(null); return; }
                    rec.sync_status = status;
                    rec.updated_at = new Date().toISOString();
                    rec.sync_error = error || null;
                    if (status === 'failed') {
                        rec.sync_attempts = (rec.sync_attempts || 0) + 1;
                        rec.sync_retryable = retryable !== false;
                        rec.sync_requires_auth = requiresAuthentication === true;
                    }
                    if (status === 'synced') {
                        rec.synced_at = new Date().toISOString();
                        rec.sync_retryable = false;
                        rec.sync_requires_auth = false;
                    }
                    var putReq = store.put(rec);
                    putReq.onsuccess = function() { resolve(rec); };
                    putReq.onerror = function() { reject(putReq.error); };
                };
                req.onerror = function() { reject(req.error); };
            });
        });
    }

    function restoreAuthenticationBlockedRecords() {
        return getFailedRecords().then(function(records) {
            return Promise.all(records.filter(function(record) {
                return record.sync_requires_auth === true;
            }).map(function(record) {
                return updateRecordStatus(record.local_id, 'failed', record.sync_error, true, false);
            }));
        });
    }

    function cleanupSyncedRecords() {
        var cutoff = new Date();
        cutoff.setDate(cutoff.getDate() - SYNCED_RETENTION_DAYS);

        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_RECORDS, 'readwrite');
                var store = tx.objectStore(STORE_RECORDS);
                var index = store.index('sync_status');
                var req = index.openCursor('synced');
                var count = 0;
                req.onsuccess = function(e) {
                    var cursor = e.target.result;
                    if (cursor) {
                        var rec = cursor.value;
                        if (rec.synced_at && new Date(rec.synced_at) < cutoff) {
                            cursor.delete();
                            count++;
                        }
                        cursor.continue();
                    } else {
                        if (count > 0) console.log('[OfflineAttendance] Cleaned', count, 'old synced records');
                        resolve(count);
                    }
                };
                req.onerror = function() { resolve(0); };
            });
        });
    }

    // ──────────────────────────────────────────────
    //  Connectivity Detection
    // ──────────────────────────────────────────────
    function checkServerReachable() {
        var timeoutId = null;
        var signal;
        if (typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function') {
            signal = AbortSignal.timeout(PING_TIMEOUT_MS);
        } else if (typeof AbortController !== 'undefined') {
            var controller = new AbortController();
            signal = controller.signal;
            timeoutId = setTimeout(function() { controller.abort(); }, PING_TIMEOUT_MS);
        }

        return fetch(PING_ENDPOINT + '?_t=' + Date.now(), {
            method: 'GET',
            cache: 'no-store',
            signal: signal,
        }).then(function(resp) {
            if (timeoutId) clearTimeout(timeoutId);
            return Boolean(resp && resp.status > 0 && resp.status < 500);
        }).catch(function() {
            if (timeoutId) clearTimeout(timeoutId);
            return false;
        });
    }

    function setConnectionState(newState) {
        var old = connectionState;
        connectionState = newState;
        if (old !== newState) {
            updateUI();
            dispatchEvent('offline-attendance-connection', { state: newState, previous: old });
        }
    }

    function handleReachabilityResult(reachable, triggerAutoSync) {
        if (reachable) {
            consecutivePingFailures = 0;
            if (connectionState !== 'online') {
                setConnectionState('online');
            }
            if (triggerAutoSync) {
                triggerSync(false);
            }
            return;
        }

        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            consecutivePingFailures = OFFLINE_FAILURE_THRESHOLD;
            setConnectionState('offline');
            return;
        }

        consecutivePingFailures += 1;
        if (consecutivePingFailures >= OFFLINE_FAILURE_THRESHOLD && connectionState !== 'offline') {
            setConnectionState('offline');
        }
    }

    function runConnectivityProbe(triggerAutoSync) {
        return checkServerReachable().then(function(reachable) {
            handleReachabilityResult(reachable, triggerAutoSync);
            return reachable;
        });
    }

    function startConnectivityMonitor() {
        window.addEventListener('online', function() {
            consecutivePingFailures = 0;
            runConnectivityProbe(true);
        });

        window.addEventListener('offline', function() {
            consecutivePingFailures = OFFLINE_FAILURE_THRESHOLD;
            setConnectionState('offline');
        });

        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', function() {
                if (!document.hidden && !isSyncing) {
                    runConnectivityProbe(connectionState === 'offline');
                }
            });
        }

        // Periodic ping only while tab is visible and not actively syncing
        if (pingTimer) clearInterval(pingTimer);
        pingTimer = setInterval(function() {
            if (isSyncing || (typeof document !== 'undefined' && document.hidden)) return;
            runConnectivityProbe(connectionState === 'offline');
        }, PING_INTERVAL_MS);

        if (initialPingTimer) clearTimeout(initialPingTimer);
        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            setConnectionState('offline');
            runConnectivityProbe(true);
        } else {
            initialPingTimer = setTimeout(function() {
                initialPingTimer = null;
                runConnectivityProbe(true);
            }, INITIAL_PING_DELAY_MS);
        }
    }

    // ──────────────────────────────────────────────
    //  Sync Engine
    // ──────────────────────────────────────────────
    function triggerSync(includePermanentFailures) {
        if (isSyncing) return;
        syncPendingRecords(includePermanentFailures === true);
    }

    function syncPendingRecords(includePermanentFailures) {
        if (isSyncing) return Promise.resolve();
        isSyncing = true;

        return Promise.all([getPendingRecords(), getFailedRecords()])
            .then(function(results) {
                var failedRecords = includePermanentFailures ? results[1] : results[1].filter(function(record) {
                    return record.sync_retryable !== false;
                });
                var allPending = results[0].concat(failedRecords);
                if (allPending.length === 0) {
                    isSyncing = false;
                    setConnectionState((typeof navigator !== 'undefined' && navigator.onLine === false) ? 'offline' : 'online');
                    return;
                }

                setConnectionState('syncing');

                // Process in batches
                var batches = [];
                for (var i = 0; i < allPending.length; i += BATCH_SIZE) {
                    batches.push(allPending.slice(i, i + BATCH_SIZE));
                }

                return processBatches(batches, 0);
            })
            .catch(function(err) {
                console.error('[OfflineAttendance] Sync error:', err);
                isSyncing = false;
                setConnectionState('offline');
                scheduleRetry();
            });
    }

    function processBatches(batches, index) {
        if (index >= batches.length) {
            isSyncing = false;
            runConnectivityProbe(false);
            updateUI();
            cleanupSyncedRecords();
            scheduleRetry();
            return Promise.resolve();
        }

        var batch = batches[index];
        var payload = batch.map(function(rec) {
            return {
                local_id: rec.local_id,
                subject_code: rec.subject_code,
                subject_name: rec.subject_name || '',
                user_id: rec.user_id,
                status: rec.status,
                date: rec.date,
                time: rec.time || '',
            };
        });

        return fetch(SYNC_ENDPOINT, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({ records: payload }),
        })
        .then(function(resp) {
            if (!resp.ok) {
                var responseError = new Error('Server returned ' + resp.status);
                responseError.retryable = resp.status >= 500 || [408, 425, 429].indexOf(resp.status) !== -1;
                responseError.requiresAuthentication = [401, 419].indexOf(resp.status) !== -1;
                throw responseError;
            }
            return resp.json();
        })
        .then(function(data) {
            if (!data.success) {
                var responseError = new Error(data.message || 'Sync failed');
                responseError.retryable = true;
                throw responseError;
            }
            connectivityRetryAttempt = 0;

            var syncedCount = 0;
            var skippedCount = 0;
            var failedCount = Array.isArray(data.failed) ? data.failed.length : 0;

            // Mark synced
            var promises = [];
            if (data.synced) {
                data.synced.forEach(function(s) {
                    if (s.local_id) {
                        syncedCount++;
                        promises.push(updateRecordStatus(s.local_id, 'synced', null));
                    }
                });
            }
            // Mark skipped as synced (they already exist on server)
            if (data.skipped) {
                data.skipped.forEach(function(s) {
                    if (s.local_id) {
                        skippedCount++;
                        promises.push(updateRecordStatus(s.local_id, 'synced', 'Skipped: ' + (s.reason || '')));
                    }
                });
            }
            // Mark failed
            if (data.failed) {
                data.failed.forEach(function(f) {
                    if (f.local_id) {
                        promises.push(updateRecordStatus(f.local_id, 'failed', f.reason || 'Unknown error', f.retryable !== false));
                    }
                });
            }

            return Promise.all(promises).then(function() {
                if (syncedCount > 0 || skippedCount > 0 || failedCount > 0) {
                    dispatchEvent('offline-attendance-synced', {
                        count: syncedCount,
                        skipped: skippedCount,
                        failed: failedCount,
                        summary: data.summary,
                    });
                    var firstFailureReason = data.failed && data.failed.length ? data.failed[0].reason : '';
                    showSyncToast(syncedCount, skippedCount, failedCount, firstFailureReason);
                }
                return processBatches(batches, index + 1);
            });
        })
        .catch(function(err) {
            console.error('[OfflineAttendance] Batch sync failed:', err);
            // Preserve all unsent records and distinguish transient transport
            // errors from responses that require the teacher to resolve them.
            var affectedRecords = batch.slice();
            if (err.retryable === false) {
                for (var remainingIndex = index + 1; remainingIndex < batches.length; remainingIndex++) {
                    affectedRecords = affectedRecords.concat(batches[remainingIndex]);
                }
            }
            var failPromises = affectedRecords.map(function(rec) {
                return updateRecordStatus(rec.local_id, 'failed', err.message, err.retryable !== false, err.requiresAuthentication === true);
            });
            return Promise.all(failPromises).then(function() {
                isSyncing = false;
                if (err.retryable === false) {
                    setConnectionState('online');
                    updateUI();
                } else {
                    setConnectionState('offline');
                    scheduleRetry();
                }
            });
        });
    }

    function scheduleRetry() {
        if (syncTimer) clearTimeout(syncTimer);
        getAutomaticSyncRecords().then(function(records) {
            if (records.length === 0) return;
            var attempts = records.reduce(function(max, record) {
                return Math.max(max, Number(record.sync_attempts) || 0);
            }, connectivityRetryAttempt);
            var exponent = Math.min(Math.max(attempts - 1, 0), 4);
            var backoff = Math.min(RETRY_BASE_MS * Math.pow(2, exponent), MAX_RETRY_MS);
            var delay = Math.min(Math.round(backoff * (0.75 + Math.random() * 0.5)), MAX_RETRY_MS);
            console.log('[OfflineAttendance] Scheduling retry in', Math.round(delay / 1000), 's');
            syncTimer = setTimeout(function() {
                syncTimer = null;
                runConnectivityProbe(true).then(function(reachable) {
                    if (reachable) {
                        connectivityRetryAttempt = 0;
                    } else {
                        connectivityRetryAttempt++;
                        scheduleRetry();
                    }
                });
            }, delay);
        }).catch(function(err) {
            console.warn('[OfflineAttendance] Unable to inspect retry queue:', err);
        });
    }

    // ──────────────────────────────────────────────
    //  Roster Cache (for offline class lists)
    // ──────────────────────────────────────────────
    function fetchAndCacheRoster() {
        if (!initialized) return Promise.resolve(null);
        return fetch(ROSTER_ENDPOINT, {
            method: 'GET',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
        .then(function(resp) { return resp.json(); })
        .then(function(data) {
            if (!data.success || !data.subjects) return;
            return openDB().then(function(database) {
                var tx = database.transaction(STORE_ROSTER, 'readwrite');
                var store = tx.objectStore(STORE_ROSTER);
                data.subjects.forEach(function(s) {
                    store.put(Object.assign({}, s, {
                        teacher_id: teacherId,
                        cache_key: String(teacherId) + ':' + s.code.toUpperCase(),
                    }));
                });
            });
        })
        .catch(function(err) {
            console.warn('[OfflineAttendance] Roster fetch failed:', err);
        });
    }

    function getCachedRoster(overrideTeacherId) {
        if (!initialized) return Promise.resolve([]);
        var tid = overrideTeacherId || teacherId;
        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_ROSTER, 'readonly');
                var store = tx.objectStore(STORE_ROSTER);
                var req = store.getAll();
                req.onsuccess = function() {
                    var list = req.result || [];
                    if (tid) {
                        var filtered = list.filter(function(subject) {
                            return String(subject.teacher_id) === String(tid);
                        });
                        resolve(filtered);
                    } else {
                        resolve(list);
                    }
                };
                req.onerror = function() { resolve([]); };
            });
        });
    }

    function getCachedSubject(code, overrideTeacherId) {
        if (!initialized) return Promise.resolve(null);
        var tid = overrideTeacherId || teacherId;
        return openDB().then(function(database) {
            return new Promise(function(resolve) {
                var tx = database.transaction(STORE_ROSTER, 'readonly');
                var store = tx.objectStore(STORE_ROSTER);
                var key = (tid ? String(tid) : '') + ':' + code.toUpperCase();
                var req = store.get(key);
                req.onsuccess = function() {
                    if (req.result) {
                        resolve(req.result);
                    } else if (tid) {
                        resolve(null);
                    } else {
                        var allReq = store.getAll();
                        allReq.onsuccess = function() {
                            var match = (allReq.result || []).find(function(s) {
                                return String(s.code).toUpperCase() === String(code).toUpperCase();
                            });
                            resolve(match || null);
                        };
                        allReq.onerror = function() { resolve(null); };
                    }
                };
                req.onerror = function() { resolve(null); };
            });
        });
    }

    // ──────────────────────────────────────────────
    //  UI: Floating Status Indicator
    // ──────────────────────────────────────────────
    function injectStatusUI() {
        if (document.body && document.body.dataset && document.body.dataset.isOfflinePage === 'true') {
            return;
        }
        if (document.getElementById('offlineAttendanceStatus')) return;

        var html = '' +
            '<div id="offlineAttendanceStatus" class="oa-status-wrap" style="display:none;">' +
                '<div class="oa-status-pill" id="oaStatusPill">' +
                    '<span class="oa-status-dot" id="oaStatusDot"></span>' +
                    '<span class="oa-status-label" id="oaStatusLabel">Online</span>' +
                    '<span class="oa-pending-badge" id="oaPendingBadge" style="display:none;">0</span>' +
                '</div>' +
                '<button type="button" class="oa-sync-btn" id="oaSyncBtn" title="Sync Now" style="display:none;">' +
                    '<i class="bi bi-arrow-repeat"></i>' +
                '</button>' +
            '</div>';

        var container = document.createElement('div');
        container.innerHTML = html;
        document.body.appendChild(container.firstElementChild);

        // Sync button click
        var syncBtn = document.getElementById('oaSyncBtn');
        if (syncBtn) {
            syncBtn.addEventListener('click', function(e) {
                e.preventDefault();
                if (!isSyncing) triggerSync(true);
            });
        }

        // Inject styles
        if (!document.getElementById('oaStatusStyles')) {
            var style = document.createElement('style');
            style.id = 'oaStatusStyles';
            style.textContent = getStatusCSS();
            document.head.appendChild(style);
        }
    }

    function getStatusCSS() {
        return '' +
            '.oa-status-wrap{position:fixed;bottom:calc(88px + env(safe-area-inset-bottom,16px));right:16px;z-index:99990;display:flex;align-items:center;gap:8px;animation:oaSlideIn .35s cubic-bezier(.16,1,.3,1)}' +
            '@keyframes oaSlideIn{from{transform:translateY(20px);opacity:0}to{transform:translateY(0);opacity:1}}' +
            '@keyframes oaSpin{to{transform:rotate(360deg)}}' +
            '.oa-status-pill{display:flex;align-items:center;gap:8px;padding:8px 14px;background:rgba(30,21,21,.94);border:1px solid rgba(212,175,55,.28);border-radius:99px;backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);box-shadow:0 8px 24px rgba(0,0,0,.38);cursor:default;transition:all .25s ease;user-select:none}' +
            '.oa-status-pill:hover{border-color:rgba(212,175,55,.48);box-shadow:0 8px 30px rgba(0,0,0,.48)}' +
            '.oa-status-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0;transition:background .3s}' +
            '.oa-status-dot.online{background:#22c55e;box-shadow:0 0 8px #22c55e}' +
            '.oa-status-dot.offline{background:#ef4444;box-shadow:0 0 8px #ef4444;animation:oaPulse 2s infinite}' +
            '.oa-status-dot.syncing{background:#f59e0b;box-shadow:0 0 8px #f59e0b;animation:oaPulse 1s infinite}' +
            '@keyframes oaPulse{0%,100%{opacity:1}50%{opacity:.4}}' +
            '.oa-status-label{font-size:.78rem;font-weight:700;color:#faf8f5;letter-spacing:.3px}' +
            '.oa-pending-badge{min-width:20px;height:20px;display:flex;align-items:center;justify-content:center;padding:0 6px;background:linear-gradient(135deg,#ef4444,#dc2626);color:#fff;font-size:0.75rem;font-weight:800;border-radius:99px;box-shadow:0 2px 8px rgba(239,68,68,.45)}' +
            '.oa-sync-btn{width:36px;height:36px;border-radius:50%;background:rgba(212,175,55,.15);border:1px solid rgba(212,175,55,.35);color:#d4af37;display:flex;align-items:center;justify-content:center;cursor:pointer;transition:all .2s;font-size:.95rem}' +
            '.oa-sync-btn:hover{background:rgba(212,175,55,.28);transform:scale(1.08)}' +
            '.oa-sync-btn.spinning i{animation:oaSpin .8s linear infinite}' +
            '.oa-sync-toast{position:fixed;top:20px;left:50%;transform:translateX(-50%) translateY(-60px);padding:12px 22px;border-radius:14px;font-size:.85rem;font-weight:700;z-index:100001;display:flex;align-items:center;gap:10px;background:rgba(22,163,74,.95);color:#fff;border:1px solid rgba(255,255,255,.2);box-shadow:0 10px 30px rgba(0,0,0,.5);transition:transform .4s cubic-bezier(.16,1,.3,1),opacity .3s;opacity:0;pointer-events:none}' +
            '.oa-sync-toast.warning{background:rgba(180,83,9,.97)}' +
            '.oa-sync-toast.error{background:rgba(185,28,28,.97)}' +
            '.oa-sync-toast.show{transform:translateX(-50%) translateY(0);opacity:1}' +
            /* Offline attendance form banner */
            '.oa-offline-banner{display:flex;align-items:center;gap:10px;padding:12px 16px;background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.35);border-radius:12px;color:#fbbf24;font-size:.82rem;font-weight:600;margin-bottom:16px;animation:oaSlideIn .3s ease}' +
            '.oa-offline-banner i{font-size:1.1rem}' +
            '.oa-offline-banner.success{background:rgba(34,197,94,.12);border-color:rgba(34,197,94,.35);color:#86efac}';
    }

    function updateUI() {
        var statusWrap = document.getElementById('offlineAttendanceStatus');
        var dot = document.getElementById('oaStatusDot');
        var label = document.getElementById('oaStatusLabel');
        var badge = document.getElementById('oaPendingBadge');
        var syncBtn = document.getElementById('oaSyncBtn');

        if (!statusWrap) return;

        // Update dot and label
        if (dot) {
            dot.className = 'oa-status-dot ' + connectionState;
        }
        if (label) {
            var labels = { online: 'Online', offline: 'Offline', syncing: 'Syncing...' };
            label.textContent = labels[connectionState] || 'Online';
        }
        if (syncBtn) {
            syncBtn.classList.toggle('spinning', connectionState === 'syncing');
        }

        // Update badge
        getPendingCount().then(function(count) {
            if (badge) {
                badge.textContent = count;
                badge.style.display = count > 0 ? 'flex' : 'none';
            }
            if (syncBtn) {
                syncBtn.style.display = count > 0 ? 'flex' : 'none';
            }
            // Show the whole status bar if offline or has pending
            if (statusWrap) {
                statusWrap.style.display = (connectionState !== 'online' || count > 0) ? 'flex' : 'none';
            }
        });
    }

    function showSyncToast(count, skippedCount, failedCount, firstFailureReason) {
        var existing = document.getElementById('oaSyncToast');
        if (existing) existing.remove();

        var toast = document.createElement('div');
        toast.id = 'oaSyncToast';
        toast.className = 'oa-sync-toast' + (failedCount ? ' error' : (skippedCount ? ' warning' : ''));
        var parts = [];
        if (count > 0) parts.push(count + ' attendance record' + (count !== 1 ? 's' : '') + ' synced.');
        if (skippedCount > 0) parts.push(skippedCount + ' already had verified server records and were left unchanged.');
        if (failedCount > 0) {
            var reason = String(firstFailureReason || 'Sync failed.').slice(0, 160);
            parts.push(failedCount + ' need attention (' + reason + '); their data is still saved on this device.');
        }
        toast.textContent = parts.join(' ');
        document.body.appendChild(toast);

        requestAnimationFrame(function() {
            requestAnimationFrame(function() {
                toast.classList.add('show');
            });
        });

        setTimeout(function() {
            toast.classList.remove('show');
            setTimeout(function() { toast.remove(); }, 400);
        }, 4000);

        // Haptic feedback
        if (!failedCount && !skippedCount && window.triggerHaptic) window.triggerHaptic('success');
    }

    // ──────────────────────────────────────────────
    //  Service Worker Background Sync
    // ──────────────────────────────────────────────
    function registerBackgroundSync() {
        if ('serviceWorker' in navigator && 'SyncManager' in window) {
            navigator.serviceWorker.ready.then(function(registration) {
                return registration.sync.register('sync-offline-attendance');
            }).catch(function(err) {
                console.warn('[OfflineAttendance] Background Sync registration failed:', err);
            });
        }
    }

    // ──────────────────────────────────────────────
    //  Event Helpers
    // ──────────────────────────────────────────────
    function dispatchEvent(name, detail) {
        try {
            window.dispatchEvent(new CustomEvent(name, { detail: detail }));
        } catch(e) {}
    }

    // ──────────────────────────────────────────────
    //  Classroom Form Interception
    // ──────────────────────────────────────────────
    function interceptClassroomForm(formEl, subjectCode, subjectName) {
        if (!initialized) return;
        if (!formEl || formEl.dataset.oaIntercepted) return;
        formEl.dataset.oaIntercepted = 'true';

        formEl.addEventListener('submit', function(e) {
            if (connectionState === 'online') return; // Let normal submission happen

            e.preventDefault();
            e.stopPropagation();

            var formData = new FormData(formEl);
            var date = formData.get('date');
            var attendance = {};

            // Parse attendance[user_id] = status from form data
            for (var pair of formData.entries()) {
                var match = pair[0].match(/^attendance\[(\d+)\]$/);
                if (match) {
                    attendance[match[1]] = pair[1];
                }
            }

            if (!date || Object.keys(attendance).length === 0) {
                if (window.showPremiumToast) {
                    window.showPremiumToast('Please select a date and mark attendance.', 'error');
                }
                return;
            }

            // Like the online form: only today's marks get a time, because nobody knows when a student arrived on an earlier day.
            var now = new Date();
            var today = [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
            var time = date === today ? now.toTimeString().substring(0, 8) : null;

            var promises = [];
            Object.keys(attendance).forEach(function(userId) {
                // Try to get student name from the form
                var studentRow = formEl.querySelector('[data-student-id="' + userId + '"]');
                var studentName = studentRow ? (studentRow.dataset.studentName || '') : '';
                var studentNumber = studentRow ? (studentRow.dataset.studentNumber || '') : '';

                promises.push(saveRecord({
                    subject_code: subjectCode,
                    subject_name: subjectName || '',
                    user_id: parseInt(userId),
                    student_name: studentName,
                    student_number: studentNumber,
                    status: attendance[userId],
                    date: date,
                    time: time,
                }));
            });

            Promise.all(promises).then(function(records) {
                registerBackgroundSync();
                if (window.showPremiumToast) {
                    window.showPremiumToast('✓ ' + records.length + ' attendance records saved offline. Will sync when online.', 'success');
                }
                // Show banner
                showOfflineBanner(formEl, records.length);
            }).catch(function(err) {
                console.error('[OfflineAttendance] Save error:', err);
                if (window.showPremiumToast) {
                    window.showPremiumToast('Failed to save offline records: ' + err.message, 'error');
                }
            });
        });
    }

    function showOfflineBanner(formEl, count) {
        var existing = formEl.parentElement.querySelector('.oa-offline-banner.success');
        if (existing) existing.remove();

        var banner = document.createElement('div');
        banner.className = 'oa-offline-banner success';
        banner.setAttribute('role', 'status');
        banner.setAttribute('data-alert-banner', '');
        banner.setAttribute('data-alert-transient', '');
        banner.innerHTML = '<i class="bi bi-check-circle-fill"></i> ' + count + ' record' + (count !== 1 ? 's' : '') + ' saved locally. Will auto-sync when connection is restored.';
        formEl.parentElement.insertBefore(banner, formEl);
    }

    // ──────────────────────────────────────────────
    //  Public API
    // ──────────────────────────────────────────────
    function init(config) {
        if (document.querySelector('meta[name="device-usage-mode"]')?.content !== 'personal') return;
        config = config || {};
        if (initialized) {
            if (config.teacherId && !teacherId) teacherId = config.teacherId;
            if (config.csrfToken && !csrfToken) csrfToken = config.csrfToken;
            return;
        }
        initialized = true;

        csrfToken = config.csrfToken || document.querySelector('meta[name="csrf-token"]')?.content || '';
        teacherId = config.teacherId || null;

        if (navigator.storage && typeof navigator.storage.persist === 'function') {
            navigator.storage.persist().then(function(persisted) {
                if (!persisted) {
                    console.warn('[OfflineAttendance] Browser storage may be cleared under storage pressure.');
                }
            }).catch(function() {
                // Persistence is best-effort; IndexedDB remains available where supported.
            });
        }

        openDB().then(function() {
            return restoreAuthenticationBlockedRecords();
        }).catch(function(err) {
            console.warn('[OfflineAttendance] Unable to restore session-blocked records:', err);
        }).then(function() {
            injectStatusUI();
            startConnectivityMonitor();

            // Cache roster when online
            if (navigator.onLine && teacherId) {
                fetchAndCacheRoster();
            }

            // Listen for online to sync
            window.addEventListener('online', function() {
                setTimeout(function() { triggerSync(false); }, 2000);
            });

            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.addEventListener('message', function(event) {
                    if (event.data && event.data.type === 'OFFLINE_ATTENDANCE_SYNC') {
                        triggerSync(false);
                    }
                });
            }

            // Initial UI update
            updateUI();

            // Cleanup old synced records
            cleanupSyncedRecords();

            console.log('[OfflineAttendance] Initialized for teacher', teacherId);
        });
    }

    // Expose public API
    window.OfflineAttendance = {
        init: init,
        saveRecord: saveRecord,
        saveBatch: saveBatch,
        getPendingRecords: getPendingRecords,
        getFailedRecords: getFailedRecords,
        getPendingCount: getPendingCount,
        syncNow: function() { return triggerSync(true); },
        getConnectionState: function() { return connectionState; },
        isOnline: function() { return connectionState === 'online'; },
        isOffline: function() { return connectionState !== 'online'; },
        getCachedRoster: getCachedRoster,
        getCachedSubject: getCachedSubject,
        interceptClassroomForm: interceptClassroomForm,
        fetchRoster: fetchAndCacheRoster,
    };

})(window);
