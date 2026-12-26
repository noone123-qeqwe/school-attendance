const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const read = (file) => fs.readFileSync(file, 'utf8');

test('the compact layer reaches every signed-in page and names no colour', () => {
    const shared = read('resources/views/partials/motion-assets.blade.php');
    assert.match(shared, /@auth[\s\S]*css\/compact-ui\.css[\s\S]*js\/compact-ui\.js[\s\S]*@endauth/);
    const css = read('public/css/compact-ui.css').replace(/\/\*[\s\S]*?\*\//g, '');
    assert.doesNotMatch(css, /:[^;{}]*(#[0-9a-f]{3,8}\b|rgba?\(|hsla?\(|oklch\()/i);
    assert.doesNotMatch(css, /--(oc|af|tf|sf|pf)-[\w-]+\s*:/);
});

test('row menus keep every action of the row', () => {
    const rows = read('resources/views/admin/students/_rows.blade.php');
    const menu = rows.slice(rows.indexOf('<x-action-menu'), rows.indexOf('</x-action-menu>'));
    for (const route of ['admin.student.edit', 'admin.student.destroy']) assert.ok(menu.includes(route), route);
});

test('every calendar grid counts its circles and draws all of them', () => {
    for (const view of ['partials/calendar-month-grid', 'instructor/calendar', 'admin/calendar']) {
        assert.match(read(`resources/views/${view}.blade.php`), /data-circle-rows/, view);
    }
    assert.doesNotMatch(read('resources/views/partials/calendar-month-grid.blade.php'), /childElementCount < 3/);
    assert.doesNotMatch(read('resources/views/instructor/calendar.blade.php'), /typesPresent\.slice/);
    assert.match(read('public/css/attendance-calendar.css'), /\.circle-stack\[data-more\]::after \{\s*content: attr\(data-more\)/);
});

test('the count beside the first circle follows the circles that are there', () => {
    const source = read('public/js/compact-ui.js');
    const from = source.indexOf('const circlesIn'), to = source.indexOf('const circleList');
    const countCircles = vm.runInNewContext(`(() => { ${source.slice(from, to)}; return countCircles; })()`);
    const circle = (hidden = false) => ({ hidden, first: false, classList: { toggle(name, on) { this.owner.first = on; } } });
    const row = (...circles) => { circles.forEach((c) => { c.classList.owner = c; }); return { children: circles, dataset: {}, classList: { add() {} } }; };
    for (let total = 1; total <= 5; total++) {
        const day = row(...Array.from({ length: total }, () => circle()));
        countCircles(day);
        assert.equal(day.dataset.more, total > 1 ? `+${total - 1}` : undefined);
        assert.deepEqual(day.children.map((c) => c.first), day.children.map((_, i) => i === 0));
    }
    const filtered = row(circle(true), circle(), circle());
    countCircles(filtered);
    assert.equal(filtered.dataset.more, '+1');
    assert.equal(filtered.children[1].first, true);
    filtered.children[2].hidden = true;
    countCircles(filtered);
    assert.equal(filtered.dataset.more, undefined);
});
