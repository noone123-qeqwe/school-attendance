@php
    $firstDate = \Carbon\Carbon::create($year, $month, 1);
    $today = now('Asia/Manila')->toDateString();
    $leadingDays = $firstDate->dayOfWeek;
    $prevMonthLast = $firstDate->copy()->subDay();
    $totalCells = $leadingDays + $firstDate->daysInMonth;
    $trailingDays = (7 - ($totalCells % 7)) % 7;
    $nextMonthFirst = $firstDate->copy()->addMonth();
@endphp
<div class="scal-grid" id="scalGrid" data-circle-rows aria-label="Calendar days" data-month="{{ $firstDate->format('Y-m') }}">
    @for($offset = $leadingDays - 1; $offset >= 0; $offset--)
        @php($outDate = $prevMonthLast->copy()->subDays($offset))
        <button type="button" @class(['scal-tile', 'is-outside', 'sunday' => $outDate->isSunday(), 'saturday' => $outDate->isSaturday()])
                data-outside-date="{{ $outDate->toDateString() }}"
                aria-label="Go to {{ $outDate->format('F j, Y') }}"
                tabindex="-1">
            <span class="scal-head"><span class="scal-num">{{ $outDate->day }}</span></span>
        </button>
    @endfor
    @for($day = 1; $day <= $firstDate->daysInMonth; $day++)
        @php($date = $firstDate->copy()->day($day))
        @php($isToday = $date->toDateString() === $today)
        <button type="button" @class(['scal-tile', 'sunday' => $date->isSunday(), 'saturday' => $date->isSaturday(), 'today' => $isToday])
                data-date="{{ $date->toDateString() }}" aria-label="{{ $date->format('F j, Y') }}{{ $isToday ? ', Today' : '' }}"
                @if($isToday) aria-current="date" @endif
                aria-controls="sdDesktopDayInspector">
            <span class="scal-head"><span class="scal-num">{{ $day }}</span>@if($isToday)<span class="scal-today-tag" aria-hidden="true">Today</span>@endif</span>
            <span class="scal-marks" aria-hidden="true"></span>
        </button>
    @endfor
    @for($t = 1; $t <= $trailingDays; $t++)
        @php($outDate = $nextMonthFirst->copy()->day($t))
        <button type="button" @class(['scal-tile', 'is-outside', 'sunday' => $outDate->isSunday(), 'saturday' => $outDate->isSaturday()])
                data-outside-date="{{ $outDate->toDateString() }}"
                aria-label="Go to {{ $outDate->format('F j, Y') }}"
                tabindex="-1">
            <span class="scal-head"><span class="scal-num">{{ $outDate->day }}</span></span>
        </button>
    @endfor
</div>
<div class="scal-load-feedback">
    <p id="scalLoadStatus" role="status"></p>
    <button type="button" class="sf-btn sf-btn-ghost sf-btn-sm pf-btn pf-btn-ghost is-sm ent-btn ent-btn-ghost" id="scalRetryButton" hidden>Retry loading details</button>
</div>

<script @cspNonce>
const calendarGrid = document.getElementById('scalGrid');
const calendarLoadStatus = document.getElementById('scalLoadStatus');
const calendarRetry = document.getElementById('scalRetryButton');
const CALENDAR_SERVER_TODAY = @js($today);
let calendarMonthRequest;

calendarGrid.addEventListener('click', event => {
    const day = event.target.closest('button[data-date]');
    if (day) {
        // The pressed day grows into the day's panel. Arrow keys change it at once.
        window.Motion.grow(day, document.querySelector('[data-calendar-day]'), () => scalDayClick(day.dataset.date));
        calendarRevealDay();
        return;
    }
    const outside = event.target.closest('button[data-outside-date]');
    if (outside && typeof scalJumpToDate === 'function') {
        scalJumpToDate(outside.dataset.outsideDate);
    }
});
calendarGrid.addEventListener('keydown', event => {
    const active = event.target.closest('button[data-date]');
    if (!active) return;
    const stepMap = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
    const delta = stepMap[event.key];
    if (!delta) return;
    event.preventDefault();
    const dt = new Date(active.dataset.date + 'T00:00:00');
    dt.setDate(dt.getDate() + delta);
    const targetStr = dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0');
    const sameMonthBtn = calendarGrid.querySelector('button[data-date="' + targetStr + '"]');
    if (sameMonthBtn) {
        sameMonthBtn.focus();
        scalDayClick(targetStr);
    } else if (typeof scalJumpToDate === 'function') {
        scalJumpToDate(targetStr);
    }
});
calendarRetry.addEventListener('click', () => scalLoadAndRender('none'));

