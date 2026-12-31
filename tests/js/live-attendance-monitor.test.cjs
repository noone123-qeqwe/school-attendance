'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const LiveAttendanceMonitor = require('../../public/js/live-attendance-monitor.js');

function createMockRoot() {
    const createEl = () => {
        const classes = new Set();
        const attrs = {};
        return {
            hidden: false,
            textContent: '',
            innerHTML: '',
            value: '',
            style: {},
            dataset: {},
            classList: {
                add: (...cls) => cls.forEach((c) => classes.add(c)),
                remove: (...cls) => cls.forEach((c) => classes.delete(c)),
                toggle: (c, force) => (force ? classes.add(c) : classes.delete(c)),
                contains: (c) => classes.has(c),
            },
            setAttribute: (k, v) => { attrs[k] = String(v); },
            getAttribute: (k) => attrs[k] ?? null,
            removeAttribute: (k) => { delete attrs[k]; },
            addEventListener: () => {},
            querySelectorAll: () => [],
            focus: () => {},
        };
    };

    const map = {
        '[data-lam-stage]': createEl(),
        '[data-lam-feed]': createEl(),
        '[data-lam-qr-dock]': createEl(),
        '[data-lam-qr-toggle-btn]': createEl(),
        '[data-lam-qr-toggle-text]': createEl(),
        '[data-lam-qr-toggle-icon]': createEl(),
        '[data-lam-search]': createEl(),
        '[data-lam-session-pill]': createEl(),
        '[data-lam-session-status]': createEl(),
        '[data-lam-class-label]': createEl(),
        '[data-lam-subject-label]': createEl(),
        '[data-lam-started-at]': createEl(),
        '[data-lam-remaining]': createEl(),
        '[data-lam-present-count]': createEl(),
        '[data-lam-total-count]': createEl(),
        '[data-lam-kpi-present]': createEl(),
        '[data-lam-kpi-late]': createEl(),
        '[data-lam-kpi-absent]': createEl(),
        '[data-lam-kpi-absent-sub]': createEl(),
        '[data-lam-progress-pct]': createEl(),
        '[data-lam-bar-present]': createEl(),
        '[data-lam-bar-late]': createEl(),
        '[data-lam-conn-pill]': createEl(),
        '[data-lam-conn-text]': createEl(),
        '[data-lam-sync-banner]': createEl(),
        '[data-lam-leaving-banner]': createEl(),
        '[data-lam-leaving-text]': createEl(),
        '[data-lam-sync-error-text]': createEl(),
        '[data-lam-alerts-tab]': createEl(),
        '[data-lam-lightbox]': createEl(),
        '[data-lam-lb-img]': createEl(),
        '[data-lam-lb-name]': createEl(),
        '[data-lam-lb-id]': createEl(),
        '[data-lam-lb-time]': createEl(),
        '[data-lam-lb-status]': createEl(),
        '[data-lam-lb-close]': createEl(),
        '[data-lam-manual-modal]': createEl(),
        '[data-lam-manual-close]': createEl(),
        '[data-lam-manual-search]': createEl(),
        '[data-lam-manual-list]': createEl(),
    };

    return {
        hidden: false,
        dataset: { role: 'teacher', canOverride: '1', sessionId: '42', clockinsUrl: '/teacher/qr/clockins' },
        addEventListener: () => {},
        querySelector: (sel) => map[sel] || null,
        querySelectorAll: () => [],
        _map: map,
    };
}

// Stub minimal browser globals needed by constructor
global.document = {
    hidden: false,
    addEventListener: () => {},
};
global.window = {
    addEventListener: () => {},
    setInterval: () => 1,
    clearInterval: () => {},
    setTimeout: () => 1,
    clearTimeout: () => {},
};
Object.defineProperty(global, 'navigator', {
    value: { onLine: true },
    configurable: true,
});

