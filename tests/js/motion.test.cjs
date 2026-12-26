const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const css = read('public/css/motion.css');

test('every role, sign-in and registration load the shared motion last in the head', () => {
    for (const view of ['layouts/admin-shell', 'layouts/parent-shell', 'layouts/student-shell', 'layouts/teacher-shell', 'layouts/biometric-flow', 'layouts/app', 'auth/login', 'auth/register']) {
        assert.match(read(`resources/views/${view}.blade.php`), /@include\('partials\.motion-assets'\)\r?\n<\/head>/, view);
    }
});

test('reduced motion turns off every movement size', () => {
    const reduced = css.slice(css.indexOf('prefers-reduced-motion: reduce'));
    for (const size of ['press', 'icon', 'menu', 'card']) assert.match(reduced, new RegExp(`--mo-${size}-size: 1;`));
    assert.match(reduced, /--mo-rise: 0px;/);
});

test('leaving is quicker than arriving, and closed menus cannot be clicked', () => {
    const ms = (name) => Number(css.match(new RegExp(`--mo-${name}: (\\d+)ms`))[1]);
    assert.ok(ms('out') < ms('in'));
    assert.ok(ms('in') <= 200);
    assert.match(css, /-dropdown\):not\(\.open\) \{[^}]*pointer-events: none;/);
});

test('messages leave through the shared style in every role', () => {
    for (const role of ['admin', 'parent', 'student', 'teacher']) {
        assert.match(read(`public/js/${role}-frontend.js`), /toast\.classList\.add\('is-leaving'\)/, role);
    }
});
