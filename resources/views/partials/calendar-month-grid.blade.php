@php
    $firstDate = \Carbon\Carbon::create($year, $month, 1);
    $today = now('Asia/Manila')->toDateString();
    $leadingDays = $firstDate->dayOfWeek;
    $prevMonthLast = $firstDate->copy()->subDay();
    $totalCells = $leadingDays + $firstDate->daysInMonth;
    $trailingDays = (7 - ($totalCells % 7)) % 7;
    $nextMonthFirst = $firstDate->copy()->addMonth();
@endphp
<div class="scal-grid" id="scalGrid" aria-label="Calendar days" data-month="{{ $firstDate->format('Y-m') }}">
    @for($offset = $leadingDays - 1; $offset >= 0; $offset--)
        @php($outDate = $prevMonthLast->copy()->subDays($offset))
        <button type="button" @class(['scal-tile', 'is-outside', 'sunday' => $outDate->isSunday(), 'saturday' => $outDate->isSaturday()])
                data-outside-date="{{ $outDate->toDateString() }}"
                aria-label="Go to {{ $outDate->format('F j, Y') }}"
                tabindex="-1">
            <span class="scal-num">{{ $outDate->day }}</span>
        </button>
    @endfor
    @for($day = 1; $day <= $firstDate->daysInMonth; $day++)
        @php($date = $firstDate->copy()->day($day))
        @php($isToday = $date->toDateString() === $today)
        <button type="button" @class(['scal-tile', 'sunday' => $date->isSunday(), 'saturday' => $date->isSaturday(), 'today' => $isToday])
                data-date="{{ $date->toDateString() }}" aria-label="{{ $date->format('F j, Y') }}{{ $isToday ? ', Today' : '' }}"
                @if($isToday) aria-current="date" @endif
                aria-controls="sdDesktopDayInspector">
            <span class="scal-num">{{ $day }}</span>
            @if($isToday)<span class="scal-today-tag" aria-hidden="true">Today</span>@endif
            <span class="scal-dots-row" aria-hidden="true"></span>
        </button>
    @endfor
    @for($t = 1; $t <= $trailingDays; $t++)
        @php($outDate = $nextMonthFirst->copy()->day($t))
        <button type="button" @class(['scal-tile', 'is-outside', 'sunday' => $outDate->isSunday(), 'saturday' => $outDate->isSaturday()])
                data-outside-date="{{ $outDate->toDateString() }}"
                aria-label="Go to {{ $outDate->format('F j, Y') }}"
                tabindex="-1">
            <span class="scal-num">{{ $outDate->day }}</span>
        </button>
    @endfor
</div>
<div class="scal-load-feedback">
    <p id="scalLoadStatus" role="status"></p>
    <button type="button" class="sf-btn sf-btn-ghost sf-btn-sm pf-btn pf-btn-ghost is-sm ent-btn ent-btn-ghost" id="scalRetryButton" hidden>Retry loading details</button>
</div>