function calendarEl(tag, className, text) {
    const el = document.createElement(tag);
    el.className = className;
    if (text !== undefined) el.textContent = text;
    return el;
}

function calendarTileHead(day, isToday = false) {
    const head = calendarEl('span', 'scal-head');
    head.append(calendarEl('span', 'scal-num', day));
    if (isToday) {
        const tag = calendarEl('span', 'scal-today-tag', 'Today');
        tag.setAttribute('aria-hidden', 'true');
        head.append(tag);
    }
    return head;
}

/* On a phone the chosen day is listed below the month: bring it into view. */
function calendarRevealDay() {
    const panel = document.querySelector('[data-calendar-day]');
    // The list behind "+N" is open: moving the page would carry it away.
    if (document.querySelector('.circle-list')) return;
    if (!panel || panel.getBoundingClientRect().top < calendarGrid.getBoundingClientRect().bottom) return;
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    panel.scrollIntoView({ block: 'nearest', behavior: calm ? 'auto' : 'smooth' });
}

const CALENDAR_CLASS_KINDS = ['present', 'late', 'excused', 'absent'];

/* What an entry means on the calendar. Null for a status the page does not know. */
function calendarKind(event) {
    const type = (event.type || '').toLowerCase();
    if (type !== 'attendance') return type === 'exam' || type === 'holiday' ? type : 'event';
    const status = (event.status || '').toLowerCase();
    if (event.excused) return 'excused';
    if (status === 'escaped') return 'absent';
    return CALENDAR_CLASS_KINDS.includes(status) ? status : null;
}

/* Exams first, then holidays, then everything else. */
function calendarCampusFirst(events) {
    const order = ['exam', 'holiday', 'event'];
    return events
        .filter(event => calendarKind(event) && (event.type || '').toLowerCase() !== 'attendance')
        .sort((a, b) => order.indexOf(calendarKind(a)) - order.indexOf(calendarKind(b)));
}

/* "10:00 AM – 11:30 AM", or "All day" when no time was set. */
function calendarEventTime(event) {
    if (event.time_string) return event.time_string;
    const clock = value => {
        const [hour, minute] = String(value || '').split('T')[1]?.split(':').map(Number) ?? [];
        return Number.isInteger(hour) ? (hour % 12 || 12) + ':' + String(minute).padStart(2, '0') + (hour < 12 ? ' AM' : ' PM') : '';
    };
    const start = clock(event.start);
    const end = clock(event.end);
    if (event.allDay || !start || (start === '12:00 AM' && end === '11:59 PM')) return 'All day';
    return end && end !== '11:59 PM' ? start + ' – ' + end : start;
}

/* This month's dates with today and later first, and where the earlier ones begin. */
// Dates that have passed wait behind one line. It stays open while the person picks between them.
let calendarEarlierOpen = false;
function calendarEarlierGroup(list, count) {
    const box = document.createElement('details');
    box.className = 'more ac-earlier';
    box.open = calendarEarlierOpen;
    box.addEventListener('toggle', () => { calendarEarlierOpen = box.open; });
    const line = document.createElement('summary');
    const label = document.createElement('span');
    label.className = 'more-label';
    label.textContent = 'Earlier this month';
    const hint = document.createElement('small');
    hint.className = 'more-hint';
    hint.textContent = String(count);
    line.append(label, hint);
    const body = document.createElement('div');
    body.className = 'more-body';
    box.append(line, body);
    list.appendChild(box);
    return body;
}

function calendarUpcomingFirst(highlights) {
    const later = highlights.filter(item => item.dateStr >= CALENDAR_SERVER_TODAY);
    const earlier = highlights.filter(item => item.dateStr < CALENDAR_SERVER_TODAY);
    return { items: [...later, ...earlier], earlierFrom: later.length && earlier.length ? later.length : -1 };
}

function calendarCounts(events) {
    const counts = { present: 0, late: 0, excused: 0, absent: 0, campus: 0 };
    for (const event of events) {
        const kind = calendarKind(event);
        if (CALENDAR_CLASS_KINDS.includes(kind)) counts[kind]++;
        else if (kind) counts.campus++;
    }
    counts.classes = counts.present + counts.late + counts.excused + counts.absent;
    return counts;
}

