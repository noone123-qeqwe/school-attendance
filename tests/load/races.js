// The same action many times at the very same moment. Each must count once. See README.md.
import http from 'k6/http';
import { check, sleep } from 'k6';
import encoding from 'k6/encoding';

const BASE = __ENV.BASE || 'http://app';
const N = Number(__ENV.TIMES || 10);
const data = JSON.parse(open('/data/users.json'));
const pkcs8 = encoding.b64decode(open('/data/device-key.b64').trim());
export const options = { vus: 1, iterations: 1, batch: 100, batchPerHost: 100, setupTimeout: '5m', noCookiesReset: true };

let step = 0;
const sessions = {};
function as(who) {
    const s = sessions[who.name];
    return (method, path, body, json = true) => {
        const h = { 'CF-Connecting-IP': who.ip, 'X-Forwarded-Proto': 'https', 'X-CSRF-TOKEN': s.token, Cookie: s.cookie };
        if (who.device) h['X-Device-Key'] = who.device;
        if (json) Object.assign(h, { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' });
        return { method, url: BASE + path, body: body && json ? JSON.stringify(body) : body, params: { headers: h, redirects: 0, jar: new http.CookieJar(), timeout: '60s' } };
    };
}
const cookieOf = (r, old = '') => {
    const jar = {};
    for (const part of old.split('; ').filter(Boolean)) jar[part.split('=')[0]] = part;
    for (const [k, v] of Object.entries(r.cookies)) jar[k] = `${k}=${v[v.length - 1].value}`;
    return Object.values(jar).join('; ');
};
const tokenOf = (r) => (String(r.body).match(/name="csrf-token" content="([^"]+)"/) || [])[1];
const go = (q) => http.request(q.method, q.url, q.body, q.params);
const together = (list) => http.batch(list.map((q) => [q.method, q.url, q.body, q.params]));
const codes = (rs) => rs.reduce((m, r) => { m[r.status] = (m[r.status] || 0) + 1; return m; }, {});
const say = (name, rs, more = '') => console.log(`${++step}. ${name}: ${JSON.stringify(codes(rs))} ${more}`);

function person(role, i) {
    const row = data[role][i];
    const who = { name: `${role}${i}`, role, row, ip: `12.${{ student: 1, teacher: 2, parent: 3, admin: 4 }[role]}.${i >> 8}.${(i & 255) + 1}`, device: role === 'student' ? row[2] : null };
    const h = { 'CF-Connecting-IP': who.ip, 'X-Forwarded-Proto': 'https' };
    if (who.device) h['X-Device-Key'] = who.device;
    const p = (extra) => ({ headers: Object.assign({}, h, extra), redirects: 0, jar: new http.CookieJar(), timeout: '60s' });
    let r = http.get(`${BASE}/login`, p());
    let cookie = cookieOf(r);
    r = http.post(`${BASE}/login`, { _token: tokenOf(r), identifier: row[0], password: data.password, device_key: who.device || '' }, p({ Cookie: cookie }));
    if (r.status !== 302) throw new Error(`${who.name} could not sign in: ${r.status}`);
    cookie = cookieOf(r, cookie);
    if (role === 'admin') {
        r = http.get(`${BASE}/admin/2fa`, p({ Cookie: cookie })); cookie = cookieOf(r, cookie);
        r = http.post(`${BASE}/admin/2fa`, { _token: tokenOf(r), otp: row[1] }, p({ Cookie: cookie })); cookie = cookieOf(r, cookie);
    }
    r = http.get(BASE + { student: '/home', teacher: '/teacher/dashboard', parent: '/parent/dashboard', admin: '/admin/dashboard' }[role], p({ Cookie: cookie }));
    sessions[who.name] = { cookie: cookieOf(r, cookie), token: tokenOf(r) };
    return who;
}

const raw = (s) => new Uint8Array([...s].map((c) => c.charCodeAt(0)));
const url64 = (b) => encoding.b64encode(b.buffer.slice(b.byteOffset, b.byteOffset + b.byteLength), 'rawurl');
function der(sig) {
    const int = (b) => { let i = 0; while (i < b.length - 1 && b[i] === 0) i++; b = [...b.slice(i)]; if (b[0] & 0x80) b.unshift(0); return [2, b.length, ...b]; };
    const body = [...int(sig.slice(0, 32)), ...int(sig.slice(32))];
    return new Uint8Array([0x30, body.length, ...body]);
}
async function sign(who, challenge, count) {
    const key = await crypto.subtle.importKey('pkcs8', pkcs8, { name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign']);
    const client = raw(JSON.stringify({ type: 'webauthn.get', challenge, origin: 'https://loadtest.local' }));
    const rp = new Uint8Array(await crypto.subtle.digest('SHA-256', raw('loadtest.local')));
    const auth = new Uint8Array([...rp, 5, 0, 0, 0, count]);
    const sig = new Uint8Array(await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key, new Uint8Array([...auth, ...new Uint8Array(await crypto.subtle.digest('SHA-256', client))])));
    return { id: who.row[1], type: 'public-key', response: { authenticatorData: url64(auth), clientDataJSON: url64(client), signature: url64(der(sig)) } };
}
const place = () => ({ latitude: data.lat, longitude: data.lng, accuracy: 7, location_timestamp_ms: Date.now() });

/** Everything up to the last step, so the last step can be fired many times. */
async function ready(who, token) {
    const scan = go(as(who)('POST', '/qr/scan-process', Object.assign({ token }, place())));
    const url = scan.json('verification_url');
    if (!url) throw new Error('scan refused: ' + scan.body);
    go(as(who)('GET', url, null, false));
    const o = go(as(who)('POST', '/qr/verify-options', { token, biometric_method: 'fingerprint' }));
    if (!o.json('challenge')) throw new Error('options refused: ' + o.body);
    return as(who)('POST', '/qr/verify-complete', Object.assign({ token, biometric_method: 'fingerprint', credential: await sign(who, o.json('challenge'), 2) }, place()));
}

export default async function () {
    const teacher = person('teacher', 0), other = person('teacher', 2);
    const students = [0, 1, 2, 3, 4, 5, 6, 7].map((i) => person('student', i));
    const outsider = person('student', 45);
    const parent = person('parent', 0), parent2 = person('parent', 1);
    const admin = person('admin', 0), admin2 = person('admin', 1);
    const t = as(teacher);

    // 1. The teacher taps Start ten times.
    const start = () => t('POST', '/teacher/qr/start', { subject_code: teacher.row[1], classroom_lat: data.lat, classroom_lng: data.lng, teacher_accuracy: 8, teacher_location_timestamp_ms: Date.now(), location_source: 'device', radius_meters: 25, grace_period_minutes: 5 });
    let rs = together(Array.from({ length: N }, start));
    const ids = [...new Set(rs.filter((r) => r.status === 200).map((r) => r.json('session_id')))];
    say('Start class at the same moment', rs, `different sessions: ${ids.length}`);
    const last = go(start()); const session = last.json('session_id');
    const fresh = () => go(t('POST', '/teacher/qr/refresh', { session_id: session })).json('token');

    // 2. One student sends the final check-in ten times.
    rs = together(Array(N).fill(await ready(students[0], fresh())));
    say('One student checks in ten times at once', rs, `saved: ${rs.filter((r) => r.status === 200 && !r.json('already_clocked_in')).length}`);

    // 3. A whole row of students at the same instant.
    let token = fresh(); let list = [];
    for (const s of students.slice(1, 5)) list.push(await ready(s, token));
    rs = together(list); say('Four students at the same moment', rs);

    // 4. The teacher marks a student while that student checks in.
    token = fresh();
    const mine = await ready(students[5], token);
    const mark = t('POST', '/teacher/qr/override', { session_id: session, student_id: students[5].row[3], status: 'Late' });
    rs = together([mine, mark, mine, mark]); say('Teacher marks and student checks in together', rs);

    // 5. The new QR is asked for many times.
    rs = together(Array.from({ length: N }, () => t('POST', '/teacher/qr/refresh', { session_id: session })));
    say('QR replaced ten times at once', rs, `different codes: ${new Set(rs.map((r) => r.json('token'))).size}`);

    // 6. The class is stopped in the same moment as a check-in.
    token = fresh();
    const late = await ready(students[6], token);
    rs = together([t('POST', '/teacher/qr/stop', { session_id: session }), late]); say('Class stopped during a check-in', rs, rs.map((r) => String(r.body).slice(0, 90)).join(' | '));

    // 7. Someone else's class, and a student who is not in it.
    rs = [go(as(other)('POST', '/teacher/qr/start', { subject_code: teacher.row[1] })), go(as(other)('GET', `/teacher/qr/clockins?session_id=${session}`)), go(as(outsider)('POST', '/qr/scan-process', Object.assign({ token }, place())))];
    say('Wrong teacher twice, wrong student once', rs);

    // 8. A parent presses Send ten times.
    const excuse = as(parent)('POST', '/parent/excuse', { attendance_id: parent.row[2], reason: 'Medical appointment' });
    rs = together(Array(N).fill(excuse)); say('Parent sends the same excuse ten times', rs);
    rs = [go(as(parent2)('POST', '/parent/excuse', { attendance_id: parent.row[2], reason: 'Not my child' }))]; say("Another parent's child", rs);

    // The class teacher approves and rejects that excuse in the same moment.
    const judge = person('teacher', data.teacher.findIndex((x) => x[0] === parent.row[3]));
    const id = (String(go(as(judge)('GET', '/teacher/excuse-reviews', null, false)).body).match(/approveExcuse\((\d+)\)/) || [])[1];
    const verdict = (v) => as(judge)('POST', `/teacher/excuse/${id}/${v}`, { admin_notes: 'Load test' });
    rs = together([verdict('approve'), verdict('reject'), verdict('approve'), verdict('reject')]); say('Excuse approved and rejected together', rs, `excuse ${id}`);

    // 9. Two administrators create the same department, then change it together.
    const dept = (a, name) => as(a)('POST', '/admin/departments', { name, code: 'K6RACE' });
    rs = together(Array.from({ length: N }, (_, i) => dept(i % 2 ? admin : admin2, 'K6 Race'))); say('Two administrators create the same department', rs);

    // 10. The same person signs in from many places.
    rs = together(Array.from({ length: N }, () => as(students[7])('GET', '/home', null, false))); say('One student opens ten pages at once', rs);
    check(null, { 'reached the end': () => true });
}
