// One virtual user = one made-up person, signed in on their own phone or computer. See README.md.
import http from 'k6/http';
import { sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Trend, Counter, Rate } from 'k6/metrics';
import encoding from 'k6/encoding';
import exec from 'k6/execution';

const BASE = __ENV.BASE || 'http://app';
const BOARD = __ENV.BOARD || 'http://board:9000';
const USERS = Number(__ENV.USERS || 10);
const RAMP = Number(__ENV.RAMP || 45);
const HOLD = Number(__ENV.HOLD || 90);
const DOWN = Number(__ENV.DOWN || 5);
const SCENARIO = __ENV.SCENARIO || 'mixed';       // mixed | login | checkin | browse | spike
const PACE = Number(__ENV.PACE || 1);             // 1 = normal reading time, 0.3 = hurried
const ONLY = __ENV.ONLY || '';                    // one role on its own
const SHARED_IP = __ENV.SHARED_IP === '1';        // everyone behind one school Wi-Fi address
const TIMEOUT = __ENV.TIMEOUT || '30s';
const ORIGIN = 'https://loadtest.local';

const people = (r) => new SharedArray(r, () => JSON.parse(open('/data/users.json'))[r]);
const data = Object.assign({ admin: people('admin'), teacher: people('teacher'), parent: people('parent'), student: people('student') }, new SharedArray('config', () => { const { password, lat, lng, perSection } = JSON.parse(open('/data/users.json')); return [{ password, lat, lng, perSection }]; })[0]);
const pkcs8 = encoding.b64decode(open('/data/device-key.b64').trim());

const share = (part) => Math.max(1, Math.round(USERS * part));
const size = ONLY
    ? { admin: 0, teacher: 0, parent: 0, [ONLY]: USERS }
    : { admin: Math.min(20, share(0.02)), teacher: Math.min(110, share(0.1)), parent: Math.min(1000, share(0.08)) };
const open_ = Math.min(100, ONLY === 'teacher' ? USERS : size.teacher || 0);
const live = Math.max(1, Math.ceil(open_ / 2));    // every other teacher has a class running now

const app = new Trend('app_ms', true);             // every request to the app itself, static files left out
const steady = new Trend('steady_ms', true);       // the same, once everyone is in
const asset = new Trend('static_ms', true);
const failed = new Rate('app_failed');
// The same in steps of 15 seconds, to see a disturbance and the way back.
const steps = Array.from({ length: Number(__ENV.STEPS || 0) }, (_, i) => [new Trend(`step_${String(i).padStart(2, '0')}`, true), new Rate(`stepbad_${String(i).padStart(2, '0')}`)]);
const steadyFailed = new Rate('steady_failed');
const steadyCount = new Counter('steady_requests');
const signIn = new Trend('signin_ms', true);
const signInOk = new Rate('signin_ok');
const checkIn = new Trend('checkin_ms', true);
const checkInOk = new Rate('checkin_ok');
const checkInSaved = new Counter('checkin_saved');
const checkInRetry = new Counter('checkin_retry');
const saved = new Counter('writes_saved');
const notSaved = new Counter('writes_refused');
const status = {};
for (const code of ['0', '200', '302', '401', '403', '404', '409', '413', '419', '422', '423', '429', '500', '502', '503', '504', 'other']) status[code] = new Counter(`status_${code}`);
const NAMES = ['login_page', 'login', 'logout', 'admin_2fa', 'home', 'classes', 'schedule', 'history', 'history_data', 's_calendar', 's_calendar_data', 'classes_pdf', 'settings', 'notif_page', 'notif_poll', 'availability',
    'presence_active', 'presence_verify', 'qr_scan', 'qr_page', 'qr_options', 'qr_complete', 't_dashboard', 't_qr', 't_start', 't_refresh', 't_clockins', 't_override', 't_classroom', 't_save_attendance',
    't_students', 't_reports', 't_attendance', 't_csv', 't_pdf', 't_announce', 'p_dashboard', 'p_child', 'p_calendar', 'p_calendar_data', 'p_excuses', 'p_excuse_new', 'p_report', 'a_dashboard', 'a_students',
    'a_search', 'a_attendance', 'a_reports', 'a_audit', 'a_create', 'a_update', 'a_delete', 'a_csv', 'a_poll'];
const byName = {};
for (const n of NAMES) byName[n] = new Trend(`r_${n}`, true);

