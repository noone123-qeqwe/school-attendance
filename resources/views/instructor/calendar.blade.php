@extends('layouts.app')

@section('page-title', 'School Calendar')

@section('content')
@php
    $nowDate = now('Asia/Manila');
    $initialSelected = ($nowDate->year === (int) $year && $nowDate->month === (int) $month)
        ? $nowDate->copy()
        : \Carbon\Carbon::create($year, $month, 1);
@endphp

<style>
    #tfCalendarApp .tf-cal-filter-pill:focus-visible,
    #tfCalendarApp .tf-cal-nav-btn:focus-visible,
    #tfCalendarApp .tf-cal-today-btn:focus-visible,
    #tfCalendarApp .tf-cal-upcoming-row:focus-visible,
    #tfCalendarApp .tf-cal-kpi-card:focus-visible {
        outline: 2px solid color-mix(in srgb, var(--tf-rose) 68%, transparent);
        outline-offset: 2px;
    }
    @media (max-width: 767.98px) {
        #tfCalendarApp .tf-cal-filter-pill { height: 32px; }
        #tfCalendarApp .tf-cal-nav-btn { width: 34px; height: 34px; }
        #tfCalendarApp .tf-cal-today-btn { min-height: 30px; }
        #tfCalendarApp .tf-cal-upcoming-row { min-height: 46px; }
    }
    @media (max-width: 359.98px) {
        #tfCalendarApp .tf-cal-kpi-card { min-height: 54px; padding: 8px 7px; gap: 6px; }
        #tfCalendarApp .tf-cal-kpi-icon { width: 24px; height: 24px; }
        #tfCalendarApp .tf-cal-kpi-label {
            white-space: normal;
            overflow: visible;
            text-overflow: clip;
            line-height: 1.15;
        }
        #tfCalendarApp .tf-cal-kpi-val { font-size: 14px; }
    }
</style>

