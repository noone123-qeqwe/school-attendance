'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const HeadCount = require('../../public/js/head-count.js');

const student = (id, extra = {}) => ({
    id, name: `Student ${id}`, status: 'Present', raw_status: 'Present', is_checked_in: true, released: false, needs_check: false,
    verification_method: 'face', distance: '5m', checked_in_at: 1000 + id, selfie_url: null, ...extra,
});
const absent = (id) => student(id, { status: 'Absent', raw_status: 'Absent', is_checked_in: false, verification_method: 'manual' });

function box(mark = async () => true) {
    const store = new Map();
    const storage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: (k) => store.delete(k) };
    const root = { innerHTML: '', addEventListener() {}, querySelector: () => null, querySelectorAll: () => [] };
    return { hc: new HeadCount(root, { mark, storage }), root, storage };
}
const ids = (hc) => hc.view().names.map((n) => n.student.id);

test('it says if the room and the app match', () => {
    const { hc, root } = box();
    const class3 = [student(1), student(2), student(3)];
    hc.update(class3, 7);
    assert.equal(hc.view().kind, 'ask');
    for (const bad of ['', '  ', '-1', '2.5', 'x', '1000']) hc.count(bad);
    assert.equal(hc.view().kind, 'ask');
    hc.count('3');
    assert.equal(hc.view().kind, 'same');
    hc.count('2');
    assert.equal(hc.view().kind, 'more');
    assert.match(root.innerHTML, /1 too many/);
    hc.count('4');
    assert.equal(hc.view().kind, 'fewer');
    assert.match(root.innerHTML, /1 student in the room has not checked in/);
});

test('the most doubtful names come first and names are escaped', () => {
    const { hc, root } = box();
    hc.update([student(1), student(2, { status: 'Outside Area' }), student(3, { needs_check: true }), student(4, { distance: '22m' }),
        student(5, { verification_method: 'manual', name: '<b>x</b>' })], 7);
    hc.count('4');
    assert.deepEqual(ids(hc), [2, 3, 4, 1, 5]);
    assert.ok(!root.innerHTML.includes('<b>x'));
});

test('a fingerprint without a face and a doubtful location are called before the others', () => {
    const { hc } = box();
    hc.update([student(1), student(2, { fingerprint_only: true }), student(3, { fingerprint_only: true, needs_check: true }), student(4, { location_warning: 'mock' })], 7);
    hc.count('3');
    assert.deepEqual(ids(hc), [4, 3, 2, 1]);
    assert.deepEqual(hc.view().names.map((n) => n.why), ['Check location', 'Phone not confirmed', 'Fingerprint only', '']);
});

test('a student who is not here is marked absent, and is caught when checking in again', async () => {
    const calls = [];
    const { hc, root } = box(async (...args) => { calls.push(args); return true; });
    hc.update([student(1), student(2, { status: 'Late', raw_status: 'Late' })], 7);
    hc.count('1');
    await hc.act('out', 2, {});
    assert.deepEqual(calls, [[2, 'Absent']]);
    assert.equal(hc.view().kind, 'same');
    hc.update([student(1), absent(2)], 7);
    assert.equal(hc.view().kind, 'same');
    assert.match(root.innerHTML, /Undo/);

    hc.update([student(1), student(2)], 7);
    assert.equal(hc.view().kind, 'more');
    assert.equal(hc.view().names[0].student.id, 2);
    assert.match(root.innerHTML, /Checked in again/);
});

test('undo gives the old status back and does not hide the difference', async () => {
    const calls = [];
    const { hc } = box(async (...args) => { calls.push(args); return true; });
    hc.update([student(1), student(2, { status: 'Late', raw_status: 'Late' })], 7);
    hc.count('1');
    await hc.act('out', 2, {});
    hc.update([student(1), absent(2)], 7);
    await hc.act('undo', 2, {});
    assert.deepEqual(calls[1], [2, 'Late']);
    hc.update([student(1), student(2, { verification_method: 'manual' })], 7);
    assert.equal(hc.view().kind, 'more');
});

test('when marking fails the name stays on the list', async () => {
    const { hc } = box(async () => false);
    hc.update([student(1), student(2)], 7);
    hc.count('1');
    await hc.act('out', 2, {});
    assert.equal(hc.view().kind, 'more');
    assert.equal(hc.view().names.length, 2);
});

test('someone who checks in after the count is shown first, and "Here" counts them', async () => {
    const { hc } = box();
    hc.update([student(1), student(2)], 7);
    hc.count('2');
    hc.update([student(1), student(2), student(3)], 7);
    assert.equal(hc.view().kind, 'more');
    assert.deepEqual([hc.view().names[0].student.id, hc.view().names[0].why], [3, 'After your count']);
    await hc.act('here', 3, {});
    assert.equal(hc.view().kind, 'same');
});

test('a student the teacher marks is seen by the teacher', () => {
    const { hc } = box();
    // One is missing in the app: marking that student makes it match.
    hc.update([student(1)], 7);
    hc.count('2');
    hc.update([student(1), student(2, { verification_method: 'manual' })], 7);
    assert.equal(hc.view().kind, 'same');
    // A late student walks in afterwards and is marked by the teacher.
    hc.update([student(1), student(2, { verification_method: 'manual' }), student(3, { verification_method: 'manual' })], 7);
    assert.equal(hc.view().kind, 'same');
});

test('students who leave with permission do not break the count, and it survives a reload', () => {
    const { hc, storage } = box();
    hc.update([student(1), student(2)], 7);
    hc.count('2');
    hc.update([student(1), student(2, { released: true })], 7);
    assert.equal(hc.view().kind, 'same');

    const again = new HeadCount({ innerHTML: '', addEventListener() {}, querySelector: () => null, querySelectorAll: () => [] }, { mark: async () => true, storage });
    again.update([student(1), student(2, { released: true }), student(3)], 7);
    assert.equal(again.view().kind, 'more');
    again.update([student(1)], 8);
    assert.equal(again.view().kind, 'ask');
});

test('when everyone answers but it still does not match, it asks to count again', async () => {
    const { hc, root } = box();
    hc.update([student(1), student(2)], 7);
    hc.count('1');
    await hc.act('here', 1, {});
    await hc.act('here', 2, {});
    assert.match(root.innerHTML, /Count the room again/);
});