const stages = {
    spike: [{ duration: `${RAMP}s`, target: Math.max(1, Math.round(USERS / 10)) }, { duration: '5s', target: USERS }, { duration: `${HOLD}s`, target: USERS },
        { duration: '5s', target: Math.max(1, Math.round(USERS / 10)) }, { duration: '60s', target: Math.max(1, Math.round(USERS / 10)) }],
}[SCENARIO] || [{ duration: `${RAMP}s`, target: USERS }, { duration: `${HOLD}s`, target: USERS }, { duration: `${DOWN}s`, target: 0 }];

export const options = {
    scenarios: { people: { executor: 'ramping-vus', startVUs: 0, stages, gracefulRampDown: '5s', gracefulStop: '5s' } },
    discardResponseBodies: true,
    summaryTrendStats: ['count', 'avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
    noCookiesReset: true,
    userAgent: 'Mozilla/5.0 (Linux; Android 14) load-test',
};

const started = Date.now();
const elapsed = () => exec.instance.currentTestRunDuration / 1000;
const pick = (list) => list[Math.floor(Math.random() * list.length)];
const between = (a, b) => a + Math.random() * (b - a);

// Who this virtual user is, decided once.
const vu = __VU;
let role, me, room = null, seat = 0;
let token = '', home = '', visited = false, signed = false, checkedIn = null, session = null, tries = 0;
const next = {};
const ip = SHARED_IP ? '122.54.10.10' : `11.${(vu >> 16) & 255}.${(vu >> 8) & 255}.${(vu & 255) || 1}`;

function become() {
    let i = vu - 1;
    // Roles are dealt out evenly, so the first ten users already include every role.
    const order = ONLY ? [ONLY] : ['teacher', 'admin', 'parent', 'student'];
    for (const r of order) {
        const n = r === 'student' ? Infinity : size[r];
        if (i < n) { role = r; break; }
        i -= n;
    }
    if (role === 'student') {
        const classIndex = i % live;
        seat = Math.floor(i / live);
        if (!ONLY && seat < data.perSection) {
            room = classIndex * 2;                 // their class is running now
            me = data.student[room * data.perSection + seat];
        } else {
            // No seat left in a running class: browses only.
            const rest = ONLY ? i : i - live * data.perSection;
            const sec = Math.floor(rest / data.perSection);
            me = data.student[((ONLY ? sec : (sec < 50 ? sec * 2 + 1 : 0)) * data.perSection + rest % data.perSection) % data.student.length];
        }
    } else {
        me = data[role][i % data[role].length];
        if (role === 'teacher' && i % 2 === 0 && me[1]) room = i;
    }
}

function headers(more) {
    const h = { 'CF-Connecting-IP': ip, 'X-Forwarded-Proto': 'https', Accept: 'text/html', 'Accept-Encoding': 'gzip' };
    if (role === 'student') h['X-Device-Key'] = me[2];
    return Object.assign(h, more);
}

/** ok = answers that count as working. A 429 or 5xx, a timeout or a surprise is a failure. */
function send(method, path, body, name, { json = false, ok = [200], text = false, form = false } = {}) {
    const params = { headers: headers(json ? { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token } : {}), redirects: 0, timeout: TIMEOUT, tags: { name } };
    if (json && body && !form) { params.headers['Content-Type'] = 'application/json'; body = JSON.stringify(body); }
    if (text || json) params.responseType = 'text';
    const r = http.request(method, BASE + path, body, params);
    const ms = r.timings.duration;
    const bad = !ok.includes(r.status);
    const step = steps[Math.floor(elapsed() / 15)];
    if (step) { step[0].add(ms); step[1].add(bad); }
    app.add(ms); failed.add(bad); byName[name].add(ms);
    (status[String(r.status)] || status.other).add(1);
    if (elapsed() > RAMP + (SCENARIO === 'spike' ? 5 : 0) && elapsed() < RAMP + HOLD) { steady.add(ms); steadyFailed.add(bad); steadyCount.add(1); }
    if (bad && __ENV.DEBUG) console.log(`${role} ${method} ${path} -> ${r.status} ${r.error} ${r.headers.Location || String(r.body).slice(0, 220)}`);
    return { status: r.status, body: r.body, headers: r.headers, timings: r.timings, bad };
}
const read = (r) => { try { return JSON.parse(r.body); } catch (e) { return {}; } };

function files(html) {
    // One in five comes with an empty browser cache; the rest already hold the styles and scripts.
    if (vu % 5 !== 0 || !html) return;
    const found = new Set();
    for (const m of html.matchAll(/(?:href|src)="(?:https:\/\/loadtest\.local)?(\/[^/"][^"]*\.(?:css|js|woff2|png|svg|webp|ico)(?:\?[^"]*)?)"/g)) found.add(m[1]);
    const list = [...found].slice(0, 40).map((p) => ['GET', BASE + p, null, { headers: headers({ Accept: '*/*' }), timeout: TIMEOUT, tags: { name: 'static' } }]);
    for (const r of list.length ? http.batch(list) : []) asset.add(r.timings.duration);
}

