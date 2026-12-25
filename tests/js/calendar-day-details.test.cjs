const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/partials/calendar-month-grid.blade.php'), 'utf8').replace(/\r\n/g, '\n');
const source = name => {
    const match = blade.match(new RegExp(`function ${name}\\([\\s\\S]*?\\n}`));
    assert.ok(match, `${name} is defined`);
    return match[0];
};
const { calendarCampusFirst, calendarEventTime, calendarUpcomingFirst } = new Function(`
    const CALENDAR_SERVER_TODAY = '2026-12-25';
    const CALENDAR_CLASS_KINDS = ['present', 'late', 'excused', 'absent'];
    ${['calendarKind', 'calendarCampusFirst', 'calendarEventTime', 'calendarUpcomingFirst'].map(source).join('\n')}
    return { calendarCampusFirst, calendarEventTime, calendarUpcomingFirst };
`)();

test('an exam leads a busy day, then the holiday, then other events', () => {
    const day = [
        { type: 'school_event', title: 'Library orientation' },
        { type: 'attendance', status: 'Late' },
        { type: 'holiday', title: 'Charter Day' },
        { type: 'exam', title: 'Midterm' },
        { type: 'class', title: 'Make-up class' },
    ];
    assert.deepEqual(calendarCampusFirst(day).map(event => event.title), ['Midterm', 'Charter Day', 'Library orientation', 'Make-up class']);
});

test('events show their real time, and All day only when none was set', () => {
    const at = (start, end) => calendarEventTime({ start: `2026-12-10T${start}`, end: `2026-12-10T${end}` });
    assert.equal(at('10:00:00', '11:30:00'), '10:00 AM – 11:30 AM');
    assert.equal(at('12:00:00', '13:05:00'), '12:00 PM – 1:05 PM');
    assert.equal(at('13:00:00', '23:59:59'), '1:00 PM');
    assert.equal(at('00:00:00', '23:59:59'), 'All day');
    assert.equal(calendarEventTime({ start: '2026-12-25', end: '2026-12-25', allDay: true }), 'All day');
});

test('today and later dates come before the earlier ones of the month', () => {
    const dates = list => list.map(dateStr => ({ dateStr }));
    const mixed = calendarUpcomingFirst(dates(['2026-12-04', '2026-12-25', '2026-12-30']));
    assert.deepEqual(mixed.items.map(item => item.dateStr), ['2026-12-25', '2026-12-30', '2026-12-04']);
    assert.equal(mixed.earlierFrom, 2);
    assert.equal(calendarUpcomingFirst(dates(['2026-11-02', '2026-11-30'])).earlierFrom, -1);
});
