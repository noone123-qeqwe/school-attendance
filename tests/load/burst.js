// A crowd that suddenly opens the sign-in page, next to a normal run. Shows whether the others can go on afterwards.
import http from 'k6/http';
import { sleep } from 'k6';
import { Counter } from 'k6/metrics';

const answered = new Counter('burst_answered');
const lost = new Counter('burst_lost');
export const options = { vus: Number(__ENV.USERS || 200), duration: __ENV.LONG || '30s', gracefulStop: '30s' };

export default function () {
    const r = http.get(`${__ENV.BASE || 'http://app'}/login`, { timeout: '20s', headers: { 'X-Forwarded-Proto': 'https', 'Accept-Encoding': 'gzip', 'CF-Connecting-IP': `12.0.${__VU >> 8}.${__VU & 255}` } });
    (r.status === 200 ? answered : lost).add(1);
    sleep(1);
}

export function handleSummary(d) {
    const n = (k) => (d.metrics[k] ? d.metrics[k].values.count : 0);
    return { stdout: `burst: ${options.vus} people, ${n('burst_answered')} pages answered, ${n('burst_lost')} not\n` };
}