function csrf(r) {
    const m = r.body && String(r.body).match(/name="csrf-token" content="([^"]+)"/);
    if (m) token = m[1];
}

function login() {
    const page = send('GET', '/login', null, 'login_page', { text: true });
    if (page.bad) { sleep(between(3, 8)); return false; }
    csrf(page);
    if (!visited) { files(page.body); visited = true; }
    sleep(between(2, 6) * PACE);
    const id = { _token: token, identifier: me[0], password: data.password };
    if (role === 'student') id.device_key = me[2];
    const r = send('POST', '/login', id, 'login', { ok: [302] });
    let ok = r.status === 302 && !/\/login/.test(r.headers.Location || '/login');
    if (ok && role === 'admin') {
        const form = send('GET', '/admin/2fa', null, 'admin_2fa', { text: true });
        csrf(form);
        const code = send('POST', '/admin/2fa', { _token: token, otp: me[1] }, 'admin_2fa', { ok: [302] });
        ok = /admin\/dashboard/.test(code.headers.Location || '');
    }
    signInOk.add(ok); signIn.add(r.timings.duration);
    if (!ok) { sleep(between(4, 10)); return false; }
    home = { student: '/home', teacher: '/teacher/dashboard', parent: '/parent/dashboard', admin: '/admin/dashboard' }[role];
    const first = send('GET', home, null, { student: 'home', teacher: 't_dashboard', parent: 'p_dashboard', admin: 'a_dashboard' }[role], { text: true });
    csrf(first); files(first.body);
    return true;
}

const due = (key, seconds) => { const now = Date.now(); if (next[key] === undefined) next[key] = now + Math.random() * seconds * 1000; if (now < next[key]) return false; next[key] = now + seconds * 1000; return true; };
const wrote = (r) => (r.bad ? notSaved : saved).add(1);