<style>
    /* Nocturne Chronicle — Precision 1px Hairline Calendar Matrix (Student & Parent) */
    #scalGrid {
        display: grid !important;
        grid-template-columns: repeat(7, minmax(0, 1fr)) !important;
        gap: 1px !important;
        padding: 0 !important;
        border-radius: 12px;
        overflow: hidden;
        background: rgba(255, 255, 255, 0.075);
        border: 1px solid rgba(255, 255, 255, 0.08);
    }
    #scalGrid .scal-tile {
        position: relative;
        min-width: 0 !important;
        width: 100% !important;
        aspect-ratio: auto !important;
        height: 56px;
        min-height: 56px;
        margin: 0 !important;
        padding: 6px 2px 5px !important;
        border: none !important;
        border-radius: 0 !important;
        background: #160C10;
        color: #F2ECEF;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 4px;
        box-shadow: none;
        transform: none !important;
        transition: background-color 140ms ease, box-shadow 140ms ease, color 140ms ease;
    }
    #scalGrid .scal-tile.sunday,
    #scalGrid .scal-tile.saturday {
        background: #130A0D;
    }
    #scalGrid .scal-tile.is-outside {
        background: #0F080A !important;
        color: rgba(176, 152, 160, 0.34) !important;
        cursor: pointer;
    }
    #scalGrid .scal-tile.is-outside .scal-num {
        color: rgba(176, 152, 160, 0.34) !important;
        font-weight: 500;
    }
    #scalGrid .scal-tile.is-outside:hover {
        background: #1B1014 !important;
    }
    #scalGrid .scal-tile.is-outside:hover .scal-num {
        color: rgba(226, 210, 216, 0.72) !important;
    }
    #scalGrid .scal-tile:not(.is-outside):not(.today):hover {
        background: #211318;
    }
    #scalGrid .scal-tile:focus-visible {
        outline: none;
        box-shadow: inset 0 0 0 2px #E5C7CF !important;
        z-index: 3;
    }
    #scalGrid .scal-tile .scal-num {
        font-size: 13px;
        font-weight: 600;
        line-height: 1;
        font-variant-numeric: tabular-nums;
        letter-spacing: -0.01em;
    }
    #scalGrid .scal-tile.sunday:not(.is-outside):not(.today):not(.is-selected-day):not(.is-selected) .scal-num {
        color: #F08A9B;
    }
    /* Subtle luminous status surface tints */
    #scalGrid .scal-tile.status-present { background: linear-gradient(180deg, rgba(52, 211, 153, 0.12) 0%, rgba(52, 211, 153, 0.05) 100%); }
    #scalGrid .scal-tile.status-late { background: linear-gradient(180deg, rgba(245, 185, 76, 0.14) 0%, rgba(245, 185, 76, 0.05) 100%); }
    #scalGrid .scal-tile.status-absent { background: linear-gradient(180deg, rgba(244, 114, 134, 0.15) 0%, rgba(244, 114, 134, 0.06) 100%); }
    #scalGrid .scal-tile.status-excused { background: linear-gradient(180deg, rgba(96, 178, 240, 0.13) 0%, rgba(96, 178, 240, 0.05) 100%); }
    #scalGrid .scal-tile.status-holiday { background: linear-gradient(180deg, rgba(45, 212, 191, 0.14) 0%, rgba(45, 212, 191, 0.05) 100%); }
    #scalGrid .scal-tile.status-event { background: linear-gradient(180deg, rgba(167, 139, 250, 0.14) 0%, rgba(167, 139, 250, 0.05) 100%); }
    #scalGrid .scal-tile.status-exam { background: linear-gradient(180deg, rgba(216, 190, 196, 0.16) 0%, rgba(138, 48, 69, 0.14) 100%); }

    /* Selected day (distinct luminous oxblood-rose selection frame) */
    #scalGrid .scal-tile.is-selected-day:not(.today),
    #scalGrid .scal-tile.is-selected:not(.today) {
        background: linear-gradient(160deg, rgba(114, 38, 56, 0.88) 0%, rgba(72, 24, 36, 0.94) 100%) !important;
        box-shadow: inset 0 0 0 1.5px rgba(235, 210, 218, 0.72) !important;
        color: #FFFFFF !important;
        z-index: 2;
    }
    #scalGrid .scal-tile.is-selected-day:not(.today) .scal-num,
    #scalGrid .scal-tile.is-selected:not(.today) .scal-num {
        color: #FFFFFF !important;
        font-weight: 700;
    }

    /* Unmistakable current-date medallion spotlight */
    #scalGrid .scal-tile.today {
        gap: 3px;
        background: radial-gradient(circle at 50% 24%, rgba(154, 52, 76, 0.62) 0%, rgba(76, 26, 39, 0.72) 60%, rgba(34, 13, 20, 0.96) 100%) !important;
        box-shadow: inset 0 0 0 1.5px rgba(243, 240, 236, 0.86), inset 0 1px 0 rgba(255, 255, 255, 0.25) !important;
        z-index: 2;
    }
    #scalGrid .scal-tile.today::after {
        display: none !important;
    }
    #scalGrid .scal-tile.today:hover {
        box-shadow: inset 0 0 0 2px #FFFFFF !important;
    }
    #scalGrid .scal-tile.today .scal-num,
    #scalGrid .scal-tile.today.sunday .scal-num,
    #scalGrid .scal-tile.today.is-selected-day .scal-num,
    #scalGrid .scal-tile.today.is-selected .scal-num {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 24px;
        height: 24px;
        padding: 0 5px;
        border-radius: 999px;
        background: #F3F0EC;
        color: #180C10 !important;
        font-size: 12px;
        font-weight: 800;
        line-height: 1;
        box-shadow: 0 2px 10px rgba(243, 240, 236, 0.30);
    }
    #scalGrid .scal-today-tag {
        font-size: 7.5px;
        font-weight: 800;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: rgba(243, 240, 236, 0.92);
        line-height: 1;
    }
    #scalGrid .scal-tile.today .scal-dots-row:empty {
        display: none;
    }
    #scalGrid .scal-tile.today.is-selected-day,
    #scalGrid .scal-tile.today.is-selected {
        box-shadow: inset 0 0 0 2px #FFFFFF, 0 0 18px rgba(154, 52, 76, 0.34) !important;
        z-index: 3;
    }
    @media (max-width: 767.98px) {
        #scalGrid .scal-tile {
            height: 48px;
            min-height: 48px;
            padding: 4px 1px !important;
            gap: 3px;
        }
        #scalGrid .scal-tile .scal-num {
            font-size: 12.5px;
        }
        #scalGrid .scal-tile.today .scal-num {
            min-width: 22px;
            height: 22px;
            font-size: 11.5px;
        }
    }
    @media (max-width: 420px) {
        #scalGrid .scal-today-tag { display: none; }
    }
    .scal-load-feedback:has(#scalLoadStatus:empty) { display: none; }
    .scal-load-feedback { margin-top: 10px; color: inherit; opacity: 0.78; font-size: .8125rem; }
    .scal-load-feedback p { margin: 0; }
    .scal-load-feedback button { margin-top: 8px; }
    .scal-load-feedback button[hidden] { display: none !important; }
</style>
<script @cspNonce>
const calendarGrid = document.getElementById('scalGrid');
const calendarLoadStatus = document.getElementById('scalLoadStatus');
const calendarRetry = document.getElementById('scalRetryButton');
const CALENDAR_SERVER_TODAY = @js($today);
let calendarMonthRequest;

calendarGrid.addEventListener('click', event => {
    const day = event.target.closest('button[data-date]');
    if (day) {
        scalDayClick(day.dataset.date);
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
        const num = document.createElement('span');
        num.className = 'scal-num';
        num.textContent = dNum;
        btn.append(num);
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

        const number = document.createElement('span');
        number.className = 'scal-num';
        number.textContent = day;
        const dots = document.createElement('span');
        dots.className = 'scal-dots-row';
        dots.setAttribute('aria-hidden', 'true');
        if (isToday) {
            const todayTag = document.createElement('span');
            todayTag.className = 'scal-today-tag';
            todayTag.setAttribute('aria-hidden', 'true');
            todayTag.textContent = 'Today';
            button.append(number, todayTag, dots);
        } else {
            button.append(number, dots);
        }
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
        const num = document.createElement('span');
        num.className = 'scal-num';
        num.textContent = t;
        btn.append(num);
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
