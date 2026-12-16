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
    $nowDate = now('Asia/Manila');
    $initialSelected = ($nowDate->year === (int) $year && $nowDate->month === (int) $month)
        ? $nowDate->copy()
        : \Carbon\Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Manila');
@endphp

@section('content')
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
                    @if($children->count() > 1)
                        <button type="button" class="pf-btn pf-btn-ghost is-sm d-md-none" data-open-child-picker>
                            Switch Child
                        </button>
                    @endif
                    <a href="{{ route('parent.child.report', $selectedChild) }}" class="pf-btn pf-btn-ghost is-sm" download>
                        <svg width="13.5" height="13.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                        <span>Download PDF</span>
                    </a>
                </div>
            @endif
        </div>

        {{-- TAB 1: CALENDAR --}}
        <div id="pfCalPanelCalendar" @if($initialTab !== 'calendar') hidden @endif>
            {{-- Monthly Child Attendance Pulse Ribbon --}}
            <section class="pf-cal-pulse-card" aria-live="polite" aria-label="Monthly attendance summary">
                <div class="pf-cal-pulse-left">
                    <div>
                        <div class="pf-card-title" id="scalStatsMonth">{{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}</div>
                        <div class="pf-card-sub">{{ $selectedChild?->name }} · Monthly attendance pulse</div>
                    </div>
                    <div class="pf-cal-pulse-rate-pill">
                        <div class="pf-cal-pulse-bar" aria-hidden="true">
                            <div class="pf-cal-pulse-bar-fill" id="pfPulseBarFill"></div>
                        </div>
                        <span class="pf-cal-pulse-rate" id="pfPulseRate">—</span>
                    </div>
                </div>
                <div class="pf-cal-pulse-metrics">
                    <span class="pf-cal-pulse-chip">
                        <span style="display:inline-flex;align-items:center;gap:5px;"><span class="pf-cal-dot pf-dot-present"></span>Present</span>
                        <span class="pf-cal-pulse-chip-val" id="pfStatPresent">0</span>
                    </span>
                    <span class="pf-cal-pulse-chip">
                        <span style="display:inline-flex;align-items:center;gap:5px;"><span class="pf-cal-dot pf-dot-late"></span>Late</span>
                        <span class="pf-cal-pulse-chip-val" id="pfStatLate">0</span>
                    </span>
                    <span class="pf-cal-pulse-chip">
                        <span style="display:inline-flex;align-items:center;gap:5px;"><span class="pf-cal-dot pf-dot-absent"></span>Absent</span>
                        <span class="pf-cal-pulse-chip-val" id="pfStatAbsent">0</span>
                    </span>
                    <span class="pf-cal-pulse-chip">
                        <span style="display:inline-flex;align-items:center;gap:5px;"><span class="pf-cal-dot pf-dot-excused"></span>Excused</span>
                        <span class="pf-cal-pulse-chip-val" id="pfStatExcused">0</span>
                    </span>
                    <span class="pf-cal-pulse-chip">
                        <span style="display:inline-flex;align-items:center;gap:5px;"><span class="pf-cal-dot pf-dot-holiday"></span>Campus</span>
                        <span class="pf-cal-pulse-chip-val" id="pfStatCampus">0</span>
                    </span>
                </div>
            </section>

            <div class="pf-cal-grid-wrap">
                <section class="pf-card pf-cal-card" id="pfCalSwipeArea" aria-label="Monthly student calendar">
                    <div class="pf-cal-nav">
                        <div class="pf-cal-month-wrap">
                            <h2 class="pf-cal-month-title" id="scalMonthLabel" style="margin:0;">{{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}</h2>
                            <button type="button" class="pf-cal-today-btn" id="scalTodayBtn" hidden>Today</button>
                        </div>
                        <div class="pf-cal-nav-arrows">
                            <button type="button" class="pf-cal-nav-btn" id="scalPrevBtn" aria-label="Previous month" title="Previous month ([)">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                            </button>
                            <button type="button" class="pf-cal-nav-today" id="scalQuickToday" title="Jump to today (T)">Today</button>
                            <button type="button" class="pf-cal-nav-btn" id="scalNextBtn" aria-label="Next month" title="Next month (])">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                            </button>
                        </div>
                    </div>

                    <div class="pf-cal-grid-body">
                        <div class="pf-cal-weekdays">
                            <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
                        </div>

                        @include('partials.calendar-month-grid')
                    </div>

                    <div class="pf-cal-foot">
                        <div class="pf-cal-legend-inline" aria-label="Calendar legend">
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot" style="width:11px;height:11px;border-radius:3.5px;background:rgba(138,48,69,0.80);border:1.5px solid #F3F0EC;box-shadow:0 0 0 1px rgba(243,240,236,0.24);"></span> Today</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-present"></span> Present</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-late"></span> Late</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-excused"></span> Excused</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-absent"></span> Absent</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-holiday"></span> Holiday</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-event"></span> Event</span>
                            <span class="pf-cal-legend-item"><span class="pf-cal-dot pf-dot-exam"></span> Exam</span>
                        </div>
                        <button type="button" class="pf-legend-trigger" id="pfOpenLegendBtn">
                            <svg width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                            <span>Guide</span>
                        </button>
                    </div>
                </section>

                {{-- Selected Day Inspector --}}
                <aside class="pf-card pf-inspector-card" id="daySummaryPanel" aria-live="polite">
                    <div class="pf-inspector-head">
                        <div class="pf-inspector-leaf-group">
                            <div class="pf-cal-leaf" id="pfInspectorLeaf" aria-hidden="true">
                                <span class="pf-cal-leaf-mon" id="pfLeafMonth">{{ $initialSelected->format('M') }}</span>
                                <span class="pf-cal-leaf-day" id="pfLeafDay">{{ $initialSelected->format('d') }}</span>
                            </div>
                            <div style="min-width:0;">
                                <div class="pf-inspector-date" id="daySummaryTitle">{{ $initialSelected->format('l, M j, Y') }}</div>
                                <div class="pf-inspector-student" id="pfInspectorSub">{{ $selectedChild?->name }}</div>
                            </div>
                        </div>
                        <span class="pf-pill" id="pfInspectorBadge" style="display:none;"></span>
                    </div>

                    <div id="daySummaryContent">
                        <div class="pf-inspector-empty">Loading attendance and school events…</div>
                    </div>

                    <div class="pf-inspector-actions" id="pfInspectorActions" hidden>
                        <a href="{{ route('parent.excuses.create_general', $selectedChildId ? ['child_id' => $selectedChildId] : []) }}" id="pfInspectorExcuseLink" class="pf-link" style="display:none;">Submit excuse &rarr;</a>
                        <a id="daySummaryRecordsLink" href="#attendance-records" class="pf-link d-none" style="margin-left:auto;">Filter records for this date &rarr;</a>
                    </div>

                    {{-- Month Highlights (Holidays / Exams / School Events) --}}
                    <div class="pf-inspector-upcoming" id="pfUpcomingWrap" hidden>
                        <div class="pf-inspector-upcoming-head">
                            <span>This Month’s Campus Dates</span>
                            <span class="pf-mono" id="pfUpcomingCount">0</span>
                        </div>
                        <div class="pf-inspector-upcoming-list" id="pfUpcomingList"></div>
                    </div>

                    <div class="pf-card-footer-row" style="margin-top:4px;">
                        <span class="pf-card-sub">Monthly tally</span>
                        <span class="pf-mono" style="color:var(--pf-text);font-size:11.5px;" id="scalSummaryCounts">—</span>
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
                                    <span class="pf-warning-sev">{{ $w->type === 'warning_consecutive_3' ? 'OSAS Required' : ($w->type === 'warning' ? 'Warning' : 'Advisory') }}</span>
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

{{-- Hidden Day Summary Marker for calendar-month-grid aria-controls --}}
<div id="daySummaryModal" hidden></div>

{{-- Legend Modal --}}
<div class="pf-modal-backdrop" id="pfLegendModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="pfLegendTitle">
    <div class="pf-modal-card is-sm">
        <div class="pf-modal-head">
            <div>
                <h3 id="pfLegendTitle">Calendar Status Guide</h3>
                <p>Color markers and status highlights</p>
            </div>
            <button type="button" class="pf-modal-close" data-close-modal="pfLegendModal" aria-label="Close">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <div class="pf-modal-body">
            <div class="pf-stack" style="gap:10px;font-size:12.5px;">
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-present" style="width:9px;height:9px;"></span><span>Present / Attended class</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-late" style="width:9px;height:9px;"></span><span>Late check-in recorded</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-excused" style="width:9px;height:9px;"></span><span>Excused absence (approved)</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-absent" style="width:9px;height:9px;"></span><span>Unexcused absence from class</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-holiday" style="width:9px;height:9px;"></span><span>Philippine holiday / No classes</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-event" style="width:9px;height:9px;"></span><span>School event or activity</span></div>
                <div style="display:flex;align-items:center;gap:10px;"><span class="pf-cal-dot pf-dot-exam" style="width:9px;height:9px;"></span><span>Scheduled examination</span></div>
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
let scalSelectedDate = @json($initialSelected->toDateString());

const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const SHORT_MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const STATUS_CLASS = {
    present: 'status-present',
    late: 'status-late',
    excused: 'status-excused',
    absent: 'status-absent',
    holiday: 'status-holiday',
    exam: 'status-exam',
    event: 'status-event',
};

function setCalSubTab(tab, syncUrl = true) {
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
    if (syncUrl && window.history?.replaceState) {
        try {
            const url = new URL(window.location.href);
            if (tab === 'calendar') url.searchParams.delete('tab');
            else url.searchParams.set('tab', tab);
            window.history.replaceState({}, '', url);
        } catch (e) {}
    }
}

document.querySelectorAll('[data-cal-sub]').forEach(btn => {
    btn.addEventListener('click', () => setCalSubTab(btn.dataset.calSub));
});

if (window.location.hash === '#attendance-records') {
    setCalSubTab('records', false);
}

function scalJumpToDate(dateStr) {
    if (!dateStr || dateStr.length !== 10) return;
    const [y, m] = dateStr.split('-').map(Number);
    scalSelectedDate = dateStr;
    if (y === scalYear && m === scalMonth) {
        scalRenderDay(dateStr);
        calendarGrid.querySelector('button[data-date="' + dateStr + '"]')?.focus();
        return;
    }
    scalYear = y;
    scalMonth = m;
    scalLoadAndRender();
}

function scalGoToday() {
    const todayStr = CALENDAR_SERVER_TODAY || (() => {
        const now = new Date();
        return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
    })();
    scalJumpToDate(todayStr);
}

function scalGetDayStatuses(dateStr) {
    const evts = scalEventMap[dateStr];
    if (!evts || !evts.length) return [];
    let hasPresent = false, hasLate = false, hasExcused = false, hasAbsent = false, hasEvent = false, hasHoliday = false, hasExam = false;
    evts.forEach(ev => {
        const t = (ev.type || '').toLowerCase();
        const s = (ev.status || '').toLowerCase();
        if (t === 'attendance') {
            if (Boolean(ev.excused) || s === 'excused') hasExcused = true;
            else if (s === 'absent' || s === 'escaped') hasAbsent = true;
            else if (s === 'late') hasLate = true;
            else if (s === 'present') hasPresent = true;
        } else if (t === 'exam') hasExam = true;
        else if (t === 'holiday') hasHoliday = true;
        else hasEvent = true;
    });
    const out = [];
    if (hasAbsent) out.push('absent');
    if (hasLate) out.push('late');
    if (hasExcused) out.push('excused');
    if (hasPresent) out.push('present');
    if (hasHoliday) out.push('holiday');
    if (hasExam) out.push('exam');
    if (hasEvent) out.push('event');
    return out;
}

function scalUpdateStats() {
    let present = 0, late = 0, excused = 0, absent = 0, campus = 0;
    const highlights = [];

    Object.entries(scalEventMap).forEach(([dateStr, evts]) => {
        evts.forEach(ev => {
            const t = (ev.type || '').toLowerCase();
            if (t === 'attendance') {
                const s = (ev.status || '').toLowerCase();
                if (Boolean(ev.excused) || s === 'excused') excused++;
                else if (s === 'present') present++;
                else if (s === 'late') late++;
                else if (s === 'absent' || s === 'escaped') absent++;
            } else {
                campus++;
                highlights.push({ dateStr, ev });
            }
        });
    });

    const labelEl = document.getElementById('scalStatsMonth');
    const countsEl = document.getElementById('scalSummaryCounts');
    if (labelEl) labelEl.textContent = MONTH_NAMES[scalMonth - 1] + ' ' + scalYear;
    if (countsEl) {
        countsEl.textContent = scalDataState === 'ready'
            ? (present + 'P · ' + late + 'L · ' + excused + 'E · ' + absent + 'A')
            : '—';
    }

    const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = String(v); };
    setVal('pfStatPresent', present);
    setVal('pfStatLate', late);
    setVal('pfStatExcused', excused);
    setVal('pfStatAbsent', absent);
    setVal('pfStatCampus', campus);

    const totalAtt = present + late + excused + absent;
    const rateEl = document.getElementById('pfPulseRate');
    const barEl = document.getElementById('pfPulseBarFill');
    if (rateEl && barEl) {
        if (scalDataState !== 'ready') {
            rateEl.textContent = '—';
            barEl.style.width = '0%';
        } else if (totalAtt === 0) {
            rateEl.textContent = 'No logs';
            barEl.style.width = '0%';
        } else {
            const rate = Math.round(((present + late + excused) / totalAtt) * 100);
            rateEl.textContent = rate + '%';
            barEl.style.width = rate + '%';
            barEl.style.backgroundColor = rate >= 85 ? 'var(--pf-emerald)' : (rate >= 70 ? 'var(--pf-amber)' : 'var(--pf-danger)');
        }
    }

    // Populate "This Month's Campus Dates" (show all up to 6 cleanly, never hide item #5!)
    const upWrap = document.getElementById('pfUpcomingWrap');
    const upList = document.getElementById('pfUpcomingList');
    const upCount = document.getElementById('pfUpcomingCount');
    if (!upWrap || !upList) return;

    highlights.sort((a, b) => a.dateStr.localeCompare(b.dateStr));
    if (highlights.length === 0) {
        upWrap.hidden = true;
        upList.replaceChildren();
        return;
    }

    upWrap.hidden = false;
    if (upCount) upCount.textContent = String(highlights.length);
    upList.replaceChildren();

    highlights.slice(0, 8).forEach(({ dateStr, ev }) => {
        const dObj = new Date(dateStr + 'T00:00:00');
        const t = (ev.type || 'event').toLowerCase();
        const accentCls = t === 'holiday' ? 'is-holiday' : (t === 'exam' ? 'is-exam' : 'is-event');
        const rel = typeof calendarRelativeLabel === 'function' ? calendarRelativeLabel(dateStr, CALENDAR_SERVER_TODAY) : '';

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'pf-inspector-upcoming-btn ' + accentCls + (dateStr === scalSelectedDate ? ' is-active' : '');
        btn.dataset.date = dateStr;
        btn.addEventListener('click', () => scalRenderDay(dateStr));

        const chip = document.createElement('span');
        chip.className = 'pf-inspector-upcoming-date';
        chip.textContent = SHORT_MONTHS[dObj.getMonth()] + ' ' + String(dObj.getDate()).padStart(2, '0');

        const name = document.createElement('span');
        name.className = 'pf-inspector-upcoming-name';
        name.textContent = ev.title || 'Campus Event';

        btn.append(chip, name);
        if (rel) {
            const relEl = document.createElement('span');
            relEl.className = 'pf-inspector-upcoming-rel' + (dateStr === CALENDAR_SERVER_TODAY ? ' is-today' : (dateStr < CALENDAR_SERVER_TODAY ? ' is-past' : ''));
            relEl.textContent = rel;
            btn.appendChild(relEl);
        }
        upList.appendChild(btn);
    });
}

function scalRenderDay(dateStr) {
    scalSelectedDate = dateStr;
    calendarGrid.querySelectorAll('button[data-date]').forEach(tile => {
        const active = tile.dataset.date === dateStr;
        tile.classList.toggle('is-selected', active);
        tile.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    const quickToday = document.getElementById('scalQuickToday');
    if (quickToday) quickToday.classList.toggle('is-at-today', dateStr === CALENDAR_SERVER_TODAY);
    document.querySelectorAll('#pfUpcomingList .pf-inspector-upcoming-btn').forEach(btn => {
        btn.classList.toggle('is-active', btn.dataset.date === dateStr);
    });

    const evts = scalEventMap[dateStr] || [];
    const dateObj = new Date(dateStr + 'T00:00:00');
    const leafEl = document.getElementById('pfInspectorLeaf');
    const leafMon = document.getElementById('pfLeafMonth');
    const leafDay = document.getElementById('pfLeafDay');
    const titleEl = document.getElementById('daySummaryTitle');
    const subEl = document.getElementById('pfInspectorSub');
    const badgeEl = document.getElementById('pfInspectorBadge');

    const isToday = dateStr === CALENDAR_SERVER_TODAY;
    const rel = typeof calendarRelativeLabel === 'function' ? calendarRelativeLabel(dateStr, CALENDAR_SERVER_TODAY) : '';
    if (leafEl) leafEl.classList.toggle('is-today-leaf', isToday);
    if (leafMon) leafMon.textContent = SHORT_MONTHS[dateObj.getMonth()];
    if (leafDay) leafDay.textContent = String(dateObj.getDate()).padStart(2, '0');
    if (titleEl) {
        titleEl.textContent = dateObj.toLocaleDateString('en-US', { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' });
    }
    if (subEl) {
        const childName = @json($selectedChild?->name ?? '');
        subEl.textContent = rel ? (rel + (childName ? ' · ' + childName : '')) : childName;
    }

    const statuses = scalGetDayStatuses(dateStr);
    const dom = statuses[0] || null;
    if (badgeEl) {
        if (dom) {
            badgeEl.textContent = dom.charAt(0).toUpperCase() + dom.slice(1);
            badgeEl.className = 'pf-pill ' + (dom === 'present' ? 'pf-pill-emerald' : (dom === 'late' ? 'pf-pill-amber' : (dom === 'excused' ? 'pf-pill-sky' : (dom === 'absent' ? 'pf-pill-rose' : (dom === 'holiday' ? 'pf-pill-teal' : (dom === 'exam' ? 'pf-pill-brand' : 'pf-pill-violet'))))));
            badgeEl.style.display = 'inline-flex';
        } else {
            badgeEl.style.display = 'none';
        }
    }

    const hasRecords = evts.some(event => (event.type || '').toLowerCase() === 'attendance');
    const hasUnexcusedIssue = evts.some(ev =>
        (ev.type || '').toLowerCase() === 'attendance'
        && !ev.excused
        && ['absent', 'late'].includes((ev.status || '').toLowerCase())
    );

    const recordsLink = document.getElementById('daySummaryRecordsLink');
    if (recordsLink) {
        const recordsUrl = new URL(@json(route('parent.calendar')), window.location.origin);
        const params = { year: scalYear, month: scalMonth, date_from: dateStr, date_to: dateStr, tab: 'records' };
        if (scalChildId !== null) params.child_id = scalChildId;
        recordsUrl.search = new URLSearchParams(params);
        recordsUrl.hash = 'attendance-records';
        recordsLink.href = recordsUrl.href;
        const hideRec = scalChildId === null || (scalDataState === 'ready' && !hasRecords);
        recordsLink.classList.toggle('d-none', hideRec);
        recordsLink.style.display = hideRec ? 'none' : 'inline-flex';
    }

    const excuseLink = document.getElementById('pfInspectorExcuseLink');
    if (excuseLink) {
        excuseLink.style.display = hasUnexcusedIssue ? 'inline-flex' : 'none';
    }
    const actionsWrap = document.getElementById('pfInspectorActions');
    if (actionsWrap) {
        actionsWrap.hidden = !hasUnexcusedIssue && (scalChildId === null || !hasRecords);
    }

    const content = document.getElementById('daySummaryContent');
    if (!content) return;
    content.replaceChildren();

    if (scalDataState !== 'ready' || !evts.length) {
        const box = document.createElement('div');
        box.className = 'pf-inspector-empty';
        box.textContent = scalDataState === 'loading'
            ? 'Loading attendance and events for this date…'
            : scalDataState === 'error'
                ? 'Attendance and events could not load. Click Retry below the calendar.'
                : 'Clear day — no absences, check-ins, or campus notices.';
        content.append(box);
        return;
    }

    evts.forEach(ev => {
        const t = (ev.type || '').toLowerCase();
        const s = (ev.status || '').toLowerCase();
        if (t === 'attendance') {
            const isExc = Boolean(ev.excused) || s === 'excused';
            const pillCls = isExc ? 'pf-pill-sky' : (s === 'present' ? 'pf-pill-emerald' : (s === 'late' ? 'pf-pill-amber' : 'pf-pill-rose'));
            const accentCls = isExc ? 'is-excused' : (s === 'present' ? 'is-present' : (s === 'late' ? 'is-late' : 'is-absent'));
            const statusText = isExc ? 'Excused' : (ev.status || 'Recorded');
            content.insertAdjacentHTML('beforeend', `
                <div class="pf-inspector-event ${accentCls}">
                    <div style="min-width:0;flex:1;">
                        <div style="font-size:12.5px;font-weight:600;color:var(--pf-text);">${parentEscapeHtml(ev.subject_name || ev.title)}</div>
                        <div style="font-size:11px;color:var(--pf-text-muted);margin-top:2px;">${parentEscapeHtml(ev.time_string || 'Recorded check-in')} · ${parentEscapeHtml(ev.instructor_name || 'Faculty')}</div>
                    </div>
                    <span class="pf-pill ${pillCls}">${parentEscapeHtml(statusText)}</span>
                </div>
            `);
        } else {
            const accentCls = t === 'holiday' ? 'is-holiday' : (t === 'exam' ? 'is-exam' : 'is-event');
            const pillCls = t === 'holiday' ? 'pf-pill-teal' : (t === 'exam' ? 'pf-pill-brand' : 'pf-pill-violet');
            const typeLabel = (ev.type || 'event').replace('_', ' ');
            content.insertAdjacentHTML('beforeend', `
                <div class="pf-inspector-event ${accentCls}">
                    <div style="min-width:0;flex:1;">
                        <div style="font-size:12.5px;font-weight:600;color:var(--pf-text);">${parentEscapeHtml(ev.title)}</div>
                        <div style="font-size:11px;color:var(--pf-text-muted);margin-top:2px;">${parentEscapeHtml(ev.location || 'Osmeña Colleges Mobo')}</div>
                    </div>
                    <span class="pf-pill ${pillCls}" style="text-transform:capitalize;">${parentEscapeHtml(typeLabel)}</span>
                </div>
            `);
        }
    });
}

function scalRender() {
    const monthName = MONTH_NAMES[scalMonth - 1];
    document.getElementById('scalMonthLabel').textContent = monthName + ' ' + scalYear;
    renderCalendarDates(scalYear, scalMonth, monthName);

    const todayParts = (CALENDAR_SERVER_TODAY || '').split('-').map(Number);
    const now = new Date();
    const curY = todayParts.length === 3 && todayParts[0] ? todayParts[0] : now.getFullYear();
    const curM = todayParts.length === 3 && todayParts[1] ? todayParts[1] : (now.getMonth() + 1);
    const curD = todayParts.length === 3 && todayParts[2] ? todayParts[2] : now.getDate();
    const isCurrentMonth = scalYear === curY && scalMonth === curM;
    const todayButton = document.getElementById('scalTodayBtn');
    if (todayButton) {
        todayButton.hidden = isCurrentMonth;
    }

    const monthPrefix = scalYear + '-' + String(scalMonth).padStart(2, '0');
    if (!scalSelectedDate || !scalSelectedDate.startsWith(monthPrefix)) {
        scalSelectedDate = isCurrentMonth
            ? monthPrefix + '-' + String(curD).padStart(2, '0')
            : monthPrefix + '-01';
    }

    for (const tile of calendarGrid.querySelectorAll('button[data-date]')) {
        const statuses = scalGetDayStatuses(tile.dataset.date);
        const dominant = statuses[0] || null;
        tile.classList.remove(...Object.values(STATUS_CLASS));
        if (dominant && STATUS_CLASS[dominant]) {
            tile.classList.add(STATUS_CLASS[dominant]);
        }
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

window.addEventListener('popstate', () => {
    const params = new URL(window.location.href).searchParams;
    const y = Number(params.get('year'));
    const m = Number(params.get('month'));
    const today = new Date();
    scalYear = Number.isInteger(y) && y >= 1900 && y <= 2200 ? y : today.getFullYear();
    scalMonth = Number.isInteger(m) && m >= 1 && m <= 12 ? m : today.getMonth() + 1;
    scalLoadAndRender('none');
});

document.addEventListener('DOMContentLoaded', function () {
    document.getElementById('scalTodayBtn')?.addEventListener('click', scalGoToday);
    document.getElementById('scalQuickToday')?.addEventListener('click', scalGoToday);
    document.getElementById('scalPrevBtn')?.addEventListener('click', scalPrevMonth);
    document.getElementById('scalNextBtn')?.addEventListener('click', scalNextMonth);
    document.getElementById('pfOpenLegendBtn')?.addEventListener('click', () => window.openPfModal?.('pfLegendModal'));

    document.addEventListener('keydown', (e) => {
        const tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.metaKey || e.ctrlKey || e.altKey) return;
        if (e.key === 't' || e.key === 'T') { e.preventDefault(); scalGoToday(); }
        else if (e.key === '[') { e.preventDefault(); scalPrevMonth(); }
        else if (e.key === ']') { e.preventDefault(); scalNextMonth(); }
    });

    // Instant SSR hydration (eliminates loading flash on initial render)
    const ssrEvents = @json($initialCalendarEvents ?? null);
    if (Array.isArray(ssrEvents)) {
        scalDataState = 'ready';
        scalEventMap = groupCalendarEventsByDate(ssrEvents, scalYear, scalMonth);
        if (calendarLoadStatus) calendarLoadStatus.textContent = '';
        if (calendarRetry) calendarRetry.hidden = true;
        if (typeof syncCalendarRecordsMonth === 'function') {
            syncCalendarRecordsMonth(scalYear, scalMonth);
        }
        scalRender();
    } else {
        scalLoadAndRender('replace');
    }

    // Touch swipe month navigation on mobile
    const swipeCard = document.getElementById('pfCalSwipeArea');
    if (swipeCard) {
        let tx = 0, ty = 0;
        swipeCard.addEventListener('touchstart', e => {
            tx = e.changedTouches[0].screenX;
            ty = e.changedTouches[0].screenY;
        }, { passive: true });
        swipeCard.addEventListener('touchend', e => {
            const dx = tx - e.changedTouches[0].screenX;
            const dy = Math.abs(ty - e.changedTouches[0].screenY);
            if (Math.abs(dx) > 65 && dy < 60) {
                dx > 0 ? scalNextMonth() : scalPrevMonth();
            }
        }, { passive: true });
    }
});
</script>
@endif
@endsection