// ── Student ──────────────────────────────────────────────────────────────────
const raw = (s) => new Uint8Array([...s].map((c) => c.charCodeAt(0)));
const url64 = (bytes) => encoding.b64encode(bytes.buffer ? bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength) : bytes, 'rawurl');
function der(sig) {
    const int = (b) => { let i = 0; while (i < b.length - 1 && b[i] === 0) i++; b = [...b.slice(i)]; if (b[0] & 0x80) b.unshift(0); return [2, b.length, ...b]; };
    const body = [...int(sig.slice(0, 32)), ...int(sig.slice(32))];
    return new Uint8Array([0x30, body.length, ...body]);
}
let key = null;
async function sign(challenge) {
    key = key || await crypto.subtle.importKey('pkcs8', pkcs8, { name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign']);
    const client = raw(JSON.stringify({ type: 'webauthn.get', challenge, origin: ORIGIN }));
    const rp = new Uint8Array(await crypto.subtle.digest('SHA-256', raw('loadtest.local')));
    const count = Math.floor(Date.now() / 1000) - 1700000000;
    const auth = new Uint8Array([...rp, 5, (count >>> 24) & 255, (count >>> 16) & 255, (count >>> 8) & 255, count & 255]);
    const clientHash = new Uint8Array(await crypto.subtle.digest('SHA-256', client));
    const sig = new Uint8Array(await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key, new Uint8Array([...auth, ...clientHash])));
    return { id: me[1], type: 'public-key', response: { authenticatorData: url64(auth), clientDataJSON: url64(client), signature: url64(der(sig)) } };
}
const place = () => ({ latitude: data.lat + between(-0.00003, 0.00003), longitude: data.lng + between(-0.00003, 0.00003), accuracy: 6 + Math.round(Math.random() * 4), location_timestamp_ms: Date.now() });

async function attend() {
    const screen = http.get(`${BOARD}/class/${room}`, { responseType: 'text', tags: { name: 'board' } }).body;
    if (!screen) return;                               // the teacher has not started yet
    const from = Date.now();
    tries++;
    const scan = send('POST', '/qr/scan-process', Object.assign({ token: screen }, place()), 'qr_scan', { json: true, ok: [200, 422] });
    const seen = read(scan);
    if (seen.already_clocked_in) { checkedIn = true; return; }
    if (scan.status === 422) { checkInRetry.add(1); if (__ENV.DEBUG) console.log('scan 422 ' + scan.body); return; }   // the code changed on the way: scan the new one
    if (scan.bad || !seen.verification_url) { checkInOk.add(false); return; }
    const page = send('GET', seen.verification_url, null, 'qr_page', { text: true });
    if (page.bad) { checkInOk.add(false); return; }
    csrf(page);
    const options = send('POST', '/qr/verify-options', { token: screen, biometric_method: 'fingerprint' }, 'qr_options', { json: true, ok: [200, 422] });
    const o = read(options);
    if (options.status === 422) { checkInRetry.add(1); return; }
    if (!o.challenge) { checkInOk.add(false); return; }
    sleep(between(1, 3));                              // touches the fingerprint reader
    const done = send('POST', '/qr/verify-complete', Object.assign({ token: screen, biometric_method: 'fingerprint', credential: await sign(o.challenge) }, place()), 'qr_complete', { json: true, ok: [200, 422] });
    const d = read(done);
    if (done.status === 200 && d.success) { checkedIn = true; session = d.session_id || d.sessionId; checkInOk.add(true); checkInSaved.add(1); checkIn.add(Date.now() - from); return; }
    if (done.status === 422) { checkInRetry.add(1); if (__ENV.DEBUG) console.log('complete 422 ' + done.body); } else checkInOk.add(false);
}

async function student() {
    if (room !== null && !checkedIn && tries < 12) { await attend(); sleep(between(1, 3)); return; }
    if (SCENARIO === 'checkin') { sleep(2); return; }
    if (checkedIn && session && due('presence', 45)) send('POST', '/student/presence-verify', Object.assign({ session_id: session }, place()), 'presence_verify', { json: true });
    if (due('availability', 60)) send('GET', '/attendance/availability', null, 'availability', { json: true });
    if (due('bell', 120)) send('GET', '/notifications/poll', null, 'notif_poll', { json: true });
    const x = Math.random();
    if (x < 0.3) { send('GET', '/home', null, 'home'); send('GET', '/student/active-presence-session', null, 'presence_active', { json: true }); }
    else if (x < 0.5) send('GET', '/my-classes', null, 'classes');
    else if (x < 0.7) send('GET', `/student/calendar?page=${1 + Math.floor(Math.random() * 2)}`, null, 'history');
    else if (x < 0.8) { send('GET', '/student/calendar', null, 's_calendar'); }
    else if (x < 0.9) send('GET', '/notifications', null, 'notif_page');
    else if (x < 0.97) send('GET', '/settings', null, 'settings');
    else send('GET', '/my-classes/pdf', null, 'classes_pdf');
    sleep(between(5, 15) * PACE);
}

// ── Teacher ──────────────────────────────────────────────────────────────────
function show(tokenNow) { http.post(`${BOARD}/class/${room}`, tokenNow, { tags: { name: 'board' } }); }
let roster = [];
function teacher() {
    if (room !== null && !session) {
        send('GET', `/teacher/qr/${me[1]}`, null, 't_qr');
        const r = send('POST', '/teacher/qr/start', { subject_code: me[1], classroom_lat: data.lat, classroom_lng: data.lng, teacher_accuracy: 8, teacher_location_timestamp_ms: Date.now(), location_source: 'device', radius_meters: 25, grace_period_minutes: 5 }, 't_start', { json: true });
        const s = read(r);
        if (!s.session_id) { sleep(3); return; }
        session = s.session_id; show(s.token);
        next.refresh = Date.now() + 14000; next.live = 0; next.override = Date.now() + between(25, 60) * 1000;
        return;
    }
    if (due('bell', 60)) send('GET', '/notifications/poll', null, 'notif_poll', { json: true });
    if (room !== null) {
        // The live class screen: the list every 4 seconds, a new QR every 15.
        if (due('refresh', 14)) { const r = read(send('POST', '/teacher/qr/refresh', { session_id: session }, 't_refresh', { json: true })); if (r.token) show(r.token); }
        if (due('live', 4)) { const r = read(send('GET', `/teacher/qr/clockins?session_id=${session}`, null, 't_clockins', { json: true })); if (r.clockins) roster = r.clockins; }
        if (due('override', 45) && roster.length) {
            const s = roster[roster.length - 1];
            wrote(send('POST', '/teacher/qr/override', { session_id: session, student_id: Number(s.student_id || s.user_id || s.id), status: pick(['Present', 'Late']) }, 't_override', { json: true }));
        }
        sleep(1);
        return;
    }
    const x = Math.random();
    if (x < 0.25) send('GET', '/teacher/dashboard', null, 't_dashboard');
    else if (x < 0.4) send('GET', '/teacher/students?search=Load%201', null, 't_students');
    else if (x < 0.55) send('GET', me[1] ? `/teacher/classroom/${me[1]}?tab=records&page=${1 + Math.floor(Math.random() * 3)}` : '/teacher/classroom?task=records', null, 't_attendance');
    else if (x < 0.7) send('GET', '/teacher/reports', null, 't_reports');
    else if (x < 0.85) send('GET', '/teacher/classroom', null, 't_classroom');
    else if (x < 0.92) send('GET', '/teacher/attendance/export-csv', null, 't_csv', { ok: [200, 302] });
    else if (x < 0.95) send('GET', '/teacher/attendance/export-pdf', null, 't_pdf', { ok: [200, 202, 302] });
    else if (me[2]) wrote(send('POST', '/teacher/announcements', { _token: token, title: `Load ${vu}`, content: 'Load test', target_id: me[2] }, 't_announce', { ok: [302] }));
    sleep(between(6, 16) * PACE);
}

// ── Parent ───────────────────────────────────────────────────────────────────
// A small but valid PDF, padded to the size of a typical phone photo of a letter.
const letter = () => http.file('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n%' + 'x'.repeat(200000) + '\ntrailer<</Root 1 0 R>>\n%%EOF', 'letter.pdf', 'application/pdf');
let excused = false;
function parent() {
    if (due('bell', 120)) send('GET', '/notifications/poll', null, 'notif_poll', { json: true });
    if (!excused && me[2] && Math.random() < 0.15) {
        excused = true;
        wrote(send('POST', '/parent/excuse', { _token: token, attendance_id: String(me[2]), reason: 'Medical appointment', document: letter() }, 'p_excuse_new', { ok: [302] }));
        sleep(between(3, 8) * PACE);
        return;
    }
    const x = Math.random();
    if (x < 0.4) send('GET', '/parent/dashboard', null, 'p_dashboard');
    else if (x < 0.65) send('GET', `/parent/calendar?child_id=${me[1]}`, null, 'p_child');
    else if (x < 0.8) send('GET', '/parent/calendar', null, 'p_calendar');
    else if (x < 0.95) send('GET', '/parent/excuses', null, 'p_excuses');
    else send('GET', `/parent/child/${me[1]}/report`, null, 'p_report', { ok: [200, 202, 302] });
    sleep(between(6, 18) * PACE);
}

// ── Administrator ────────────────────────────────────────────────────────────
let made = 0;
function admin() {
    if (due('bell', 60)) send('GET', '/notifications/poll', null, 'a_poll', { json: true });
    const x = Math.random();
    if (x < 0.25) send('GET', '/admin/dashboard', null, 'a_dashboard');
    else if (x < 0.4) send('GET', `/admin/students?page=${1 + Math.floor(Math.random() * 50)}`, null, 'a_students');
    else if (x < 0.55) send('GET', `/admin/students?search=${9000001 + Math.floor(Math.random() * 4000)}`, null, 'a_search');
    else if (x < 0.7) send('GET', '/admin/attendance', null, 'a_attendance');
    else if (x < 0.8) send('GET', '/admin/reports', null, 'a_reports');
    else if (x < 0.88) send('GET', '/admin/activity-log', null, 'a_audit');
    else if (x < 0.97) { made++; const code = `K6${vu}X${made}`; wrote(send('POST', '/admin/departments', { _token: token, name: `Load ${code}`, code }, 'a_create', { ok: [302] })); }
    else send('GET', '/admin/attendance/export-csv', null, 'a_csv', { ok: [200, 202, 302] });
    sleep(between(5, 15) * PACE);
}

export default async function () {
    if (!role) { become(); sleep(Math.random()); }
    if (!signed) {
        signed = login();
        if (signed) sleep(between(1, 4) * PACE);
        return;
    }
    if (SCENARIO === 'login') { sleep(5); return; }
    if (role === 'student') await student();
    else if (role === 'teacher') teacher();
    else if (role === 'parent') parent();
    else admin();
}

export function handleSummary(d) {
    const out = { config: { USERS, RAMP, HOLD, SCENARIO, PACE, ONLY, SHARED_IP, TIMEOUT, size, live, started: new Date(started).toISOString() }, metrics: {} };
    for (const [k, m] of Object.entries(d.metrics)) if (m.values && (m.values.count || m.values.rate !== undefined || m.values.max)) out.metrics[k] = m.values;
    return { [`/data/out/${__ENV.OUT || 'run'}.json`]: JSON.stringify(out) };
}
