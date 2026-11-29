@extends('layouts.app')
@section('page-title', 'Attendance & School Calendar')

@php
    $firstChild = $children->first();
    $selectedChild = $selectedChild ?? $firstChild;
    $selectedChildId = $selectedChild?->id;
    $warningsList = $warnings ?? collect();
    $recordsCount = isset($records) ? $records->total() : 0;
    $hasRecordFilters = isset($filters) && count(array_filter($filters)) > 0;
    $initialTab = request()->query('tab') ?: ($hasRecordFilters ? 'records' : 'calendar');
@endphp

@section('content')
<style>
/* Bridge shared partials.calendar-month-grid tiles cleanly into Parent Oxblood/Porcelain tokens */
.scal-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 6px;
}
.scal-tile {
    height: 44px;
    border-radius: 10px;
    border: 1px solid transparent;
    background: var(--pf-surface-2);
    color: var(--pf-text);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 3px;
    cursor: pointer;
    padding: 0;
    transition: background-color 140ms ease, border-color 140ms ease;
}
.scal-tile:hover {
    background: var(--pf-surface-3);
    border-color: var(--pf-border-strong);
}
.scal-tile.empty {
    visibility: hidden;
    background: transparent !important;
    border-color: transparent !important;
    pointer-events: none;
}
.scal-tile.today {
    border-color: var(--pf-rose);
}
.scal-tile.is-selected {
    background: var(--pf-brand) !important;
    border-color: rgba(229, 152, 168, 0.55) !important;
    color: #FFFFFF !important;
}
.scal-tile .scal-num {
    font-size: 12.5px;
    font-weight: 500;
    font-variant-numeric: tabular-nums;
    line-height: 1;
}
.scal-tile.sunday:not(.is-selected) .scal-num {
    color: var(--pf-danger);
}
.scal-dots-row {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 3px;
    min-height: 6px;
}
.scal-mdot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    flex-shrink: 0;
}
.scal-dot-present { background: var(--pf-emerald); }
.scal-dot-late { background: var(--pf-amber); }
.scal-dot-absent { background: var(--pf-danger); }
.scal-dot-holiday { background: var(--pf-teal); }
.scal-dot-exam,
.scal-dot-event { background: var(--pf-rose); }
</style>