/* What the day holds, in words: events by name, then classes with the worst result first. */
function renderCalendarTile(tile, events) {
    const marks = tile.querySelector('.scal-marks');
    const counts = calendarCounts(events);
    const campus = calendarCampusFirst(events);
    const spoken = [];
    marks.replaceChildren();

    if (campus.length) {
        const chip = calendarEl('span', 'scal-chip is-' + calendarKind(campus[0]));
        chip.append(calendarEl('span', 'scal-chip-name', campus[0].title || 'Event'));
        if (campus.length > 1) chip.append(calendarEl('span', 'scal-chip-more', '+' + (campus.length - 1)));
        chip.dataset.label = campus.map(event => event.title || 'Event').join(', ');
        marks.append(chip);
        spoken.push(...campus.map(event => event.title || 'Event'));
    }
    for (const kind of ['absent', 'late', 'excused', 'present']) {
        if (!counts[kind]) continue;
        spoken.push(counts[kind] + ' ' + kind);
        marks.append(calendarEl('span', 'scal-chip is-' + kind, counts[kind] + ' ' + kind));
    }

    tile.dataset.label ??= tile.getAttribute('aria-label');
    tile.setAttribute('aria-label', [tile.dataset.label, ...spoken].join(', '));
}

/* Month totals. An excused or late class still counts as attended here. */
function renderCalendarSummary(ids, eventMap, state) {
    const counts = calendarCounts(Object.values(eventMap).flat());
    for (const kind of [...CALENDAR_CLASS_KINDS, 'campus']) {
        document.getElementById(ids[kind]).textContent = state === 'ready' ? counts[kind] : '—';
    }
    const rate = document.getElementById(ids.rate);
    const bar = document.getElementById(ids.bar);
    bar.replaceChildren();
    if (state !== 'ready' || !counts.classes) {
        rate.textContent = state === 'ready' ? 'No classes' : '—';
        return;
    }
    rate.textContent = Math.round((counts.classes - counts.absent) / counts.classes * 100) + '%';
    for (const kind of CALENDAR_CLASS_KINDS) {
        if (!counts[kind]) continue;
        const part = calendarEl('span', 'is-' + kind);
        part.style.flexGrow = counts[kind];
        bar.append(part);
    }
}

/* Badge for a selected day with several entries; a single entry already says it. */
function calendarDayBadge(events) {
    if (events.length < 2) return null;
    const counts = calendarCounts(events);
    if (counts.classes) {
        const kind = ['absent', 'late', 'excused', 'present'].find(name => counts[name]);
        return { kind, text: (counts.present + counts.late) + ' of ' + counts.classes + ' attended' };
    }
    const kind = events.map(calendarKind).find(Boolean);
    return kind ? { kind, text: events.length + ' events' } : null;
}

/* The Today button rests while today is already the selected day. */
function calendarAtToday(dateStr) {
    document.getElementById('scalTodayBtn')?.setAttribute('aria-disabled', String(dateStr === CALENDAR_SERVER_TODAY));
}

function calendarClassTime(event) {
    if (event.time_string) return event.time_string;
    return calendarKind(event) === 'absent' || calendarKind(event) === 'excused' ? 'No check-in' : 'Checked in';
}

function calendarMonthKey(year, month) {
    return year + '-' + String(month).padStart(2, '0');
}

function calendarRelativeLabel(dateStr, todayStr) {
    const ref = todayStr || CALENDAR_SERVER_TODAY;
    if (!dateStr || !ref) return '';
    const d1 = new Date(ref + 'T00:00:00');
    const d2 = new Date(dateStr + 'T00:00:00');
    const diff = Math.round((d2 - d1) / 86400000);
    if (diff === 0) return 'Today';
    if (diff === 1) return 'Tomorrow';
    if (diff === -1) return 'Yesterday';
    if (diff > 1) return 'In ' + diff + 'd';
    return Math.abs(diff) + 'd ago';
}

function groupCalendarEventsByDate(data, year, month) {
    const key = calendarMonthKey(year, month);
    const start = key + '-01';
    const end = key + '-' + String(new Date(year, month, 0).getDate()).padStart(2, '0');
    const grouped = {};
    if (!Array.isArray(data)) return grouped;
    for (const event of data) {
        const date = typeof event?.start === 'string' ? event.start.split('T')[0] : '';
        if (date.length === 10 && date >= start && date <= end) {
            (grouped[date] ??= []).push(event);
        }
    }
    return grouped;
}

