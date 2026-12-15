@php
    $firstDate = \Carbon\Carbon::create($year, $month, 1);
    $today = now('Asia/Manila')->toDateString();
@endphp
<div class="scal-grid" id="scalGrid" aria-label="Calendar days" data-month="{{ $firstDate->format('Y-m') }}">
    @for($offset = 0; $offset < $firstDate->dayOfWeek; $offset++)
        <div class="scal-tile empty" aria-hidden="true"></div>
    @endfor
    @for($day = 1; $day <= $firstDate->daysInMonth; $day++)
        @php($date = $firstDate->copy()->day($day))
        @php($isToday = $date->toDateString() === $today)
        <button type="button" @class(['scal-tile', 'sunday' => $date->isSunday(), 'today' => $isToday])
                data-date="{{ $date->toDateString() }}" aria-label="{{ $date->format('F j, Y') }}{{ $isToday ? ', Today' : '' }}"
                @if($isToday) aria-current="date" @endif
                aria-controls="sdDesktopDayInspector">
            <span class="scal-num">{{ $day }}</span>
            @if($isToday)<span class="scal-today-tag" aria-hidden="true">Today</span>@endif
            <span class="scal-dots-row" aria-hidden="true"></span>
        </button>
    @endfor
</div>
<div class="scal-load-feedback">
    <p id="scalLoadStatus" role="status"></p>
    <button type="button" class="sf-btn sf-btn-ghost sf-btn-sm ent-btn ent-btn-ghost" id="scalRetryButton" hidden>Retry loading details</button>
</div>

<style>
    .scal-grid button[data-date] { min-width: 0; padding: 0; }
    /* Unmistakable current-date highlight across Student & Parent calendars */
    #scalGrid .scal-tile.today {
        gap: 2px;
        background: linear-gradient(155deg, rgba(138, 48, 69, 0.64) 0%, rgba(78, 28, 40, 0.52) 58%, rgba(36, 14, 21, 0.92) 100%) !important;
        border: 2px solid #F3F0EC !important;
        box-shadow: 0 0 0 2px rgba(243, 240, 236, 0.22), 0 8px 18px rgba(78, 28, 40, 0.45), inset 0 1px 0 rgba(255, 255, 255, 0.26) !important;
    }
    #scalGrid .scal-tile.today::after {
        display: none !important;
    }
    #scalGrid .scal-tile.today:hover {
        border-color: #FFFFFF !important;
    }
    #scalGrid .scal-tile.today .scal-num,
    #scalGrid .scal-tile.today.sunday .scal-num,
    #scalGrid .scal-tile.today.is-selected-day .scal-num,
    #scalGrid .scal-tile.today.is-selected .scal-num {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 22px;
        height: 22px;
        padding: 0 5px;
        border-radius: 999px;
        background: #F3F0EC;
        color: #180C10 !important;
        font-size: 12px;
        font-weight: 800;
        line-height: 1;
        box-shadow: 0 2px 8px rgba(243, 240, 236, 0.34);
    }
    #scalGrid .scal-today-tag {
        font-size: 8px;
        font-weight: 800;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: #F3F0EC;
        line-height: 1;
    }
    #scalGrid .scal-tile.today .scal-dots-row:empty {
        display: none;
    }
    #scalGrid .scal-tile.today.is-selected-day,
    #scalGrid .scal-tile.today.is-selected {
        box-shadow: 0 0 0 3px rgba(243, 240, 236, 0.32), 0 10px 22px rgba(78, 28, 40, 0.56) !important;
    }
    @media (max-width: 420px) {
        #scalGrid .scal-today-tag { display: none; }
    }
    .scal-load-feedback:has(#scalLoadStatus:empty) { display: none; }
    .scal-load-feedback { margin-top: 12px; color: inherit; opacity: 0.78; font-size: .8125rem; }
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
    if (day) scalDayClick(day.dataset.date);
});
calendarRetry.addEventListener('click', () => scalLoadAndRender('none'));

function calendarMonthKey(year, month) {
    return year + '-' + String(month).padStart(2, '0');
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
    const today = new Date();
    const todayDate = CALENDAR_SERVER_TODAY || (calendarMonthKey(today.getFullYear(), today.getMonth() + 1) + '-' + String(today.getDate()).padStart(2, '0'));
    const tiles = document.createDocumentFragment();

    for (let offset = 0; offset < firstDay; offset++) {
        const spacer = document.createElement('div');
        spacer.className = 'scal-tile empty';
        spacer.setAttribute('aria-hidden', 'true');
        tiles.append(spacer);
    }
    for (let day = 1; day <= dayCount; day++) {
        const date = key + '-' + String(day).padStart(2, '0');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'scal-tile';
        button.classList.toggle('sunday', (firstDay + day - 1) % 7 === 0);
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