<div class="pf-stack">
    @if($children->isEmpty())
        <section class="pf-card">
            <div class="pf-empty">
                <h2 class="pf-empty-title">Connect your student</h2>
                <p class="pf-empty-text">Link a student account to view their attendance calendar, detailed logs, and school holidays.</p>
                <a class="pf-btn pf-btn-primary" href="{{ route('parent.link.form') }}">Link Student</a>
            </div>
        </section>
    @else
        {{-- Segmented 3-Tab Sub-Switcher: Calendar | Records | Warnings --}}
        <div class="pf-filter-row">
            <div class="pf-seg-tabs" role="tablist" aria-label="Attendance views">
                <button type="button"
                        role="tab"
                        class="pf-seg-tab {{ $initialTab === 'calendar' ? 'active' : '' }}"
                        data-cal-sub="calendar"
                        aria-selected="{{ $initialTab === 'calendar' ? 'true' : 'false' }}">Calendar</button>
                <button type="button"
                        role="tab"
                        class="pf-seg-tab {{ $initialTab === 'records' ? 'active' : '' }}"
                        data-cal-sub="records"
                        aria-selected="{{ $initialTab === 'records' ? 'true' : 'false' }}">Records ({{ $recordsCount }})</button>
                <button type="button"
                        role="tab"
                        class="pf-seg-tab {{ $initialTab === 'warnings' ? 'active' : '' }}"
                        data-cal-sub="warnings"
                        aria-selected="{{ $initialTab === 'warnings' ? 'true' : 'false' }}">Warnings ({{ $warningsList->count() }})</button>
            </div>

            @if($selectedChild)
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <a href="{{ route('parent.child.report', $selectedChild) }}" class="pf-btn pf-btn-ghost is-sm">
                        <svg width="13.5" height="13.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                        <span>Download PDF</span>
                    </a>
                </div>
            @endif
        </div>

        {{-- TAB 1: CALENDAR --}}
        <div id="pfCalPanelCalendar" @if($initialTab !== 'calendar') hidden @endif>
            <div class="pf-cal-grid-wrap">
                <section class="pf-card">
                    <div class="pf-cal-nav">
                        <button type="button" class="pf-cal-nav-btn" onclick="scalPrevMonth()" aria-label="Previous month" title="Previous month">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                        </button>
                        <div class="pf-cal-month-wrap">
                            <h2 class="pf-cal-month-title" id="scalMonthLabel" style="margin:0;">{{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}</h2>
                            <button type="button" class="pf-cal-today-btn" onclick="scalGoToday()" id="scalTodayBtn">Today</button>
                        </div>
                        <button type="button" class="pf-cal-nav-btn" onclick="scalNextMonth()" aria-label="Next month" title="Next month">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                        </button>
                    </div>

                    <div class="pf-cal-weekdays">
                        <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
                    </div>

                    @include('partials.calendar-month-grid')

                    <div class="pf-cal-foot">
                        <span class="pf-card-sub">Select a date to view attendance &amp; holidays</span>
                        <button type="button" class="pf-legend-trigger" onclick="window.openPfModal?.('pfLegendModal')">
                            <span style="display:inline-flex;gap:3px;">
                                <span class="pf-cal-dot pf-dot-present"></span>
                                <span class="pf-cal-dot pf-dot-late"></span>
                                <span class="pf-cal-dot pf-dot-absent"></span>
                                <span class="pf-cal-dot pf-dot-holiday"></span>
                            </span>
                            <span>Legend</span>
                        </button>
                    </div>
                </section>

                {{-- Selected Day Inspector --}}
                <aside class="pf-card pf-inspector-card" id="daySummaryPanel" aria-live="polite">
                    <div>
                        <div class="pf-inspector-date" id="daySummaryTitle">{{ now()->format('F j, Y') }}</div>
                        <div class="pf-inspector-student">{{ $selectedChild?->name }}</div>
                        <div id="daySummaryContent">
                            <p class="pf-card-sub" style="margin:0;">Loading attendance and school events for this month…</p>
                        </div>
                        <a id="daySummaryRecordsLink" href="#attendance-records" class="pf-link d-none" style="display:inline-block;margin-top:8px;">Filter records for this date &rarr;</a>
                    </div>

                    <div>
                        <div class="pf-card-footer-row" style="margin-top:14px;">
                            <span id="scalStatsMonth">Monthly summary</span>
                            <span class="pf-mono" style="color:var(--pf-text);" id="scalSummaryCounts">—</span>
                        </div>
                        <p class="pf-card-sub" style="margin:8px 0 0;">Philippine holidays and campus events sync automatically with your child's attendance log.</p>
                    </div>
                </aside>
            </div>
        </div>

        {{-- TAB 2: RECORDS --}}
        <div id="pfCalPanelRecords" @if($initialTab !== 'records') hidden @endif>
            @include('partials.calendar-records')
            @if($selectedChild)
                @include('parent.child-detail', ['child' => $selectedChild])
            @endif
        </div>

        {{-- TAB 3: WARNINGS --}}
        <div id="pfCalPanelWarnings" @if($initialTab !== 'warnings') hidden @endif>
            <section class="pf-card">
                <div class="pf-card-head">
                    <div class="pf-card-title-group">
                        <h3 class="pf-card-title">Attendance Warnings &amp; Advisories</h3>
                        <span class="pf-card-sub">{{ $selectedChild?->name }}</span>
                    </div>
                    @if($selectedChild)
                        <a href="{{ route('parent.child.warnings', $selectedChild) }}" class="pf-link">Open full warnings view &rarr;</a>
                    @endif
                </div>

                @if($warningsList->isEmpty())
                    <div class="pf-standing-good">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                        <div>
                            <div class="pf-standing-good-title">Good Attendance Standing</div>
                            <div class="pf-standing-good-text">No active attendance warnings for {{ $selectedChild?->name }}.</div>
                        </div>
                    </div>
                @else
                    <div class="pf-stack" style="gap:10px;">
                        @foreach($warningsList as $w)
                            <div class="pf-warning-box {{ $w->type === 'warning_consecutive_3' ? 'is-severe' : '' }}">
                                <div class="pf-warning-top">
                                    <span class="pf-warning-sev">{{ $w->type === 'warning_consecutive_3' ? 'OSAS Required' : ($w->type === 'warning' ? 'Warning' : 'Notice') }}</span>
                                    <span class="pf-card-sub">{{ $w->created_at->format('M d, Y · g:i A') }}</span>
                                </div>
                                <div class="pf-warning-subj">{{ $w->subject->name ?? $w->subject_code }}</div>
                                <p class="pf-warning-msg">{{ $w->message }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>
    @endif
</div>

{{-- Legend Modal --}}
<div class="pf-modal-backdrop" id="pfLegendModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="pfLegendTitle">
    <div class="pf-modal-card is-sm">
        <div class="pf-modal-head">
            <div>
                <h3 id="pfLegendTitle">Calendar Status Legend</h3>
                <p>Color markers on monthly calendar tiles</p>
            </div>
            <button type="button" class="pf-modal-close" data-close-modal="pfLegendModal" aria-label="Close">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <div class="pf-modal-body">
            <div class="pf-stack" style="gap:10px;font-size:12.5px;">
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-present" style="width:9px;height:9px;"></span><span>Present / Attended</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-late" style="width:9px;height:9px;"></span><span>Late Check-in</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-absent" style="width:9px;height:9px;"></span><span>Absent</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-holiday" style="width:9px;height:9px;"></span><span>Philippine Holiday / No Classes</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-event" style="width:9px;height:9px;"></span><span>School Event / Examination</span></div>
            </div>
        </div>
    </div>
    <button type="button" class="pf-modal-circle-close" data-close-modal="pfLegendModal" aria-label="Close legend">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
    </button>
</div>

@if($children->isNotEmpty())
<script @cspNonce>
@include('partials.parent-calendar-text')
let scalYear = {{ $year }};
let scalMonth = {{ $month }};
const scalChildId = @json($selectedChildId);
let scalEventMap = {};
let scalDataState = 'loading';
let scalSelectedDate = @json(now()->year === (int) $year && now()->month === (int) $month ? now()->toDateString() : \Carbon\Carbon::create($year, $month, 1)->toDateString());

const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December'];

function setCalSubTab(tab) {
    const panels = {
        calendar: document.getElementById('pfCalPanelCalendar'),
        records: document.getElementById('pfCalPanelRecords'),
        warnings: document.getElementById('pfCalPanelWarnings'),
    };
    Object.entries(panels).forEach(([key, el]) => {
        if (el) el.hidden = key !== tab;
    });
    document.querySelectorAll('[data-cal-sub]').forEach(btn => {
        const active = btn.dataset.calSub === tab;
        btn.classList.toggle('active', active);
        btn.setAttribute('aria-selected', String(active));
    });
}

document.querySelectorAll('[data-cal-sub]').forEach(btn => {
    btn.addEventListener('click', () => setCalSubTab(btn.dataset.calSub));
});

if (window.location.hash === '#attendance-records') {
    setCalSubTab('records');
}

function scalGoToday() {
    const now = new Date();
    scalYear = now.getFullYear();
    scalMonth = now.getMonth() + 1;
    scalSelectedDate = scalYear + '-' + String(scalMonth).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
    scalLoadAndRender();
}

function scalGetDayStatuses(dateStr) {
    const evts = scalEventMap[dateStr];
    if (!evts || !evts.length) return [];
    let hasPresent = false, hasLate = false, hasAbsent = false, hasEvent = false, hasHoliday = false, hasExam = false;
    evts.forEach(ev => {
        const t = (ev.type || '').toLowerCase();
        const s = (ev.status || '').toLowerCase();
        if (t === 'attendance') {
            if (s === 'absent') hasAbsent = true;
            else if (s === 'late') hasLate = true;
            else if (s === 'present') hasPresent = true;
        } else if (t === 'exam') hasExam = true;
        else if (t === 'holiday') hasHoliday = true;
        else hasEvent = true;
    });
    const out = [];
    if (hasAbsent) out.push('absent');
    if (hasLate) out.push('late');
    if (hasPresent) out.push('present');
    if (hasHoliday) out.push('holiday');
    if (hasExam) out.push('exam');
    if (hasEvent) out.push('event');
    return out;
}

function scalUpdateStats() {
    let present = 0, late = 0, absent = 0;
    Object.values(scalEventMap).forEach(evts => {
        evts.forEach(ev => {
            if ((ev.type || '').toLowerCase() === 'attendance') {
                const s = (ev.status || '').toLowerCase();
                if (s === 'present') present++;
                else if (s === 'late') late++;
                else if (s === 'absent') absent++;
            }
        });
    });
    const labelEl = document.getElementById('scalStatsMonth');
    const countsEl = document.getElementById('scalSummaryCounts');
    if (labelEl) labelEl.textContent = MONTH_NAMES[scalMonth - 1] + ' ' + scalYear;
    if (countsEl) {
        countsEl.textContent = scalDataState === 'ready' ? (present + 'P · ' + late + 'L · ' + absent + 'A') : '—';
    }
}

function scalRenderDay(dateStr) {
    scalSelectedDate = dateStr;
    calendarGrid.querySelectorAll('button[data-date]').forEach(tile => {
        tile.classList.toggle('is-selected', tile.dataset.date === dateStr);
    });

    const evts = scalEventMap[dateStr] || [];
    const dateObj = new Date(dateStr + 'T00:00:00');
    const titleEl = document.getElementById('daySummaryTitle');
    if (titleEl) {
        titleEl.textContent = dateObj.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
    }

    const recordsLink = document.getElementById('daySummaryRecordsLink');
    if (recordsLink) {
        const recordsUrl = new URL(@json(route('parent.calendar')), window.location.origin);
        const params = { year: scalYear, month: scalMonth, date_from: dateStr, date_to: dateStr, tab: 'records' };
        if (scalChildId !== null) params.child_id = scalChildId;
        recordsUrl.search = new URLSearchParams(params);
        recordsUrl.hash = 'attendance-records';
        recordsLink.href = recordsUrl.href;
        const hasRecords = evts.some(event => event.type === 'attendance');
        recordsLink.classList.toggle('d-none', scalChildId === null || (scalDataState === 'ready' && !hasRecords));
    }

    const content = document.getElementById('daySummaryContent');
    if (!content) return;
    content.innerHTML = '';

    if (scalDataState !== 'ready' || !evts.length) {
        const p = document.createElement('p');
        p.style.cssText = 'font-size:12.5px;color:var(--pf-text-secondary);margin:0;';
        p.textContent = scalDataState === 'loading'
            ? 'Loading attendance and events for this date…'
            : scalDataState === 'error'
                ? 'Attendance and events could not load. Click Retry below the calendar.'
                : 'No absences, holidays, or special notices recorded on this date.';
        content.append(p);
        return;
    }

    evts.forEach(ev => {
        const t = (ev.type || '').toLowerCase();
        const s = (ev.status || '').toLowerCase();
        if (t === 'attendance') {
            const pillCls = ev.excused ? 'pf-pill-sky' : (s === 'present' ? 'pf-pill-emerald' : (s === 'late' ? 'pf-pill-amber' : 'pf-pill-rose'));
            const statusText = ev.excused ? 'Excused' : (ev.status || 'Recorded');
            content.insertAdjacentHTML('beforeend', `
                <div class="pf-inspector-event ${ev.excused ? 'is-excused' : ''}">
                    <div style="min-width:0;flex:1;">
                        <div style="font-size:12.5px;font-weight:600;color:var(--pf-text);">${parentEscapeHtml(ev.subject_name || ev.title)}</div>
                        <div style="font-size:11px;color:var(--pf-text-muted);margin-top:2px;">${parentEscapeHtml(ev.time_string || 'Time not set')} · ${parentEscapeHtml(ev.instructor_name || 'Faculty')}</div>
                    </div>
                    <span class="pf-pill ${pillCls}">${parentEscapeHtml(statusText)}</span>
                </div>
            `);
        } else {
            const dotCls = t === 'holiday' ? 'pf-dot-holiday' : 'pf-dot-event';
            content.insertAdjacentHTML('beforeend', `
                <div class="pf-inspector-event">
                    <div style="display:flex;align-items:flex-start;gap:8px;min-width:0;flex:1;">
                        <span class="pf-cal-dot ${dotCls}" style="margin-top:5px;width:8px;height:8px;"></span>
                        <div style="min-width:0;">
                            <div style="font-size:12.5px;font-weight:600;color:var(--pf-text);">${parentEscapeHtml(ev.title)}</div>
                            <div style="font-size:11px;color:var(--pf-text-muted);text-transform:capitalize;margin-top:2px;">${parentEscapeHtml((ev.type || 'event').replace('_', ' '))} · Osmeña Colleges Mobo</div>
                        </div>
                    </div>
                </div>
            `);
        }
    });
}

function scalRender() {
    const monthName = MONTH_NAMES[scalMonth - 1];
    document.getElementById('scalMonthLabel').textContent = monthName + ' ' + scalYear;
    renderCalendarDates(scalYear, scalMonth, monthName);

    const now = new Date();
    const isCurrentMonth = scalYear === now.getFullYear() && scalMonth === now.getMonth() + 1;
    const todayButton = document.getElementById('scalTodayBtn');
    if (todayButton) {
        todayButton.hidden = isCurrentMonth;
    }

    const monthPrefix = scalYear + '-' + String(scalMonth).padStart(2, '0');
    if (!scalSelectedDate || !scalSelectedDate.startsWith(monthPrefix)) {
        scalSelectedDate = isCurrentMonth
            ? monthPrefix + '-' + String(now.getDate()).padStart(2, '0')
            : monthPrefix + '-01';
    }

    for (const tile of calendarGrid.querySelectorAll('button[data-date]')) {
        const statuses = scalGetDayStatuses(tile.dataset.date);
        tile.classList.toggle('is-selected', tile.dataset.date === scalSelectedDate);
        const dots = tile.querySelector('.scal-dots-row');
        dots.replaceChildren();
        for (const status of statuses.slice(0, 3)) {
            const dot = document.createElement('span');
            dot.className = 'scal-mdot scal-dot-' + status;
            dots.append(dot);
        }
    }
    scalUpdateStats();
    scalRenderDay(scalSelectedDate);
}

function scalPrevMonth() {
    scalMonth--;
    if (scalMonth < 1) { scalMonth = 12; scalYear--; }
    scalLoadAndRender();
}
function scalNextMonth() {
    scalMonth++;
    if (scalMonth > 12) { scalMonth = 1; scalYear++; }
    scalLoadAndRender();
}

function scalDayClick(dateStr) {
    scalRenderDay(dateStr);
}

function scalLoadAndRender(historyMode = 'push') {
    if (typeof syncCalendarRecordsMonth === 'function') {
        syncCalendarRecordsMonth(scalYear, scalMonth);
    }
    loadCalendarMonth(@js(route('parent.calendar.data', absolute: false)), scalYear, scalMonth, (state, events) => {
        scalDataState = state;
        scalEventMap = events;
        scalRender();
    }, scalChildId);

    const url = new URL(window.location);
    url.searchParams.set('year', scalYear);
    url.searchParams.set('month', scalMonth);
    if (scalChildId) url.searchParams.set('child_id', scalChildId);
    else url.searchParams.delete('child_id');
    if (historyMode === 'push') window.history.pushState({}, '', url);
    else if (historyMode === 'replace') window.history.replaceState({}, '', url);
}

document.addEventListener('DOMContentLoaded', function () {
    scalLoadAndRender('replace');
});
</script>
@endif
@endsection