test('deduplicates student IDs, orders newest check-ins first, and fires onNewCheckIn only for new arrivals', () => {
    const root = createMockRoot();
    const arrivals = [];
    const monitor = new LiveAttendanceMonitor(root, {
        onNewCheckIn: (student) => arrivals.push(student.id),
    });

    // Initial sync with Student 1 (should NOT trigger arrival toast/chime)
    monitor.applyPayload({
        session: { active: true, started_at: '09:00 AM', class_label: 'BSIT · Year 3 · Sec 3A', subject_name: 'System Integration', subject_code: 'IT305' },
        stats: { total_students: 3, clocked_in: 1, present: 1, late: 0, outside_area: 0, escaped: 0, absent: 2 },
        clockins: [
            { id: 101, attendance_id: 10, name: 'Juan Dela Cruz', student_number: '2023-00125', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:10 AM', checked_in_at: 1700000100, has_captured_selfie: true, selfie_url: '/selfie/10' },
            // Duplicate row for Student 101 must be ignored
            { id: 101, attendance_id: 10, name: 'Juan Dela Cruz', student_number: '2023-00125', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:10 AM', checked_in_at: 1700000100, has_captured_selfie: true, selfie_url: '/selfie/10' },
            { id: 102, attendance_id: null, name: 'Maria Clara', student_number: '2023-00126', status: 'Missing', raw_status: 'Missing', is_checked_in: false, time: '—', checked_in_at: null },
        ],
    });

    assert.equal(arrivals.length, 0);
    assert.equal(monitor.studentsById.size, 2);
    assert.equal(root._map['[data-lam-present-count]'].textContent, '1');

    // Second sync: Student 102 checks in later -> must sort ahead of Student 101 AND fire onNewCheckIn once
    monitor.applyPayload({
        stats: { total_students: 3, clocked_in: 2, present: 2, late: 0, outside_area: 0, escaped: 0, absent: 1 },
        clockins: [
            { id: 101, attendance_id: 10, name: 'Juan Dela Cruz', student_number: '2023-00125', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:10 AM', checked_in_at: 1700000100, has_captured_selfie: true, selfie_url: '/selfie/10' },
            { id: 102, attendance_id: 11, name: 'Maria Clara', student_number: '2023-00126', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:12 AM', checked_in_at: 1700000220, has_captured_selfie: true, selfie_url: '/selfie/11' },
        ],
    });

    assert.deepEqual(arrivals, [102]);
    const ordered = monitor.getFilteredStudents();
    assert.equal(ordered[0].id, 102);
    assert.equal(ordered[1].id, 101);

    // Third sync with same data -> onNewCheckIn must NOT re-fire
    monitor.applyPayload({
        stats: { total_students: 3, clocked_in: 2, present: 2, late: 0, outside_area: 0, escaped: 0, absent: 1 },
        clockins: [
            { id: 101, attendance_id: 10, name: 'Juan Dela Cruz', student_number: '2023-00125', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:10 AM', checked_in_at: 1700000100, has_captured_selfie: true, selfie_url: '/selfie/10' },
            { id: 102, attendance_id: 11, name: 'Maria Clara', student_number: '2023-00126', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:12 AM', checked_in_at: 1700000220, has_captured_selfie: true, selfie_url: '/selfie/11' },
        ],
    });
    assert.deepEqual(arrivals, [102]);
});

test('escapes HTML safely without double-escaping and renders initials fallback when no selfie is available', () => {
    const root = createMockRoot();
    const monitor = new LiveAttendanceMonitor(root);

    monitor.applyPayload({
        stats: { total_students: 1, clocked_in: 1, present: 1, late: 0, outside_area: 0, escaped: 0, absent: 0 },
        clockins: [
            {
                id: 500,
                attendance_id: 99,
                name: 'O\'Brien & <script>alert(1)</script>',
                student_number: '2023-00777',
                status: 'Present',
                raw_status: 'Present',
                is_checked_in: true,
                time: '09:18 AM',
                checked_in_at: 1700000500,
                has_captured_selfie: false,
                selfie_url: null,
            },
        ],
    });

    const html = root._map['[data-lam-feed]'].innerHTML;
    assert.ok(!html.includes('<script>alert(1)</script>'), 'Raw script tag must be escaped');
    assert.ok(html.includes('O&#039;Brien &amp; &lt;script&gt;'), 'Must escape exactly once');
    assert.ok(!html.includes('&amp;amp;'), 'Must not double-escape');
    assert.ok(html.includes('lam-selfie-fallback'), 'Must render initials fallback when selfie_url is null');
});

test('release actions only target eligible check-ins and a release preserves attendance', () => {
    const root = createMockRoot();
    const releases = [];
    let click;
    root.addEventListener = (event, listener) => { if (event === 'click') click = listener; };
    const monitor = new LiveAttendanceMonitor(root, {
        onRelease: (student) => releases.push(student.attendance_id),
    });
    const act = (lamAction, studentId) => click({
        target: { closest: (selector) => selector === '[data-lam-action]' ? { dataset: { lamAction, studentId } } : null },
    });
    const row = { id: 23, attendance_id: 98, name: 'Maya', status: 'Outside Area', raw_status: 'Late', can_release: true };
    monitor.applyPayload({ stats: { outside_area: 1 }, clockins: [row] });
    assert.match(monitor.els.feed.innerHTML, /Allow to Leave/);
    act('release-student', '23');
    assert.deepEqual(releases, [98]);

    monitor.applyPayload({
        stats: { late: 1 },
        clockins: [{ ...row, status: 'Late', released: true, can_release: false }],
    });
    assert.match(monitor.els.feed.innerHTML, /Released/);
    assert.match(monitor.els.feed.innerHTML, />Late<\/span>/);
    assert.doesNotMatch(monitor.els.feed.innerHTML, /Allow to Leave|Outside Area/);
    act('release-student', '23');
    assert.deepEqual(releases, [98]);
});

test('the teacher is asked about a dismissal when half of the watched students are outside', () => {
    const root = createMockRoot();
    const asked = [];
    let click;
    root.addEventListener = (event, listener) => { if (event === 'click') click = listener; };
    const monitor = new LiveAttendanceMonitor(root, { onRelease: () => {}, onClassLeaving: (count) => asked.push(count) });
    const banner = root.querySelector('[data-lam-leaving-banner]');
    const show = (outside, inside, extra = {}) => monitor.applyPayload({
        stats: {},
        clockins: Array.from({ length: outside + inside }, (_, i) => ({
            id: i + 1, attendance_id: i + 1, name: 'S' + i, raw_status: 'Present', can_release: true,
            status: i < outside ? 'Outside Area' : 'Present', ...extra,
        })),
    });
    show(1, 0);
    assert.equal(banner.hidden, true, 'one student leaving is not a dismissal');
    show(2, 3);
    assert.equal(banner.hidden, true);
    show(3, 3);
    assert.equal(banner.hidden, false);
    assert.match(root.querySelector('[data-lam-leaving-text]').textContent, /^3 students are outside/);
    show(4, 2);
    assert.deepEqual(asked, [3], 'one alert, not one on every update');

    click({ target: { closest: (selector) => selector === '[data-lam-action]' ? { dataset: { lamAction: 'hide-leaving' } } : null } });
    show(5, 1);
    assert.equal(banner.hidden, true, 'not asked again after "Not dismissed"');
    show(0, 6);
    show(4, 2);
    assert.equal(banner.hidden, false, 'a later exit is asked about again');
    show(4, 2, { can_release: false, released: true });
    assert.equal(banner.hidden, true, 'released students are not leaving without permission');
    show(4, 2);
    monitor.setEndedState();
    assert.equal(banner.hidden, true);
});

test('setEndedState preserves rendered cards while switching badge to Ended', () => {
    const root = createMockRoot();
    const monitor = new LiveAttendanceMonitor(root);
    monitor.isRunning = true;
    monitor.setEndedState('Attendance session ended.');

    assert.equal(monitor.isRunning, false);
    assert.equal(root.hidden, false);
    assert.equal(root._map['[data-lam-session-status]'].textContent, 'Ended');
    assert.equal(root._map['[data-lam-session-pill]'].classList.contains('is-ended'), true);
});

test('non-blocking QR side-dock auto-opens on desktop, stays closed on mobile, and toggles cleanly', () => {
    const prevFetch = global.fetch;
    global.fetch = () => new Promise(() => {});

    try {
        // Desktop (>= 1024px): auto-opens side-dock
        global.window.innerWidth = 1280;
        const desktopRoot = createMockRoot();
        const desktopMonitor = new LiveAttendanceMonitor(desktopRoot, { autoOpenQrOnDesktop: true });
        desktopMonitor.start({ sessionId: 42 });
        assert.equal(desktopMonitor.isQrDockOpen, true);
        assert.equal(desktopRoot._map['[data-lam-qr-dock]'].hidden, false);
        assert.equal(desktopRoot._map['[data-lam-stage]'].classList.contains('has-qr-open'), true);
        assert.equal(desktopRoot._map['[data-lam-qr-toggle-text]'].textContent, 'Hide QR Code');

        desktopMonitor.toggleQrDock();
        assert.equal(desktopMonitor.isQrDockOpen, false);
        assert.equal(desktopRoot._map['[data-lam-qr-dock]'].hidden, true);
        assert.equal(desktopRoot._map['[data-lam-stage]'].classList.contains('has-qr-open'), false);
        assert.equal(desktopRoot._map['[data-lam-qr-toggle-text]'].textContent, 'Show QR Code');
        desktopMonitor.stop();

        // Mobile (< 1024px): starts closed so mobile feed fits cleanly
        global.window.innerWidth = 390;
        const mobileRoot = createMockRoot();
        const mobileMonitor = new LiveAttendanceMonitor(mobileRoot, { autoOpenQrOnDesktop: true });
        mobileMonitor.start({ sessionId: 42 });
        assert.equal(mobileMonitor.isQrDockOpen, false);
        assert.equal(mobileRoot._map['[data-lam-qr-dock]'].hidden, true);
        mobileMonitor.stop();
    } finally {
        global.fetch = prevFetch;
    }
});

test('separates explicit Absent vs Not Checked In, and renders Absent badge & manual modal', () => {
    const root = createMockRoot();
    const monitor = new LiveAttendanceMonitor(root);

    monitor.applyPayload({
        stats: { total_students: 4, clocked_in: 2, present: 1, late: 1, outside_area: 0, escaped: 0, absent: 2 },
        clockins: [
            { id: 1, attendance_id: 10, name: 'Almar B. Balbuena', student_number: '2024-0241', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '03:08 AM', checked_in_at: 1700000100, distance: '14m', verification_method: 'qr', has_captured_selfie: false, selfie_url: null },
            { id: 2, attendance_id: 11, name: 'Mark L. Lozano', student_number: '2024-0315', status: 'Late', raw_status: 'Late', is_checked_in: true, time: '03:22 AM', checked_in_at: 1700000200, distance: '22m', verification_method: 'qr', has_captured_selfie: false, selfie_url: null },
            { id: 3, attendance_id: 12, name: 'Carlo M. Mendoza', student_number: '2024-0401', status: 'Absent', raw_status: 'Absent', is_checked_in: false, time: '—', checked_in_at: null, verification_method: 'manual', has_captured_selfie: false, selfie_url: null },
            { id: 4, attendance_id: null, name: 'Rhea S. Santos', student_number: '2024-0412', status: 'Missing', raw_status: 'Missing', is_checked_in: false, time: '—', checked_in_at: null, has_captured_selfie: false, selfie_url: null },
        ],
    });

    // Nobody is counted absent just because they have not checked in yet.
    monitor.setFilter('absent');
    const absentList = monitor.getFilteredStudents();
    assert.deepEqual(absentList.map((s) => s.id), [3]);
    const absentHtml = root._map['[data-lam-feed]'].innerHTML;
    assert.ok(absentHtml.includes('is-absent'), 'Must render Absent status styling');
    assert.ok(absentHtml.includes('>Absent<'), 'Must render explicit Absent badge text');

    // Not Checked In tab only shows unmarked students (not explicitly marked Absent)
    monitor.setFilter('unmarked');
    assert.deepEqual(monitor.getFilteredStudents().map((s) => s.id), [4]);
    assert.ok(root._map['[data-lam-feed]'].innerHTML.includes('>Not checked in<'), 'Must render the badge for unmarked students');

    // Manual check-in modal renders pending/absent students with Present, Late, Absent buttons
    monitor.openManualModal();
    assert.equal(root._map['[data-lam-manual-modal]'].hidden, false);
    const manualHtml = root._map['[data-lam-manual-list]'].innerHTML;
    assert.ok(manualHtml.includes('Carlo M. Mendoza'));
    assert.ok(manualHtml.includes('data-lam-override="Absent"'));
});

test('a student with weak GPS keeps their status and is listed under Alerts for the teacher to check', () => {
    const root = createMockRoot();
    const monitor = new LiveAttendanceMonitor(root);
    const row = { attendance_id: 1, student_number: '2026001', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:10 AM', checked_in_at: 1700000100, last_verified: '09:12 AM', has_captured_selfie: true, selfie_url: '/selfie/1' };
    monitor.applyPayload({
        stats: { total_students: 2, clocked_in: 2, present: 2, late: 0, outside_area: 0, escaped: 0, absent: 0, needs_check: 1 },
        clockins: [{ ...row, id: 1, name: 'Weak Phone', needs_check: true, monitoring_status: 'unreliable_gps' }, { ...row, id: 2, name: 'Clear Phone', needs_check: false }],
    });

    const html = root._map['[data-lam-feed]'].innerHTML;
    assert.equal(html.match(/Check Student/g).length, 1);
    assert.match(html, /Weak GPS · Last confirmed 09:12 AM/);
    assert.equal(html.match(/>Present</g).length, 2);
    assert.equal(root._map['[data-lam-alerts-tab]'].hidden, false);
    monitor.activeFilter = 'alerts';
    assert.deepEqual(monitor.getFilteredStudents().map((s) => s.name), ['Weak Phone']);
});

test('a location that may be fake is listed under Alerts and does not change the status', () => {
    const root = createMockRoot();
    const monitor = new LiveAttendanceMonitor(root);
    const row = { attendance_id: 1, student_number: '2026001', status: 'Present', raw_status: 'Present', is_checked_in: true, time: '09:10 AM', checked_in_at: 1700000100, monitoring_status: 'active' };
    monitor.applyPayload({
        stats: { total_students: 3, clocked_in: 3, present: 3, late: 0, outside_area: 0, escaped: 0, absent: 0, needs_check: 0 },
        clockins: [{ ...row, id: 1, name: 'Fake App', location_warning: 'mock' }, { ...row, id: 2, name: 'Real Phone', location_warning: null }, { ...row, id: 3, name: 'Other', location_warning: '<b>' }],
    });
    const html = root._map['[data-lam-feed]'].innerHTML;
    assert.match(html, /Phone says a fake GPS app is used/);
    assert.equal(html.match(/>Present</g).length, 3);
    assert.ok(!html.includes('<b>'));
    assert.equal(root._map['[data-lam-alerts-tab]'].hidden, false);
    monitor.activeFilter = 'alerts';
    assert.ok(monitor.getFilteredStudents().some((s) => s.name === 'Fake App'));
    assert.ok(!monitor.getFilteredStudents().some((s) => s.name === 'Real Phone'));
});

test('a silent phone is described as not responding, not as weak GPS', () => {
    const label = LiveAttendanceMonitor._helpers.methodLabel;
    const student = { needs_check: true, last_verified: '09:12 AM' };
    assert.equal(label({ ...student, monitoring_status: 'active' }), 'Phone not responding · Last confirmed 09:12 AM');
    assert.equal(label({ ...student, monitoring_status: 'unreliable_gps' }), 'Weak GPS · Last confirmed 09:12 AM');
});

function monitorWithServer(answer) {
    const { root } = Object.assign({ root: createMockRoot() }, {});
    const monitor = new LiveAttendanceMonitor(root.root || root, { pollIntervalMs: 60000, endpointUrl: 'https://school.test/live', url: 'https://school.test/live' });
    const calls = [];
    monitor.fetchNow = async function () {
        calls.push(Date.now());
        this.inFlight = {};
        this.fetchStartedAt = Date.now();
        await answer?.(this);
    };
    return { monitor, calls };
}

test('a background update waits for the request that is still on its way', () => {
    const { monitor, calls } = monitorWithServer();
    monitor.pausedUntil = 0;
    monitor.fetchWhenFree();
    monitor.fetchWhenFree();
    assert.equal(calls.length, 1);
    assert.ok(!monitor.fetchAgain);

    monitor.fetchWhenFree(true);
    assert.equal(calls.length, 1);
    assert.equal(monitor.fetchAgain, true, 'a change on the server is fetched right after');

    monitor.fetchStartedAt = Date.now() - 16000;
    monitor.fetchWhenFree();
    assert.equal(calls.length, 2, 'a request that never answers does not block the list for good');
});

test('background updates pause as long as a busy server asks, and longer after each failure', () => {
    const { monitor, calls } = monitorWithServer();
    const pause = () => Math.round((monitor.pausedUntil - Date.now()) / 1000);

    monitor.consecutiveFailures = 1;
    monitor.pauseUpdates('12');
    assert.equal(pause(), 12);
    monitor.fetchWhenFree();
    assert.equal(calls.length, 0);

    monitor.pauseUpdates('9999');
    assert.equal(pause(), 60);
    const pauses = [1, 2, 3, 9].map((n) => { monitor.consecutiveFailures = n; monitor.pauseUpdates(null); return pause(); });
    assert.deepEqual(pauses, [8, 16, 30, 30]);
});
