@extends('layouts.app')

@section('page-title', 'Attendance & Calendar')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/attendance-calendar.css') }}?v={{ filemtime(public_path('css/attendance-calendar.css')) }}">
@endpush

@section('content')
@php
    $exportParams = array_filter([
        'year' => $year,
        'month' => $month,
        'status' => $filters['status'] ?? null,
        'q' => $filters['q'] ?? null,
        'record_date' => $filters['record_date'] ?? null,
    ]);
    $hasRecordFilters = !empty(array_filter($filters ?? []));
    $nowDate = now('Asia/Manila');
    $initialSelected = ($nowDate->year === (int) $year && $nowDate->month === (int) $month)
        ? $nowDate->copy()
        : \Carbon\Carbon::create($year, $month, 1);
@endphp

<div class="sf-cal-page-root">
    <header class="sf-page-head sf-cal-page-head">
        <div class="sf-cal-page-head-copy">
            <h1 data-same-title>Attendance &amp; Calendar</h1>
            <p>Your classes, school holidays and check-ins, month by month</p>
        </div>
        <div class="sf-page-actions sf-cal-page-actions">
            <a {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan')) }} class="sf-btn sf-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/></svg>
                <span>Check in</span>
            </a>
            <a href="#attendance-records" class="sf-btn sf-btn-secondary ac-jump">View history</a>
            <a href="{{ route('student.calendar.export-csv', $exportParams) }}" class="sf-btn sf-btn-secondary" download>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                <span>Export CSV</span>
            </a>
        </div>
    </header>

    {{-- Mobile Segmented Workspace Switcher --}}
    <div class="sf-cal-workspace-tabs"
         role="tablist"
         aria-label="Attendance workspace view"
         data-cal-workspace-tabs
         data-initial-tab="{{ $hasRecordFilters ? 'records' : 'calendar' }}">
        <button type="button"
                class="sf-cal-workspace-tab {{ !$hasRecordFilters ? 'active' : '' }}"
                role="tab"
                id="scalTabCalendar"
                aria-controls="scalWorkspaceCalendar"
                aria-selected="{{ !$hasRecordFilters ? 'true' : 'false' }}"
                tabindex="{{ !$hasRecordFilters ? '0' : '-1' }}"
                data-cal-workspace-tab="calendar">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>
            <span>Calendar</span>
        </button>
        <button type="button"
                class="sf-cal-workspace-tab {{ $hasRecordFilters ? 'active' : '' }}"
                role="tab"
                id="scalTabRecords"
                aria-controls="scalWorkspaceRecords"
                aria-selected="{{ $hasRecordFilters ? 'true' : 'false' }}"
                tabindex="{{ $hasRecordFilters ? '0' : '-1' }}"
                data-cal-workspace-tab="records">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="8" x2="21" y1="6" y2="6"/><line x1="8" x2="21" y1="12" y2="12"/><line x1="8" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/></svg>
            <span>Records</span>
            <span class="sf-pill sf-mono" style="padding:1px 6px;">{{ $totals['all'] ?? 0 }}</span>
        </button>
    </div>

    <div class="sf-cal-grid-layout">
        {{-- Month summary, then the calendar beside the selected day --}}
        <div id="scalWorkspaceCalendar" role="tabpanel" aria-labelledby="scalTabCalendar">
            @include('partials.calendar-summary', ['ids' => [
                'rate' => 'scalPulseRate', 'bar' => 'scalPulseBar', 'period' => 'scalPulsePeriod',
                'present' => 'scalStatPresent', 'late' => 'scalStatLate', 'absent' => 'scalStatAbsent',
                'excused' => 'scalStatExcused', 'campus' => 'scalStatEvents',
            ]])
            <div class="ac-board">
            <section class="sf-card scal-card" aria-label="Monthly attendance calendar">
                <div class="scal-nav">
                    <div class="scal-nav-left">
                        <span class="scal-nav-title" id="scalMonthLabel" aria-live="polite">
                            {{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}
                        </span>
                    </div>
                    <div class="scal-nav-arrows">
                        <button type="button" class="scal-nav-btn" onclick="scalPrevMonth()" title="Previous month ([)" aria-label="Previous month">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                        </button>
                        <button type="button" class="scal-nav-today ac-today" id="scalTodayBtn" onclick="scalGoToday()" title="Jump to today (T)">Today</button>
                        <button type="button" class="scal-nav-btn" onclick="scalNextMonth()" title="Next month (])" aria-label="Next month">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                        </button>
                    </div>
                </div>

                <div class="scal-matrix-wrap">
                    <div class="ac-wd" aria-hidden="true">
                        <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
                    </div>

                    @include('partials.calendar-month-grid')
                </div>

                <div class="scal-legend-bar">
                    @include('partials.calendar-legend')
                </div>
            </section>

                {{-- Selected day --}}
                <section class="sf-card sf-cal-inspector" id="sdDesktopDayInspector" aria-label="Selected day" aria-live="polite">
                    <div data-calendar-day>
                    <div class="sf-cal-inspector-head">
                        <div class="sf-cal-date-badge-group">
                            <div class="sf-cal-leaf" id="sdInspectorLeaf" aria-hidden="true">
                                <span class="sf-cal-leaf-mon" id="sdLeafMonth">{{ $initialSelected->format('M') }}</span>
                                <span class="sf-cal-leaf-day" id="sdLeafDay">{{ $initialSelected->format('d') }}</span>
                            </div>
                            <div class="sf-cal-inspector-date">
                                <span class="sf-cal-inspector-title" id="sdInspectorTitle">{{ $initialSelected->format('l, M j') }}</span>
                                <span class="sf-cal-inspector-sub" id="sdInspectorSubtitle">Select any date tile to inspect attendance &amp; school events.</span>
                            </div>
                        </div>
                        <span class="sf-pill" id="sdInspectorStatusBadge" style="display:none;"></span>
                    </div>

                    <div class="sf-cal-inspector-list" id="sdInspectorContent">
                        <x-loading-rows kind="event" label="Loading calendar activity…" :rows="2" />
                    </div>
                    </div>

                    <div class="sf-cal-inspector-actions" id="sdInspectorActions" hidden>
                        <a href="{{ route('excuses') }}" id="sdInspectorExcuseLink" class="sf-link" style="display:none;">
                            Submit excuse →
                        </a>
                        <a href="{{ route('student.calendar') }}#attendance-records" id="sdInspectorRecordsLink" class="sf-link" style="display:none;margin-left:auto;">
                            Filter records for this date →
                        </a>
                    </div>

                    {{-- Month Highlights (Holidays / Exams / Events — zero silent truncation!) --}}
                    <div class="sf-cal-upcoming" id="sdUpcomingWrap" hidden>
                        <div class="sf-cal-upcoming-head">
                            <span>School dates this month</span>
                            <span class="sf-mono" id="sdUpcomingCount">0</span>
                        </div>
                        <div class="sf-cal-upcoming-list" id="sdUpcomingList"></div>
                    </div>
                </section>
            </div>
        </div>

        {{-- Attendance history --}}
        <div id="scalWorkspaceRecords" role="tabpanel" aria-labelledby="scalTabRecords">
            @include('partials.calendar-records')
            @include('attendance.records')
        </div>
    </div>
</div>

{{-- Hidden Day Summary Marker for calendar-month-grid aria-controls --}}
<div id="daySummaryModal" hidden></div>

<script @cspNonce>
let scalYear  = {{ $year }};
let scalMonth = {{ $month }};
let scalEventMap = {};
let scalDataState = 'loading';
let scalCampusExpanded = false;

const MONTH_NAMES = ['January','February','March','April','May','June',
                     'July','August','September','October','November','December'];
const SHORT_MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
function scalCampusHighlights() {
    const highlights = [];
    Object.entries(scalEventMap).forEach(([dateStr, evts]) => {
        evts.forEach(ev => {
            if ((ev.type || '').toLowerCase() !== 'attendance') {
                highlights.push({ dateStr, ev });
            }
        });
    });
    highlights.sort((a, b) => a.dateStr.localeCompare(b.dateStr));
    return highlights;
}

function scalUpdatePulse() {
    document.getElementById('scalPulsePeriod').textContent = MONTH_NAMES[scalMonth - 1] + ' ' + scalYear;
    renderCalendarSummary({
        rate: 'scalPulseRate', bar: 'scalPulseBar',
        present: 'scalStatPresent', late: 'scalStatLate', absent: 'scalStatAbsent',
        excused: 'scalStatExcused', campus: 'scalStatEvents',
    }, scalEventMap, scalDataState);

    // Populate "This Month's Campus Dates" — show up to 6 cleanly, expand if > 6 (never hide item #5!)
    const highlights = scalCampusHighlights();
    const upWrap = document.getElementById('sdUpcomingWrap');
    const upList = document.getElementById('sdUpcomingList');
    const upCount = document.getElementById('sdUpcomingCount');
    if (!upWrap || !upList) return;

    if (highlights.length === 0) {
        upWrap.hidden = true;
        upList.replaceChildren();
        return;
    }

    upWrap.hidden = false;
    if (upCount) upCount.textContent = String(highlights.length);
    upList.replaceChildren();

    const { items, earlierFrom } = calendarUpcomingFirst(highlights);
    const visibleItems = (scalCampusExpanded || items.length <= 6) ? items : items.slice(0, 6);
    const activeDate = document.getElementById('daySummaryModal')?.dataset.date || '';

    let target = upList;
    visibleItems.forEach(({ dateStr, ev }, index) => {
        if (index === earlierFrom) target = calendarEarlierGroup(upList, visibleItems.length - earlierFrom);
        const dObj = new Date(dateStr + 'T00:00:00');
        const t = (ev.type || 'event').toLowerCase();
        const accentCls = t === 'holiday' ? 'is-holiday' : (t === 'exam' ? 'is-exam' : 'is-event');
        const rel = typeof calendarRelativeLabel === 'function' ? calendarRelativeLabel(dateStr, CALENDAR_SERVER_TODAY) : '';

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'sf-cal-upcoming-btn ' + accentCls + (dateStr === activeDate ? ' is-active' : '');
        btn.dataset.date = dateStr;
        btn.addEventListener('click', () => { scalRenderDay(dateStr); calendarRevealDay(); });

        const dateChip = document.createElement('span');
        dateChip.className = 'sf-cal-upcoming-date';
        dateChip.textContent = SHORT_MONTHS[dObj.getMonth()] + ' ' + String(dObj.getDate()).padStart(2, '0');

        const name = document.createElement('span');
        name.className = 'sf-cal-upcoming-name';
        name.textContent = ev.title || 'Campus Event';

        btn.append(dateChip, name);
        if (rel) {
            const relEl = document.createElement('span');
            relEl.className = 'sf-cal-upcoming-rel' + (dateStr === CALENDAR_SERVER_TODAY ? ' is-today' : (dateStr < CALENDAR_SERVER_TODAY ? ' is-past' : ''));
            relEl.textContent = rel;
            btn.appendChild(relEl);
        }
        target.appendChild(btn);
    });

    if (highlights.length > 6) {
        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'sf-cal-upcoming-toggle';
        toggleBtn.textContent = scalCampusExpanded
            ? 'Show fewer'
            : ('Show all ' + highlights.length + ' campus dates');
        toggleBtn.addEventListener('click', () => {
            scalCampusExpanded = !scalCampusExpanded;
            scalUpdatePulse();
        });
        upList.appendChild(toggleBtn);
    }
}

function scalRender() {
    const monthName = MONTH_NAMES[scalMonth - 1];
    document.getElementById('scalMonthLabel').textContent = monthName + ' ' + scalYear;
    renderCalendarDates(scalYear, scalMonth, monthName);

    for (const tile of calendarGrid.querySelectorAll('button[data-date]')) {
        renderCalendarTile(tile, scalEventMap[tile.dataset.date] || []);
    }
    scalUpdatePulse();
}

function scalJumpToDate(dateStr) {
    if (!dateStr || dateStr.length !== 10) return;
    const [y, m] = dateStr.split('-').map(Number);
    const marker = document.getElementById('daySummaryModal');
    if (marker) marker.dataset.date = dateStr;
    if (y === scalYear && m === scalMonth) {
        scalRenderDay(dateStr);
        calendarGrid.querySelector('button[data-date="' + dateStr + '"]')?.focus();
        return;
    }
    scalYear = y;
    scalMonth = m;
    scalCampusExpanded = false;
    scalLoadAndRender();
}

function scalPrevMonth() {
    scalMonth--;
    if (scalMonth < 1) { scalMonth = 12; scalYear--; }
    scalCampusExpanded = false;
    scalLoadAndRender();
}
function scalNextMonth() {
    scalMonth++;
    if (scalMonth > 12) { scalMonth = 1; scalYear++; }
    scalCampusExpanded = false;
    scalLoadAndRender();
}
function scalGoToday() {
    const todayStr = CALENDAR_SERVER_TODAY || (() => {
        const today = new Date();
        return calendarMonthKey(today.getFullYear(), today.getMonth() + 1) + '-' + String(today.getDate()).padStart(2, '0');
    })();
    scalJumpToDate(todayStr);
}

function scalHighlightTile(dateStr) {
    if (!calendarGrid) return;
    calendarGrid.querySelectorAll('button[data-date]').forEach(tile => {
        const selected = tile.dataset.date === dateStr;
        tile.classList.toggle('is-selected-day', selected);
        tile.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
    calendarAtToday(dateStr);
    document.querySelectorAll('#sdUpcomingList .sf-cal-upcoming-btn').forEach(btn => {
        btn.classList.toggle('is-active', btn.dataset.date === dateStr);
    });
}

function scalRenderDay(dateStr) {
    scalHighlightTile(dateStr);
    const evts = scalEventMap[dateStr] || [];
    const leafEl = document.getElementById('sdInspectorLeaf');
    const leafMon = document.getElementById('sdLeafMonth');
    const leafDay = document.getElementById('sdLeafDay');
    const titleEl = document.getElementById('sdInspectorTitle');
    const subEl = document.getElementById('sdInspectorSubtitle');
    const badgeEl = document.getElementById('sdInspectorStatusBadge');
    const listEl = document.getElementById('sdInspectorContent');
    const actionsEl = document.getElementById('sdInspectorActions');
    const recLink = document.getElementById('sdInspectorRecordsLink');
    const excuseLink = document.getElementById('sdInspectorExcuseLink');
    const marker = document.getElementById('daySummaryModal');
    if (marker) marker.dataset.date = dateStr;

    const isToday = dateStr === CALENDAR_SERVER_TODAY;
    const rel = typeof calendarRelativeLabel === 'function' ? calendarRelativeLabel(dateStr, CALENDAR_SERVER_TODAY) : '';
    if (leafEl) leafEl.classList.toggle('is-today-leaf', isToday);

    const dateObj = new Date(dateStr + 'T00:00:00');
    if (leafMon) leafMon.textContent = SHORT_MONTHS[dateObj.getMonth()];
    if (leafDay) leafDay.textContent = String(dateObj.getDate()).padStart(2, '0');
    if (titleEl) {
        titleEl.textContent = dateObj.toLocaleDateString('en-US', { weekday: 'long', month: 'short', day: 'numeric' });
    }
    if (subEl) {
        const baseSub = scalDataState !== 'ready' ? ''
            : evts.length > 0
            ? (evts.length + ' ' + (evts.length === 1 ? 'activity' : 'activities'))
            : 'Clear day — no logs or notices';
        subEl.textContent = [rel, baseSub].filter(Boolean).join(' · ');
    }

    const badge = calendarDayBadge(evts);
    if (badgeEl) {
        badgeEl.style.display = badge ? 'inline-flex' : 'none';
        if (badge) {
            const tones = { present: 'is-emerald', late: 'is-amber', absent: 'is-danger', holiday: 'is-teal', exam: 'is-rose', excused: 'is-sky', event: 'is-violet' };
            badgeEl.textContent = badge.text;
            badgeEl.className = 'sf-pill ' + tones[badge.kind];
        }
    }

    const hasAtt = evts.some(ev => (ev.type || '').toLowerCase() === 'attendance');
    const hasUnexcusedIssue = evts.some(ev =>
        (ev.type || '').toLowerCase() === 'attendance'
        && !ev.excused
        && ['absent', 'late'].includes((ev.status || '').toLowerCase())
    );

    if (recLink) {
        const recordsUrl = new URL(@json(route('student.calendar')), window.location?.origin || 'http://localhost');
        recordsUrl.search = new URLSearchParams({ year: scalYear, month: scalMonth, record_date: dateStr });
        recordsUrl.hash = 'attendance-records';
        recLink.href = recordsUrl.href;
        recLink.style.display = hasAtt ? 'inline-flex' : 'none';
    }
    if (excuseLink) {
        excuseLink.style.display = hasUnexcusedIssue ? 'inline-flex' : 'none';
    }
    if (actionsEl) {
        actionsEl.hidden = !hasAtt && !hasUnexcusedIssue;
    }

    if (!listEl) return;
    if (scalDataState === 'loading') {
        window.LoadingRows.show(listEl, 'Loading day activity…', 'event', 2);
        return;
    }
    listEl.replaceChildren();

    if (scalDataState === 'error') {
        const msg = document.createElement('div');
        msg.className = 'sf-cal-empty-day';
        msg.style.color = 'var(--sf-danger)';
        msg.textContent = 'Unable to load calendar events. Tap Retry below the grid.';
        listEl.appendChild(msg);
        return;
    }
    if (!evts.length) {
        const msg = document.createElement('div');
        msg.className = 'sf-cal-empty-day';
        const copy = document.createElement('div');
        copy.textContent = 'No check-ins, absences, or campus notices on this date.';
        msg.appendChild(copy);

        const nextCampus = scalCampusHighlights().find(h => h.dateStr > dateStr);
        if (nextCampus) {
            const nextObj = new Date(nextCampus.dateStr + 'T00:00:00');
            const jump = document.createElement('button');
            jump.type = 'button';
            jump.className = 'sf-cal-empty-jump';
            jump.textContent = 'Next: ' + SHORT_MONTHS[nextObj.getMonth()] + ' ' + nextObj.getDate() + ' · ' + (nextCampus.ev.title || 'Event') + ' →';
            jump.addEventListener('click', () => scalRenderDay(nextCampus.dateStr));
            msg.appendChild(jump);
        }
        listEl.appendChild(msg);
        return;
    }

    evts.forEach(ev => {
        const isAtt = (ev.type || '').toLowerCase() === 'attendance';
        const status = (ev.status || '').toLowerCase();
        const evType = (ev.type || '').toLowerCase();
        const isExcused = Boolean(ev.excused);
        const accentCls = isAtt
            ? (isExcused ? 'is-excused' : (status === 'present' ? 'is-present' : (status === 'late' ? 'is-late' : 'is-absent')))
            : (evType === 'holiday' ? 'is-holiday' : (evType === 'exam' ? 'is-exam' : 'is-event'));
        const pillClass = isAtt
            ? (isExcused ? 'is-sky' : (status === 'present' ? 'is-emerald' : (status === 'late' ? 'is-amber' : 'is-danger')))
            : (evType === 'holiday' ? 'is-teal' : (evType === 'exam' ? 'is-rose' : 'is-violet'));

        const row = document.createElement('div');
        row.className = 'sf-cal-event-item ' + accentCls;

        const left = document.createElement('div');
        left.style.minWidth = '0';
        left.style.flex = '1';

        const name = document.createElement('div');
        name.className = 'sf-cal-event-title';
        name.textContent = isAtt ? (ev.subject_name || ev.title || 'Class') : (ev.title || 'Event');

        const meta = document.createElement('div');
        meta.className = 'sf-cal-event-meta';
        if (isAtt) {
            meta.textContent = calendarClassTime(ev) + (ev.instructor_name ? ' · ' + ev.instructor_name : '');
        } else {
            const loc = ev.location ? ' · ' + ev.location : '';
            meta.textContent = calendarEventTime(ev) + loc;
        }
        left.append(name, meta);

        const pill = document.createElement('span');
        pill.className = 'sf-pill ' + pillClass;
        pill.textContent = isAtt ? (isExcused ? 'Excused' : (ev.status || 'Logged')) : (calendarKind(ev) || 'event').replace(/^./, c => c.toUpperCase());

        row.append(left, pill);
        listEl.appendChild(row);
    });
}

function scalDayClick(dateStr) {
    scalRenderDay(dateStr);
}

function scalLoadAndRender(historyMode = 'push') {
    syncCalendarRecordsMonth(scalYear, scalMonth);
    loadCalendarMonth(@js(route('student.calendar.data', absolute: false)), scalYear, scalMonth, (state, events) => {
        scalDataState = state;
        scalEventMap = events;
        scalRender();
        const marker = document.getElementById('daySummaryModal');
        const selectedDate = marker?.dataset.date;
        if (selectedDate?.slice(0, 7) === calendarGrid.dataset.month) {
            scalRenderDay(selectedDate);
        } else if (calendarGrid?.dataset.month) {
            const todayStr = CALENDAR_SERVER_TODAY || '';
            const defaultDate = todayStr.slice(0, 7) === calendarGrid.dataset.month
                ? todayStr
                : `${calendarGrid.dataset.month}-01`;
            scalRenderDay(defaultDate);
        }
    });

    const url = new URL(window.location);
    url.searchParams.set('year', scalYear);
    url.searchParams.set('month', scalMonth);
    if (historyMode === 'push') window.history.pushState({}, '', url);
    else if (historyMode === 'replace') window.history.replaceState({}, '', url);
}

window.addEventListener('popstate', () => {
    const params = new URL(location.href).searchParams;
    const y = Number(params.get('year'));
    const m = Number(params.get('month'));
    const today = new Date();
    scalYear = Number.isInteger(y) && y >= 1900 && y <= 2200 ? y : today.getFullYear();
    scalMonth = Number.isInteger(m) && m >= 1 && m <= 12 ? m : today.getMonth() + 1;
    scalLoadAndRender('none');
});

document.addEventListener('DOMContentLoaded', function () {
    // Keyboard shortcuts (T = Today, [ / ] = Prev/Next month)
    document.addEventListener('keydown', (e) => {
        const tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.metaKey || e.ctrlKey || e.altKey) return;
        if (e.key === 't' || e.key === 'T') { e.preventDefault(); scalGoToday(); }
        else if (e.key === '[') { e.preventDefault(); scalPrevMonth(); }
        else if (e.key === ']') { e.preventDefault(); scalNextMonth(); }
    });

    // Hydrate SSR events or fetch
    const ssrEvents = @json($initialCalendarEvents ?? null);
    if (Array.isArray(ssrEvents)) {
        scalDataState = 'ready';
        scalEventMap = groupCalendarEventsByDate(ssrEvents, scalYear, scalMonth);
        if (calendarLoadStatus) calendarLoadStatus.textContent = '';
        if (calendarRetry) calendarRetry.hidden = true;
        syncCalendarRecordsMonth(scalYear, scalMonth);
        scalRender();
        const todayStr = CALENDAR_SERVER_TODAY || '';
        const defaultDate = todayStr.slice(0, 7) === calendarGrid?.dataset.month
            ? todayStr
            : `${calendarGrid?.dataset.month}-01`;
        scalRenderDay(defaultDate);
    } else {
        scalLoadAndRender('replace');
    }

    // Touch swipe month navigation
    let tx = 0, ty = 0;
    const card = document.querySelector('.scal-card');
    if (card) {
        card.addEventListener('touchstart', e => { tx = e.changedTouches[0].screenX; ty = e.changedTouches[0].screenY; }, { passive: true });
        card.addEventListener('touchend', e => {
            const dx = tx - e.changedTouches[0].screenX;
            const dy = Math.abs(ty - e.changedTouches[0].screenY);
            if (Math.abs(dx) > 70 && dy < 60) { dx > 0 ? scalNextMonth() : scalPrevMonth(); }
        }, { passive: true });
    }
});
</script>
@endsection

@push('scripts')
<script @cspNonce src="{{ asset('js/student-calendar-tabs.js') }}?v={{ filemtime(public_path('js/student-calendar-tabs.js')) }}" defer></script>
@endpush