function renderCalendarDates(year, month, monthName) {
    const key = calendarMonthKey(year, month);
    if (calendarGrid.dataset.month === key) return;

    const firstDay = new Date(year, month - 1, 1).getDay();
    const dayCount = new Date(year, month, 0).getDate();
    const prevLastDate = new Date(year, month - 1, 0);
    const prevYear = prevLastDate.getFullYear();
    const prevMonth = prevLastDate.getMonth() + 1;
    const prevDayCount = prevLastDate.getDate();
    const nextFirstDate = new Date(year, month, 1);
    const nextYear = nextFirstDate.getFullYear();
    const nextMonth = nextFirstDate.getMonth() + 1;
    const totalCells = firstDay + dayCount;
    const trailingDays = (7 - (totalCells % 7)) % 7;

    const today = new Date();
    const todayDate = CALENDAR_SERVER_TODAY || (calendarMonthKey(today.getFullYear(), today.getMonth() + 1) + '-' + String(today.getDate()).padStart(2, '0'));
    const tiles = document.createDocumentFragment();

    for (let offset = firstDay - 1; offset >= 0; offset--) {
        const dNum = prevDayCount - offset;
        const outStr = calendarMonthKey(prevYear, prevMonth) + '-' + String(dNum).padStart(2, '0');
        const col = (firstDay - 1 - offset) % 7;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'scal-tile is-outside' + (col === 0 ? ' sunday' : (col === 6 ? ' saturday' : ''));
        btn.dataset.outsideDate = outStr;
        btn.tabIndex = -1;
        btn.setAttribute('aria-label', 'Go to ' + outStr);
        btn.append(calendarTileHead(dNum));
        tiles.append(btn);
    }
    for (let day = 1; day <= dayCount; day++) {
        const date = key + '-' + String(day).padStart(2, '0');
        const col = (firstDay + day - 1) % 7;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'scal-tile';
        button.classList.toggle('sunday', col === 0);
        button.classList.toggle('saturday', col === 6);
        const isToday = date === todayDate;
        button.classList.toggle('today', isToday);
        button.dataset.date = date;
        button.setAttribute('aria-label', monthName + ' ' + day + ', ' + year + (isToday ? ', Today' : ''));
        if (isToday) button.setAttribute('aria-current', 'date');
        button.setAttribute('aria-controls', 'sdDesktopDayInspector');

        button.append(calendarTileHead(day, isToday), calendarEl('span', 'scal-marks'));
        button.lastChild.setAttribute('aria-hidden', 'true');
        tiles.append(button);
    }
    for (let t = 1; t <= trailingDays; t++) {
        const outStr = calendarMonthKey(nextYear, nextMonth) + '-' + String(t).padStart(2, '0');
        const col = (totalCells + t - 1) % 7;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'scal-tile is-outside' + (col === 0 ? ' sunday' : (col === 6 ? ' saturday' : ''));
        btn.dataset.outsideDate = outStr;
        btn.tabIndex = -1;
        btn.setAttribute('aria-label', 'Go to ' + outStr);
        btn.append(calendarTileHead(t));
        tiles.append(btn);
    }
    calendarGrid.replaceChildren(tiles);
    calendarGrid.dataset.month = key;
}

async function loadCalendarMonth(endpoint, year, month, update, childId = null) {
    calendarMonthRequest?.abort();
    const request = new AbortController();
    calendarMonthRequest = request;
    const key = calendarMonthKey(year, month);
    const start = key + '-01';
    const end = key + '-' + new Date(year, month, 0).getDate();
    const url = new URL(endpoint, location.origin);
    url.search = new URLSearchParams({ start, end });
    if (childId !== null) url.searchParams.set('child_id', childId);

    calendarLoadStatus.textContent = 'Loading attendance and events…';
    calendarRetry.hidden = true;
    update('loading', {});
    const timer = setTimeout(() => request.abort(), 12000);
    let events;
    try {
        const response = await fetch(url, {
            signal: request.signal,
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error('Calendar request failed');
        const data = await response.json();
        if (!Array.isArray(data)) throw new Error('Invalid calendar response');

        events = {};
        for (const event of data) {
            const date = typeof event?.start === 'string' ? event.start.split('T')[0] : '';
            if (date.length === 10 && date >= start && date <= end) {
                (events[date] ??= []).push(event);
            }
        }
    } catch (error) {
        if (request !== calendarMonthRequest) return;
        calendarLoadStatus.textContent = 'Attendance and events couldn’t load for this month.';
        calendarRetry.hidden = false;
        update('error', {});
        return;
    } finally {
        clearTimeout(timer);
    }

    if (request !== calendarMonthRequest) return;
    calendarLoadStatus.textContent = '';
    update('ready', events);
}
</script>