<div class="tf-cal-page" id="tfCalendarApp">
    {{-- Compact Interactive Monthly KPI Ribbon --}}
    <section class="tf-cal-kpi-grid" aria-label="Monthly calendar summary">
        <button type="button" class="tf-cal-kpi-card is-interactive" data-kpi-filter="all" title="Show all calendar items">
            <span class="tf-cal-kpi-icon is-brand" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>
            </span>
            <div class="tf-cal-kpi-body">
                <span class="tf-cal-kpi-label">Total This Month</span>
                <span class="tf-cal-kpi-val" id="tfKpiTotal">0</span>
            </div>
        </button>
        <button type="button" class="tf-cal-kpi-card is-interactive" data-kpi-filter="holiday" title="Filter to Holidays & No-Class">
            <span class="tf-cal-kpi-icon is-teal" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v4"/><path d="m16.2 7.8 2.9-2.9"/><path d="M18 12h4"/><path d="m16.2 16.2 2.9 2.9"/><path d="M12 18v4"/><path d="m4.9 19.1 2.9-2.9"/><path d="M2 12h4"/><path d="m4.9 4.9 2.9 2.9"/></svg>
            </span>
            <div class="tf-cal-kpi-body">
                <span class="tf-cal-kpi-label">Holidays &amp; No-Class</span>
                <span class="tf-cal-kpi-val" id="tfKpiHolidays">0</span>
            </div>
        </button>
        <button type="button" class="tf-cal-kpi-card is-interactive" data-kpi-filter="exam" title="Filter to Exams & Academic">
            <span class="tf-cal-kpi-icon is-sky" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
            </span>
            <div class="tf-cal-kpi-body">
                <span class="tf-cal-kpi-label">Exams &amp; Classes</span>
                <span class="tf-cal-kpi-val" id="tfKpiAcademic">0</span>
            </div>
        </button>
        <button type="button" class="tf-cal-kpi-card is-interactive" data-kpi-filter="school_event" title="Filter to Events & Meetings">
            <span class="tf-cal-kpi-icon is-amber" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </span>
            <div class="tf-cal-kpi-body">
                <span class="tf-cal-kpi-label">Events &amp; Meetings</span>
                <span class="tf-cal-kpi-val" id="tfKpiEvents">0</span>
            </div>
        </button>
    </section>

    {{-- Main Split Workspace: Precision Monthly Matrix + Balanced Day Agenda & Schedule --}}
    <div class="tf-cal-layout">
        {{-- Left: Integrated Command Header + Filter Rail + 1px Hairline Calendar Matrix --}}
        <section class="tf-card tf-cal-card" id="tfCalSwipeArea" aria-label="Monthly faculty calendar">
            <div class="tf-cal-head">
                <div class="tf-cal-month-group">
                    <h2 class="tf-cal-month-title" id="tfCalMonthLabel" aria-live="polite">
                        {{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}
                    </h2>
                    <button type="button" class="tf-cal-today-btn" id="tfCalTodayBtn" hidden>Today</button>
                </div>

                <div class="tf-cal-head-actions">
                    <label class="tf-cal-search-wrap" for="tfCalSearchInput">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                        <input type="search" id="tfCalSearchInput" class="tf-cal-search-input" placeholder="Search events…" autocomplete="off" aria-label="Search events this month">
                    </label>
                    <div class="tf-cal-nav-arrows">
                        <button type="button" class="tf-cal-nav-btn" id="tfCalPrevBtn" title="Previous month ([)" aria-label="Previous month">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                        </button>
                        <button type="button" class="tf-cal-nav-today" id="tfCalQuickToday" title="Jump to today (T)">Today</button>
                        <button type="button" class="tf-cal-nav-btn" id="tfCalNextBtn" title="Next month (])" aria-label="Next month">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                        </button>
                    </div>
                </div>
            </div>

            {{-- Integrated Single-Line Filter Rail --}}
            <div class="tf-cal-toolbar">
                <div class="tf-cal-filter-pills" role="group" aria-label="Filter calendar by event type">
                    <button type="button" class="tf-cal-filter-pill active" data-cal-filter="all" aria-pressed="true">
                        <span>All</span>
                        <span class="tf-cal-filter-count" id="tfCountAll">0</span>
                    </button>
                    <button type="button" class="tf-cal-filter-pill" data-cal-filter="holiday" aria-pressed="false">
                        <span class="tf-cal-dot is-holiday"></span>
                        <span>Holidays</span>
                        <span class="tf-cal-filter-count" id="tfCountHoliday">0</span>
                    </button>
                    <button type="button" class="tf-cal-filter-pill" data-cal-filter="exam" aria-pressed="false">
                        <span class="tf-cal-dot is-exam"></span>
                        <span>Exams</span>
                        <span class="tf-cal-filter-count" id="tfCountExam">0</span>
                    </button>
                    <button type="button" class="tf-cal-filter-pill" data-cal-filter="school_event" aria-pressed="false">
                        <span class="tf-cal-dot is-school_event"></span>
                        <span>School Events</span>
                        <span class="tf-cal-filter-count" id="tfCountSchoolEvent">0</span>
                    </button>
                    <button type="button" class="tf-cal-filter-pill" data-cal-filter="meeting" aria-pressed="false">
                        <span class="tf-cal-dot is-meeting"></span>
                        <span>Meetings</span>
                        <span class="tf-cal-filter-count" id="tfCountMeeting">0</span>
                    </button>
                    <button type="button" class="tf-cal-filter-pill" data-cal-filter="class" aria-pressed="false">
                        <span class="tf-cal-dot is-class"></span>
                        <span>Classes</span>
                        <span class="tf-cal-filter-count" id="tfCountClass">0</span>
                    </button>
                </div>
            </div>

            {{-- Recessed Hairline Calendar Frame --}}
            <div class="tf-cal-grid-body">
                <div class="tf-cal-matrix-frame">
                    <div class="tf-cal-weekdays" aria-hidden="true">
                        @foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $idx => $wd)
                            <div class="tf-cal-wd {{ $idx === 0 ? 'is-sun' : ($idx === 6 ? 'is-sat' : '') }}">{{ $wd }}</div>
                        @endforeach
                    </div>

                    <div class="tf-cal-grid" id="tfCalGrid" role="group" aria-label="Calendar days"></div>
                </div>
            </div>

            <div class="tf-cal-foot">
                <div class="tf-cal-legend" aria-label="Calendar legend">
                    <span class="tf-cal-legend-item"><span class="tf-cal-dot is-today"></span> Today</span>
                    <span class="tf-cal-legend-item"><span class="tf-cal-dot is-holiday"></span> Holiday</span>
                    <span class="tf-cal-legend-item"><span class="tf-cal-dot is-exam"></span> Exam</span>
                    <span class="tf-cal-legend-item"><span class="tf-cal-dot is-school_event"></span> School Event</span>
                    <span class="tf-cal-legend-item"><span class="tf-cal-dot is-meeting"></span> Meeting</span>
                    <span class="tf-cal-legend-item"><span class="tf-cal-dot is-class"></span> Class</span>
                </div>
                <div class="tf-cal-foot-right">
                    <span class="tf-cal-kbd-hint" aria-hidden="true"><kbd>←</kbd><kbd>→</kbd> Days · <kbd>T</kbd> Today</span>
                    <div class="tf-cal-status-msg" id="tfCalStatusWrap" hidden>
                        <span id="tfCalStatusText" role="status"></span>
                        <button type="button" class="tf-btn tf-btn-ghost tf-btn-sm" id="tfCalRetryBtn" hidden>Retry</button>
                    </div>
                </div>
            </div>
        </section>

        {{-- Right: Selected Date Agenda + Full-Height Month Schedule --}}
        <aside class="tf-cal-side">
            <section class="tf-card tf-cal-agenda-card" aria-live="polite" aria-label="Selected day agenda">
                <div class="tf-cal-agenda-head">
                    <div class="tf-cal-leaf-group">
                        <div class="tf-cal-leaf" aria-hidden="true">
                            <span class="tf-cal-leaf-mon" id="tfLeafMonth">{{ $initialSelected->format('M') }}</span>
                            <span class="tf-cal-leaf-day" id="tfLeafDay">{{ $initialSelected->format('d') }}</span>
                        </div>
                        <div style="min-width:0;">
                            <div class="tf-cal-agenda-title-row">
                                <h3 class="tf-cal-agenda-title" id="tfAgendaDateTitle">{{ $initialSelected->format('l, M j, Y') }}</h3>
                            </div>
                            <div class="tf-cal-agenda-sub" id="tfAgendaDateSub">Selected day schedule</div>
                        </div>
                    </div>
                    <span class="tf-pill tf-pill-brand" id="tfAgendaCountPill">0 items</span>
                </div>
                <div class="tf-cal-agenda-body" id="tfAgendaBody">
                    <div class="tf-cal-empty">Loading schedule…</div>
                </div>
            </section>

            <section class="tf-card tf-cal-upcoming-card" aria-label="This month schedule">
                <div class="tf-cal-upcoming-head">
                    <div class="tf-cal-upcoming-head-copy">
                        <h3 class="tf-card-title" style="margin:0;font-size:13.5px;">This Month’s Schedule</h3>
                        <span class="tf-card-sub" id="tfUpcomingSub">{{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}</span>
                    </div>
                    <span class="tf-pill tf-pill-muted" id="tfUpcomingCount">0</span>
                </div>
                <div class="tf-cal-upcoming-list" id="tfUpcomingList">
                    <div class="tf-cal-empty">No matching events this month.</div>
                </div>
            </section>
        </aside>
    </div>
</div>

{{-- Event Details Modal (Oxblood & Porcelain) --}}
<div class="tf-modal-backdrop" id="tfViewEventModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="tfViewEventTitle">
    <div class="tf-modal-card">
        <div class="tf-modal-head">
            <div style="min-width:0;">
                <h3 id="tfViewEventTitle">Event Details</h3>
                <p id="tfViewEventTypeSub">Campus Calendar</p>
            </div>
            <button type="button" class="tf-modal-close" data-close-modal="tfViewEventModal" aria-label="Close">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <div class="tf-modal-body">
            <div class="tf-cal-detail-grid">
                <div class="tf-cal-detail-row">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span id="tfViewEventTime">—</span>
                </div>
                <div class="tf-cal-detail-row" id="tfViewLocationRow" hidden>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                    <span id="tfViewEventLocation"></span>
                </div>
                <div class="tf-cal-detail-row" id="tfViewDescRow" hidden>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" x2="8" y1="13" y2="13"/><line x1="16" x2="8" y1="17" y2="17"/></svg>
                    <span id="tfViewEventDesc" style="white-space:pre-line;"></span>
                </div>
                <div class="tf-cal-resched-note" id="tfViewReasonRow" hidden>
                    <strong>Reschedule note:</strong> <span id="tfViewEventReason"></span>
                </div>
                <div id="tfViewAttendeesRow" hidden>
                    <div class="tf-label" style="margin-bottom:6px;">Attendees</div>
                    <div id="tfViewEventAttendees" style="display:flex;flex-direction:column;gap:6px;max-height:170px;overflow-y:auto;"></div>
                </div>
            </div>
        </div>
        <div class="tf-modal-foot">
            <button type="button" class="tf-btn tf-btn-maroon tf-btn-sm" id="tfViewRescheduleBtn" hidden>Reschedule Event</button>
            <button type="button" class="tf-btn tf-btn-ghost tf-btn-sm" data-close-modal="tfViewEventModal">Close</button>
        </div>
    </div>
    <button type="button" class="tf-modal-circle-close" data-close-modal="tfViewEventModal" aria-label="Close event details">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
    </button>
</div>

{{-- Reschedule Event Modal (Oxblood & Porcelain) --}}
<div class="tf-modal-backdrop" id="tfRescheduleModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="tfReschedTitle">
    <div class="tf-modal-card">
        <div class="tf-modal-head">
            <div>
                <h3 id="tfReschedTitle">Reschedule Event</h3>
                <p id="tfRescheduleEventName">Update schedule and notify attendees</p>
            </div>
            <button type="button" class="tf-modal-close" data-close-modal="tfRescheduleModal" aria-label="Close">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <form id="tfRescheduleForm">
            @csrf
            <input type="hidden" id="tfRescheduleEventId" name="event_id">
            <div class="tf-modal-body" style="display:flex;flex-direction:column;gap:12px;">
                <div>
                    <label class="tf-label" for="tfRescheduleDate">New Date</label>
                    <input type="date" id="tfRescheduleDate" name="date" class="tf-input" required>
                </div>
                <div class="tf-cal-form-grid">
                    <div>
                        <label class="tf-label" for="tfRescheduleStart">Start Time</label>
                        <input type="time" id="tfRescheduleStart" name="start_time" class="tf-input" required>
                    </div>
                    <div>
                        <label class="tf-label" for="tfRescheduleEnd">End Time</label>
                        <input type="time" id="tfRescheduleEnd" name="end_time" class="tf-input" required>
                    </div>
                </div>
                <div>
                    <label class="tf-label" for="tfRescheduleLocation">Location</label>
                    <input type="text" id="tfRescheduleLocation" name="location" class="tf-input" placeholder="e.g., Room 302 or Auditorium">
                </div>
                <div>
                    <label class="tf-label" for="tfRescheduleReason">Reason for Rescheduling</label>
                    <textarea id="tfRescheduleReason" name="reschedule_reason" class="tf-textarea" rows="3" required placeholder="Briefly explain why this event is being moved..."></textarea>
                </div>
            </div>
            <div class="tf-modal-foot">
                <button type="button" class="tf-btn tf-btn-ghost tf-btn-sm" data-close-modal="tfRescheduleModal">Cancel</button>
                <button type="submit" class="tf-btn tf-btn-maroon tf-btn-sm" id="tfRescheduleSubmitBtn">Save &amp; Notify Attendees</button>
            </div>
        </form>
    </div>
    <button type="button" class="tf-modal-circle-close" data-close-modal="tfRescheduleModal" aria-label="Close reschedule form">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
    </button>
</div>

<script @cspNonce>
(function () {
    'use strict';

    const MONTH_NAMES = ['January','February','March','April','May','June',
                         'July','August','September','October','November','December'];
    const SHORT_MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    const TYPE_LABELS = {
        holiday: 'Holiday',
        exam: 'Exam',
        school_event: 'School Event',
        meeting: 'Meeting',
        class: 'Class',
    };
    const TYPE_PRIORITY = ['holiday', 'exam', 'meeting', 'school_event', 'class'];
    const DATA_ENDPOINT = @js(route('teacher.calendar.data', absolute: false));
    const RESCHEDULE_BASE = @js(url('/teacher/calendar/reschedule'));
    const CSRF_TOKEN = @js(csrf_token());
    const SERVER_TODAY = @js(now('Asia/Manila')->toDateString());

    let currentYear = {{ (int) $year }};
    let currentMonth = {{ (int) $month }};
    let activeFilter = 'all';
    let searchQuery = '';
    let allEvents = [];
    let selectedDate = @js($initialSelected->toDateString());
    let dataState = 'ready';
    let activeFetchController = null;
    let activeModalEvent = null;

    const gridEl = document.getElementById('tfCalGrid');
    const monthLabelEl = document.getElementById('tfCalMonthLabel');
    const todayBtn = document.getElementById('tfCalTodayBtn');
    const quickTodayBtn = document.getElementById('tfCalQuickToday');
    const searchInput = document.getElementById('tfCalSearchInput');
    const statusWrap = document.getElementById('tfCalStatusWrap');
    const statusText = document.getElementById('tfCalStatusText');
    const retryBtn = document.getElementById('tfCalRetryBtn');

    function pad2(n) { return String(n).padStart(2, '0'); }
    function monthKey(y, m) { return y + '-' + pad2(m); }

    function relativeDayTag(dateStr) {
        if (!dateStr || !SERVER_TODAY) return '';
        const d1 = new Date(SERVER_TODAY + 'T00:00:00');
        const d2 = new Date(dateStr + 'T00:00:00');
        const diff = Math.round((d2 - d1) / 86400000);
        if (diff === 0) return 'Today';
        if (diff === 1) return 'Tomorrow';
        if (diff === -1) return 'Yesterday';
        if (diff > 1) return 'In ' + diff + 'd';
        return Math.abs(diff) + 'd ago';
    }

    function normalizeType(rawType) {
        const t = String(rawType || 'school_event').toLowerCase();
        if (TYPE_LABELS[t]) return t;
        return 'school_event';
    }

    function eventDatePart(ev) {
        return typeof ev?.start === 'string' ? ev.start.slice(0, 10) : '';
    }

    function formatClock(isoStr) {
        if (!isoStr || !isoStr.includes('T')) return null;
        const d = new Date(isoStr);
        if (Number.isNaN(d.getTime())) return null;
        return d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }

    function formatTimeRange(ev) {
        if (ev.allDay || normalizeType(ev.type) === 'holiday') return 'All Day';
        const s = formatClock(ev.start);
        const e = formatClock(ev.end);
        if (s && e) return s + ' – ' + e;
        return s || 'Scheduled';
    }

    function pillClassForType(t) {
        switch (t) {
            case 'holiday': return 'tf-pill-teal';
            case 'exam': return 'tf-pill-brand';
            case 'school_event': return 'tf-pill-violet';
            case 'meeting': return 'tf-pill-amber';
            case 'class': return 'tf-pill-sky';
            default: return 'tf-pill-muted';
        }
    }

    function filterEventsForMonth(list) {
        const key = monthKey(currentYear, currentMonth);
        const start = key + '-01';
        const end = key + '-' + pad2(new Date(currentYear, currentMonth, 0).getDate());
        return (Array.isArray(list) ? list : []).filter(ev => {
            const d = eventDatePart(ev);
            return d.length === 10 && d >= start && d <= end;
        });
    }

    function filteredEvents() {
        const q = searchQuery.trim().toLowerCase();
        return allEvents.filter(ev => {
            if (activeFilter !== 'all' && normalizeType(ev.type) !== activeFilter) return false;
            if (!q) return true;
            const hay = [ev.title, ev.location, ev.description, TYPE_LABELS[normalizeType(ev.type)]].join(' ').toLowerCase();
            return hay.includes(q);
        });
    }

    function groupByDate(list) {
        const map = {};
        list.forEach(ev => {
            const d = eventDatePart(ev);
            if (!d) return;
            (map[d] ??= []).push(ev);
        });
        return map;
    }

    function setActiveFilter(nextFilter) {
        activeFilter = nextFilter || 'all';
        document.querySelectorAll('[data-cal-filter]').forEach(b => {
            const active = b.dataset.calFilter === activeFilter;
            b.classList.toggle('active', active);
            b.setAttribute('aria-pressed', String(active));
        });
        document.querySelectorAll('[data-kpi-filter]').forEach(k => {
            k.classList.toggle('is-active', k.dataset.kpiFilter === activeFilter && activeFilter !== 'all');
        });
        renderGrid();
        renderUpcoming();
        renderAgenda(selectedDate);
    }

    function updateCounters() {
        const counts = { all: allEvents.length, holiday: 0, exam: 0, school_event: 0, meeting: 0, class: 0 };
        allEvents.forEach(ev => {
            const t = normalizeType(ev.type);
            counts[t] = (counts[t] || 0) + 1;
        });

        const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = String(val); };
        setText('tfKpiTotal', counts.all);
        setText('tfKpiHolidays', counts.holiday);
        setText('tfKpiAcademic', counts.exam + counts.class);
        setText('tfKpiEvents', counts.school_event + counts.meeting);

        setText('tfCountAll', counts.all);
        setText('tfCountHoliday', counts.holiday);
        setText('tfCountExam', counts.exam);
        setText('tfCountSchoolEvent', counts.school_event);
        setText('tfCountMeeting', counts.meeting);
        setText('tfCountClass', counts.class);
    }

    function renderGrid() {
        const key = monthKey(currentYear, currentMonth);
        const monthName = MONTH_NAMES[currentMonth - 1];
        if (monthLabelEl) monthLabelEl.textContent = monthName + ' ' + currentYear;

        const now = new Date();
        const clientTodayStr = monthKey(now.getFullYear(), now.getMonth() + 1) + '-' + pad2(now.getDate());
        const todayStr = SERVER_TODAY || clientTodayStr;
        const [todayY, todayM] = todayStr.split('-').map(Number);
        const isCurrentMonth = currentYear === todayY && currentMonth === todayM;
        if (todayBtn) todayBtn.hidden = isCurrentMonth;
        if (quickTodayBtn) {
            quickTodayBtn.classList.toggle('is-at-today', isCurrentMonth && selectedDate === todayStr);
        }

        if (!selectedDate || !selectedDate.startsWith(key)) {
            selectedDate = isCurrentMonth ? todayStr : (key + '-01');
        }

        const firstDay = new Date(currentYear, currentMonth - 1, 1).getDay();
        const dayCount = new Date(currentYear, currentMonth, 0).getDate();
        const prevLast = new Date(currentYear, currentMonth - 1, 0);
        const prevY = prevLast.getFullYear();
        const prevM = prevLast.getMonth() + 1;
        const prevDays = prevLast.getDate();
        const nextFirst = new Date(currentYear, currentMonth, 1);
        const nextY = nextFirst.getFullYear();
        const nextM = nextFirst.getMonth() + 1;
        const totalCells = firstDay + dayCount;
        const trailing = (7 - (totalCells % 7)) % 7;

        const visibleMap = groupByDate(filteredEvents());
        const frag = document.createDocumentFragment();

        // Leading previous-month overflow days
        for (let i = firstDay - 1; i >= 0; i--) {
            const dNum = prevDays - i;
            const outStr = monthKey(prevY, prevM) + '-' + pad2(dNum);
            const col = (firstDay - 1 - i) % 7;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'tf-cal-cell is-outside' + (col === 0 ? ' is-sunday' : (col === 6 ? ' is-saturday' : ''));
            btn.dataset.outsideDate = outStr;
            btn.tabIndex = -1;
            btn.setAttribute('aria-label', 'Go to ' + outStr);
            const top = document.createElement('div');
            top.className = 'tf-cal-cell-top';
            const num = document.createElement('span');
            num.className = 'tf-cal-num';
            num.textContent = String(dNum);
            top.appendChild(num);
            btn.appendChild(top);
            frag.appendChild(btn);
        }

        // Current month days
        for (let day = 1; day <= dayCount; day++) {
            const dateStr = key + '-' + pad2(day);
            const evts = visibleMap[dateStr] || [];
            const isToday = dateStr === todayStr;
            const col = (firstDay + day - 1) % 7;
            const isSunday = col === 0;
            const isSaturday = col === 6;
            const isSelected = dateStr === selectedDate;

            const typesPresent = TYPE_PRIORITY.filter(t => evts.some(ev => normalizeType(ev.type) === t));
            const dominant = typesPresent[0] || null;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'tf-cal-cell';
            if (isSunday) btn.classList.add('is-sunday');
            if (isSaturday) btn.classList.add('is-saturday');
            if (isToday) btn.classList.add('is-today');
            if (isSelected) btn.classList.add('is-selected');
            if (dominant) btn.classList.add('has-' + dominant);
            btn.dataset.date = dateStr;
            btn.setAttribute('aria-label', monthName + ' ' + day + ', ' + currentYear + (isToday ? ', Today' : '') + (evts.length ? (' — ' + evts.length + ' events') : ''));
            if (isToday) btn.setAttribute('aria-current', 'date');
            btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');

            const top = document.createElement('div');
            top.className = 'tf-cal-cell-top';
            const num = document.createElement('span');
            num.className = 'tf-cal-num';
            num.textContent = String(day);
            top.appendChild(num);

            // Show Today pill, and only show count badge when multiple events share the day (no visual noise for 1 item)
            if (isToday || evts.length > 1) {
                const topRight = document.createElement('span');
                topRight.className = 'tf-cal-cell-top-right';
                if (isToday) {
                    const todayTag = document.createElement('span');
                    todayTag.className = 'tf-cal-today-tag';
                    todayTag.textContent = 'Today';
                    topRight.appendChild(todayTag);
                }
                if (evts.length > 1) {
                    const cnt = document.createElement('span');
                    cnt.className = 'tf-cal-count-badge';
                    cnt.textContent = String(evts.length);
                    topRight.appendChild(cnt);
                }
                top.appendChild(topRight);
            }
            btn.appendChild(top);

            if (evts.length > 0) {
                const chipsWrap = document.createElement('div');
                chipsWrap.className = 'tf-cal-chips';
                evts.slice(0, 2).forEach(ev => {
                    const chip = document.createElement('span');
                    chip.className = 'tf-cal-chip is-' + normalizeType(ev.type);
                    chip.textContent = ev.title || 'Event';
                    chip.title = (ev.title || 'Event') + ' · ' + formatTimeRange(ev);
                    chip.addEventListener('click', (evt) => {
                        evt.stopPropagation();
                        renderAgenda(dateStr);
                        openEventDetails(ev);
                    });
                    chipsWrap.appendChild(chip);
                });
                btn.appendChild(chipsWrap);

                if (evts.length > 2) {
                    const more = document.createElement('span');
                    more.className = 'tf-cal-more';
                    more.textContent = '+' + (evts.length - 2) + ' more';
                    btn.appendChild(more);
                }
            }

            const dotsRow = document.createElement('div');
            dotsRow.className = 'tf-cal-mobile-dots';
            dotsRow.setAttribute('aria-hidden', 'true');
            typesPresent.slice(0, 3).forEach(t => {
                const dot = document.createElement('span');
                dot.className = 'tf-cal-mobile-dot is-' + t;
                dotsRow.appendChild(dot);
            });
            btn.appendChild(dotsRow);

            frag.appendChild(btn);
        }

        // Trailing next-month overflow days
        for (let t = 1; t <= trailing; t++) {
            const outStr = monthKey(nextY, nextM) + '-' + pad2(t);
            const col = (totalCells + t - 1) % 7;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'tf-cal-cell is-outside' + (col === 0 ? ' is-sunday' : (col === 6 ? ' is-saturday' : ''));
            btn.dataset.outsideDate = outStr;
            btn.tabIndex = -1;
            btn.setAttribute('aria-label', 'Go to ' + outStr);
            const top = document.createElement('div');
            top.className = 'tf-cal-cell-top';
            const num = document.createElement('span');
            num.className = 'tf-cal-num';
            num.textContent = String(t);
            top.appendChild(num);
            btn.appendChild(top);
            frag.appendChild(btn);
        }

        if (gridEl) gridEl.replaceChildren(frag);
    }

    function openEventDetails(ev) {
        activeModalEvent = ev;
        const t = normalizeType(ev.type);
        const dStr = eventDatePart(ev);
        const dObj = dStr ? new Date(dStr + 'T00:00:00') : new Date();

        document.getElementById('tfViewEventTitle').textContent = ev.title || 'Event Details';
        document.getElementById('tfViewEventTypeSub').textContent = (TYPE_LABELS[t] || 'Event') + (ev.status === 'rescheduled' ? ' · Rescheduled' : '');
        document.getElementById('tfViewEventTime').textContent =
            dObj.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) + ' · ' + formatTimeRange(ev);

        const locRow = document.getElementById('tfViewLocationRow');
        const locVal = document.getElementById('tfViewEventLocation');
        if (ev.location) {
            locVal.textContent = ev.location;
            locRow.hidden = false;
        } else {
            locRow.hidden = true;
        }

        const descRow = document.getElementById('tfViewDescRow');
        const descVal = document.getElementById('tfViewEventDesc');
        if (ev.description) {
            descVal.textContent = ev.description;
            descRow.hidden = false;
        } else {
            descRow.hidden = true;
        }

        const reasonRow = document.getElementById('tfViewReasonRow');
        const reasonVal = document.getElementById('tfViewEventReason');
        if (ev.status === 'rescheduled' && ev.reschedule_reason) {
            reasonVal.textContent = ev.reschedule_reason;
            reasonRow.hidden = false;
        } else {
            reasonRow.hidden = true;
        }

        const attRow = document.getElementById('tfViewAttendeesRow');
        const attList = document.getElementById('tfViewEventAttendees');
        attList.replaceChildren();
        if (Array.isArray(ev.attendees) && ev.attendees.length > 0) {
            ev.attendees.forEach(a => {
                const r = document.createElement('div');
                r.style.cssText = 'display:flex;align-items:center;justify-content:space-between;padding:6px 10px;border-radius:8px;background:var(--tf-surface-2);border:1px solid var(--tf-border);font-size:12px;';
                const nm = document.createElement('span');
                nm.textContent = a.name || 'Attendee';
                const st = document.createElement('span');
                st.className = 'tf-pill ' + (a.response === 'accepted' ? 'tf-pill-live' : (a.response === 'declined' ? 'tf-pill-danger' : 'tf-pill-muted'));
                st.textContent = a.response || 'pending';
                r.append(nm, st);
                attList.appendChild(r);
            });
            attRow.hidden = false;
        } else {
            attRow.hidden = true;
        }

        const reschedBtn = document.getElementById('tfViewRescheduleBtn');
        if (reschedBtn) {
            reschedBtn.hidden = !ev.editable;
        }

        window.openTfModal?.('tfViewEventModal');
    }

    function openRescheduleModal(ev) {
        if (!ev || !ev.editable) return;
        const rawId = String(ev.id || '').replace(/^event_/, '');
        document.getElementById('tfRescheduleEventId').value = rawId;
        document.getElementById('tfRescheduleEventName').textContent = ev.title || 'Event';
        document.getElementById('tfRescheduleDate').value = eventDatePart(ev);

        const startTime = (typeof ev.start === 'string' && ev.start.includes('T')) ? ev.start.split('T')[1].slice(0, 5) : '08:00';
        const endTime = (typeof ev.end === 'string' && ev.end.includes('T')) ? ev.end.split('T')[1].slice(0, 5) : '09:00';
        document.getElementById('tfRescheduleStart').value = startTime;
        document.getElementById('tfRescheduleEnd').value = endTime;
        document.getElementById('tfRescheduleLocation').value = ev.location || '';
        document.getElementById('tfRescheduleReason').value = '';

        window.closeTfModal?.('tfViewEventModal');
        window.openTfModal?.('tfRescheduleModal');
    }

    function renderAgenda(dateStr) {
        selectedDate = dateStr;
        if (gridEl) {
            gridEl.querySelectorAll('button[data-date]').forEach(tile => {
                const match = tile.dataset.date === dateStr;
                tile.classList.toggle('is-selected', match);
                tile.setAttribute('aria-pressed', match ? 'true' : 'false');
            });
        }
        if (quickTodayBtn) {
            quickTodayBtn.classList.toggle('is-at-today', dateStr === SERVER_TODAY);
        }

        const dObj = new Date(dateStr + 'T00:00:00');
        document.getElementById('tfLeafMonth').textContent = SHORT_MONTHS[dObj.getMonth()];
        document.getElementById('tfLeafDay').textContent = pad2(dObj.getDate());
        document.getElementById('tfAgendaDateTitle').textContent =
            dObj.toLocaleDateString('en-US', { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' });

        const list = filteredEvents();
        const visibleMap = groupByDate(list);
        const dayEvents = visibleMap[dateStr] || [];
        const isTodayAgenda = dateStr === SERVER_TODAY;
        const relTag = relativeDayTag(dateStr);
        const leafEl = document.querySelector('#tfCalendarApp .tf-cal-leaf');
        if (leafEl) leafEl.classList.toggle('is-today-leaf', isTodayAgenda);
        const countLabel = dayEvents.length
            ? (dayEvents.length + ' scheduled ' + (dayEvents.length === 1 ? 'item' : 'items'))
            : 'Clear day';
        document.getElementById('tfAgendaDateSub').textContent = relTag
            ? (relTag + ' · ' + countLabel)
            : countLabel;
        document.getElementById('tfAgendaCountPill').textContent = dayEvents.length + ' ' + (dayEvents.length === 1 ? 'item' : 'items');

        const bodyEl = document.getElementById('tfAgendaBody');
        bodyEl.replaceChildren();

        if (dataState === 'loading') {
            const box = document.createElement('div');
            box.className = 'tf-cal-empty';
            box.textContent = 'Loading calendar events…';
            bodyEl.appendChild(box);
            return;
        }
        if (dataState === 'error') {
            const box = document.createElement('div');
            box.className = 'tf-cal-empty';
            box.style.color = 'var(--tf-danger)';
            box.textContent = 'Unable to load events for this month.';
            bodyEl.appendChild(box);
            return;
        }
        if (dayEvents.length === 0) {
            const box = document.createElement('div');
            box.className = 'tf-cal-empty';
            const msg = document.createElement('div');
            msg.className = 'tf-cal-empty-copy';
            msg.textContent = activeFilter === 'all'
                ? 'No campus events, exams, or holidays scheduled.'
                : 'No ' + (TYPE_LABELS[activeFilter] || activeFilter).toLowerCase() + ' items on this date.';
            box.appendChild(msg);

            // Offer an intelligent quick-jump to the next upcoming date in this month
            const sortedFuture = [...list]
                .filter(ev => eventDatePart(ev) > dateStr)
                .sort((a, b) => eventDatePart(a).localeCompare(eventDatePart(b)));
            if (sortedFuture.length > 0) {
                const nextEv = sortedFuture[0];
                const nextDateStr = eventDatePart(nextEv);
                const nextObj = new Date(nextDateStr + 'T00:00:00');
                const jump = document.createElement('button');
                jump.type = 'button';
                jump.className = 'tf-cal-empty-jump';
                jump.textContent = 'Next: ' + SHORT_MONTHS[nextObj.getMonth()] + ' ' + nextObj.getDate() + ' · ' + (nextEv.title || 'Event') + ' →';
                jump.addEventListener('click', () => renderAgenda(nextDateStr));
                box.appendChild(jump);
            }
            bodyEl.appendChild(box);
            document.querySelectorAll('#tfUpcomingList .tf-cal-upcoming-row').forEach(row => {
                row.classList.toggle('is-active', row.dataset.date === dateStr);
            });
            return;
        }

        dayEvents.forEach(ev => {
            const t = normalizeType(ev.type);
            const card = document.createElement('div');
            card.className = 'tf-cal-agenda-item is-' + t;

            const top = document.createElement('div');
            top.className = 'tf-cal-agenda-item-top';

            const name = document.createElement('div');
            name.className = 'tf-cal-agenda-item-name';
            name.textContent = ev.title || 'Event';

            const pill = document.createElement('span');
            pill.className = 'tf-pill ' + pillClassForType(t);
            pill.textContent = TYPE_LABELS[t] || 'Event';

            top.append(name, pill);
            card.appendChild(top);

            const meta = document.createElement('div');
            meta.className = 'tf-cal-agenda-item-meta';
            meta.textContent = formatTimeRange(ev) + (ev.location ? ' · ' + ev.location : '');
            card.appendChild(meta);

            if (ev.description) {
                const desc = document.createElement('p');
                desc.className = 'tf-cal-agenda-desc';
                desc.textContent = ev.description;
                card.appendChild(desc);
            }

            if (ev.status === 'rescheduled' && ev.reschedule_reason) {
                const note = document.createElement('div');
                note.className = 'tf-cal-resched-note';
                note.textContent = 'Rescheduled: ' + ev.reschedule_reason;
                card.appendChild(note);
            }

            const actions = document.createElement('div');
            actions.className = 'tf-cal-agenda-actions';

            const detailsBtn = document.createElement('button');
            detailsBtn.type = 'button';
            detailsBtn.className = 'tf-btn tf-btn-ghost tf-btn-sm';
            detailsBtn.textContent = 'Details';
            detailsBtn.addEventListener('click', () => openEventDetails(ev));
            actions.appendChild(detailsBtn);

            if (ev.editable) {
                const reschedBtn = document.createElement('button');
                reschedBtn.type = 'button';
                reschedBtn.className = 'tf-btn tf-btn-maroon tf-btn-sm';
                reschedBtn.textContent = 'Reschedule';
                reschedBtn.addEventListener('click', () => openRescheduleModal(ev));
                actions.appendChild(reschedBtn);
            }

            card.appendChild(actions);
            bodyEl.appendChild(card);
        });

        document.querySelectorAll('#tfUpcomingList .tf-cal-upcoming-row').forEach(row => {
            row.classList.toggle('is-active', row.dataset.date === dateStr);
        });
    }

    function renderUpcoming() {
        const listEl = document.getElementById('tfUpcomingList');
        const subEl = document.getElementById('tfUpcomingSub');
        const cntEl = document.getElementById('tfUpcomingCount');
        if (subEl) subEl.textContent = MONTH_NAMES[currentMonth - 1] + ' ' + currentYear;

        const items = [...filteredEvents()].sort((a, b) => String(a.start || '').localeCompare(String(b.start || '')));
        if (cntEl) cntEl.textContent = String(items.length);
        listEl.replaceChildren();

        if (!items.length) {
            const empty = document.createElement('div');
            empty.className = 'tf-cal-empty';
            empty.textContent = searchQuery.trim()
                ? 'No events match "' + searchQuery.trim() + '".'
                : (activeFilter === 'all'
                    ? 'No events scheduled in ' + MONTH_NAMES[currentMonth - 1] + '.'
                    : 'No matching ' + (TYPE_LABELS[activeFilter] || activeFilter).toLowerCase() + ' items this month.');
            listEl.appendChild(empty);
            return;
        }

        items.forEach(ev => {
            const dStr = eventDatePart(ev);
            const dObj = new Date(dStr + 'T00:00:00');
            const t = normalizeType(ev.type);
            const rel = relativeDayTag(dStr);

            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'tf-cal-upcoming-row is-' + t + (dStr === selectedDate ? ' is-active' : '');
            row.dataset.date = dStr;
            row.addEventListener('click', () => renderAgenda(dStr));

            const badge = document.createElement('span');
            badge.className = 'tf-cal-upcoming-date';
            badge.textContent = SHORT_MONTHS[dObj.getMonth()] + ' ' + pad2(dObj.getDate());

            const body = document.createElement('div');
            body.className = 'tf-cal-upcoming-body';
            const title = document.createElement('div');
            title.className = 'tf-cal-upcoming-title';
            title.textContent = ev.title || 'Event';
            const sub = document.createElement('div');
            sub.className = 'tf-cal-upcoming-sub';
            sub.textContent = (TYPE_LABELS[t] || 'Event') + ' · ' + formatTimeRange(ev);
            body.append(title, sub);

            row.append(badge, body);
            if (rel) {
                const relSpan = document.createElement('span');
                relSpan.className = 'tf-cal-upcoming-rel' + (dStr === SERVER_TODAY ? ' is-today' : (dStr < SERVER_TODAY ? ' is-past' : ''));
                relSpan.textContent = rel;
                row.appendChild(relSpan);
            }
            listEl.appendChild(row);
        });
    }

    function renderAll() {
        updateCounters();
        renderGrid();
        renderUpcoming();
        renderAgenda(selectedDate);
    }

    async function loadMonth(historyMode = 'push') {
        activeFetchController?.abort();
        const ctrl = new AbortController();
        activeFetchController = ctrl;

        const key = monthKey(currentYear, currentMonth);
        const start = key + '-01';
        const end = key + '-' + pad2(new Date(currentYear, currentMonth, 0).getDate());

        dataState = 'loading';
        if (statusWrap) statusWrap.hidden = false;
        if (statusText) statusText.textContent = 'Loading month…';
        if (retryBtn) retryBtn.hidden = true;
        renderGrid();
        renderAgenda(selectedDate);

        const url = new URL(DATA_ENDPOINT, window.location.origin);
        url.search = new URLSearchParams({ start, end });

        const timer = setTimeout(() => ctrl.abort(), 12000);
        try {
            const res = await fetch(url, {
                signal: ctrl.signal,
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (ctrl !== activeFetchController) return;
            allEvents = filterEventsForMonth(data);
            dataState = 'ready';
            if (statusWrap) statusWrap.hidden = true;
            if (statusText) statusText.textContent = '';
            renderAll();
        } catch (err) {
            if (ctrl !== activeFetchController) return;
            dataState = 'error';
            allEvents = [];
            if (statusWrap) statusWrap.hidden = false;
            if (statusText) statusText.textContent = 'Could not load events for this month.';
            if (retryBtn) retryBtn.hidden = false;
            renderAll();
        } finally {
            clearTimeout(timer);
        }

        const pageUrl = new URL(window.location.href);
        pageUrl.searchParams.set('year', currentYear);
        pageUrl.searchParams.set('month', currentMonth);
        if (historyMode === 'push') window.history.pushState({}, '', pageUrl);
        else if (historyMode === 'replace') window.history.replaceState({}, '', pageUrl);
    }

    function jumpToDate(dateStr) {
        if (!dateStr || dateStr.length !== 10) return;
        const [y, m] = dateStr.split('-').map(Number);
        selectedDate = dateStr;
        if (y === currentYear && m === currentMonth) {
            renderAgenda(dateStr);
            const btn = gridEl?.querySelector('button[data-date="' + dateStr + '"]');
            btn?.focus();
            return;
        }
        currentYear = y;
        currentMonth = m;
        loadMonth('push');
    }

    function prevMonth() {
        currentMonth--;
        if (currentMonth < 1) { currentMonth = 12; currentYear--; }
        loadMonth('push');
    }

    function nextMonth() {
        currentMonth++;
        if (currentMonth > 12) { currentMonth = 1; currentYear++; }
        loadMonth('push');
    }

    function goToday() {
        const todayStr = SERVER_TODAY || (() => {
            const now = new Date();
            return monthKey(now.getFullYear(), now.getMonth() + 1) + '-' + pad2(now.getDate());
        })();
        jumpToDate(todayStr);
    }

    // Bind navigation & clicks
    document.getElementById('tfCalPrevBtn')?.addEventListener('click', prevMonth);
    document.getElementById('tfCalNextBtn')?.addEventListener('click', nextMonth);
    todayBtn?.addEventListener('click', goToday);
    quickTodayBtn?.addEventListener('click', goToday);
    retryBtn?.addEventListener('click', () => loadMonth('none'));

    searchInput?.addEventListener('input', (e) => {
        searchQuery = e.target.value || '';
        renderGrid();
        renderUpcoming();
        renderAgenda(selectedDate);
    });

    gridEl?.addEventListener('click', (e) => {
        const cell = e.target.closest('button[data-date]');
        if (cell) {
            renderAgenda(cell.dataset.date);
            return;
        }
        const outside = e.target.closest('button[data-outside-date]');
        if (outside) {
            jumpToDate(outside.dataset.outsideDate);
        }
    });

    // Keyboard navigation across calendar days & shortcuts
    document.addEventListener('keydown', (e) => {
        const tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.metaKey || e.ctrlKey || e.altKey) return;
        if (document.querySelector('.tf-modal-backdrop.open')) return;

        if (e.key === 't' || e.key === 'T') {
            e.preventDefault();
            goToday();
            return;
        }
        if (e.key === '[') { e.preventDefault(); prevMonth(); return; }
        if (e.key === ']') { e.preventDefault(); nextMonth(); return; }

        const stepMap = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
        const delta = stepMap[e.key];
        if (!delta) return;
        if (!gridEl?.contains(document.activeElement) && document.activeElement !== document.body) return;
        e.preventDefault();
        const base = new Date((selectedDate || SERVER_TODAY) + 'T00:00:00');
        base.setDate(base.getDate() + delta);
        const nextStr = monthKey(base.getFullYear(), base.getMonth() + 1) + '-' + pad2(base.getDate());
        jumpToDate(nextStr);
    });

    document.querySelectorAll('[data-cal-filter]').forEach(btn => {
        btn.addEventListener('click', () => setActiveFilter(btn.dataset.calFilter || 'all'));
    });

    document.querySelectorAll('[data-kpi-filter]').forEach(card => {
        card.addEventListener('click', () => {
            const target = card.dataset.kpiFilter || 'all';
            setActiveFilter(activeFilter === target ? 'all' : target);
        });
    });

    document.getElementById('tfViewRescheduleBtn')?.addEventListener('click', () => {
        if (activeModalEvent) openRescheduleModal(activeModalEvent);
    });

    // Reschedule submit handler
    document.getElementById('tfRescheduleForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const submitBtn = document.getElementById('tfRescheduleSubmitBtn');
        const id = document.getElementById('tfRescheduleEventId').value;
        if (!id) return;

        const formData = new FormData(form);
        formData.append('_method', 'PUT');

        if (submitBtn) submitBtn.disabled = true;
        try {
            const res = await fetch(RESCHEDULE_BASE + '/' + encodeURIComponent(id), {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': CSRF_TOKEN,
                    'Accept': 'application/json',
                },
            });
            const data = await res.json();
            if (res.ok && data.success) {
                window.closeTfModal?.('tfRescheduleModal');
                form.reset();
                window.showToast?.('Event rescheduled and attendees notified.', 'success');
                loadMonth('none');
            } else {
                window.showToast?.(data.message || 'Unable to reschedule event.', 'error');
            }
        } catch (err) {
            window.showToast?.('Network error while rescheduling event.', 'error');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });

    // Mobile swipe navigation
    const swipeArea = document.getElementById('tfCalSwipeArea');
    if (swipeArea) {
        let sx = 0, sy = 0;
        swipeArea.addEventListener('touchstart', (e) => {
            sx = e.changedTouches[0].screenX;
            sy = e.changedTouches[0].screenY;
        }, { passive: true });
        swipeArea.addEventListener('touchend', (e) => {
            const dx = sx - e.changedTouches[0].screenX;
            const dy = Math.abs(sy - e.changedTouches[0].screenY);
            if (Math.abs(dx) > 65 && dy < 60) {
                if (dx > 0) nextMonth();
                else prevMonth();
            }
        }, { passive: true });
    }

    window.addEventListener('popstate', () => {
        const params = new URL(window.location.href).searchParams;
        const y = Number(params.get('year'));
        const m = Number(params.get('month'));
        const now = new Date();
        currentYear = Number.isInteger(y) && y >= 1900 && y <= 2200 ? y : now.getFullYear();
        currentMonth = Number.isInteger(m) && m >= 1 && m <= 12 ? m : now.getMonth() + 1;
        loadMonth('none');
    });

    // Instant SSR Hydration
    const ssrEvents = @json($initialCalendarEvents ?? null);
    if (Array.isArray(ssrEvents)) {
        allEvents = filterEventsForMonth(ssrEvents);
        dataState = 'ready';
        renderAll();
    } else {
        loadMonth('replace');
    }
})();
</script>
@endsection
