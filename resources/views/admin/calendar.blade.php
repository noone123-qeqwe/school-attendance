@extends('layouts.app')

@section('page-title', 'Calendar & Events')

@section('content')
<div id="holidayCalendarPage" class="af-stack">
<style>
    .af-cal-shell {
        display: flex;
        flex-direction: column;
        gap: 18px;
        width: 100%;
        max-width: 1500px;
        margin: 0 auto;
    }
    .af-cal-topbar {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
    }
    .af-cal-heading {
        margin: 0;
        font-size: 20px;
        font-weight: 700;
        letter-spacing: -0.025em;
        color: var(--af-text);
        display: flex;
        align-items: center;
        gap: 9px;
    }
    .af-cal-heading i { color: var(--af-rose); }
    .af-cal-sub {
        margin: 3px 0 0;
        font-size: 12.5px;
        color: var(--af-text-secondary);
        line-height: 1.55;
    }
    .af-cal-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .af-cal-overview {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 12px;
    }
    .af-cal-stat {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
        padding: 15px 17px;
        background: var(--af-surface-card);
        border: 1px solid var(--af-border);
        border-radius: 14px;
        box-shadow: var(--af-shadow-card);
    }
    .af-cal-stat-icon {
        width: 40px;
        height: 40px;
        flex: 0 0 40px;
        display: grid;
        place-items: center;
        border-radius: 12px;
        background: var(--af-brand-pill-bg);
        color: var(--af-rose);
        font-size: 17px;
    }
    .af-cal-stat-copy { min-width: 0; }
    .af-cal-stat-value {
        display: block;
        color: var(--af-text);
        font-size: 20px;
        font-weight: 750;
        line-height: 1.1;
        font-variant-numeric: tabular-nums;
    }
    .af-cal-stat-label {
        display: block;
        margin-top: 4px;
        color: var(--af-text-muted);
        font-size: 11px;
        font-weight: 600;
    }
    .af-cal-content {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(270px, 320px);
        align-items: start;
        gap: 16px;
    }
    .af-cal-board,
    .af-cal-agenda {
        background: var(--af-surface-card);
        border: 1px solid var(--af-border);
        border-radius: 17px;
        padding: 20px;
        box-shadow: var(--af-shadow-card);
    }
    .af-cal-agenda { min-width: 0; }
    .af-cal-agenda-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 16px;
    }
    .af-cal-agenda-title {
        margin: 0;
        color: var(--af-text);
        font-size: 14px;
        font-weight: 750;
        letter-spacing: -0.01em;
    }
    .af-cal-agenda-sub {
        margin: 4px 0 0;
        color: var(--af-text-muted);
        font-size: 11.5px;
        line-height: 1.45;
    }
    .af-cal-agenda-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 26px;
        height: 26px;
        padding: 0 7px;
        border-radius: 999px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
        color: var(--af-text-secondary);
        font-size: 11px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .af-cal-agenda-list { display: flex; flex-direction: column; gap: 8px; }
    .af-cal-agenda-item {
        display: grid;
        grid-template-columns: 42px minmax(0, 1fr);
        align-items: center;
        gap: 10px;
        padding: 9px;
        border: 1px solid var(--af-border);
        border-radius: 12px;
        background: var(--af-surface-2);
        color: inherit;
        text-decoration: none;
        transition: border-color 140ms ease, background-color 140ms ease, transform 140ms ease;
    }
    .af-cal-agenda-item:hover {
        color: inherit;
        border-color: var(--af-border-strong);
        background: var(--af-surface-3);
        transform: translateY(-1px);
    }
    .af-cal-agenda-date {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        width: 42px;
        min-height: 46px;
        border-radius: 9px;
        background: var(--af-surface-card);
        border: 1px solid var(--af-border);
        line-height: 1;
    }
    .af-cal-agenda-month {
        color: var(--af-text-muted);
        font-size: 9px;
        font-weight: 800;
        letter-spacing: .06em;
        text-transform: uppercase;
    }
    .af-cal-agenda-day {
        margin-top: 4px;
        color: var(--af-text);
        font-size: 16px;
        font-weight: 750;
        font-variant-numeric: tabular-nums;
    }
    .af-cal-agenda-copy { min-width: 0; }
    .af-cal-agenda-name {
        display: block;
        overflow: hidden;
        color: var(--af-text);
        font-size: 11.5px;
        font-weight: 700;
        line-height: 1.4;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .af-cal-agenda-type {
        display: block;
        margin-top: 4px;
        color: var(--af-text-muted);
        font-size: 10px;
        font-weight: 600;
    }
    .af-cal-agenda-empty {
        padding: 24px 12px;
        border: 1px dashed var(--af-border-strong);
        border-radius: 12px;
        color: var(--af-text-muted);
        text-align: center;
        font-size: 12px;
        line-height: 1.5;
    }
    .af-cal-nav-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 17px;
    }
    .af-cal-month-meta { min-width: 0; text-align: center; }
    .af-cal-arrow {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
        color: var(--af-text-soft);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 15px;
        text-decoration: none;
        transition: background-color 140ms ease, border-color 140ms ease, color 140ms ease;
    }
    .af-cal-arrow:hover {
        background: var(--af-surface-3);
        border-color: var(--af-border-strong);
        color: var(--af-rose);
    }
    .af-cal-month-title {
        font-size: 20px;
        font-weight: 750;
        letter-spacing: -0.02em;
        color: var(--af-text);
    }
    .af-cal-month-count { margin-top: 4px; color: var(--af-text-muted); font-size: 11px; }
    .af-cal-weekdays {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 6px;
        padding: 9px 4px;
        margin-bottom: 10px;
        border-radius: 11px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
    }
    .af-cal-weekday {
        text-align: center;
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: var(--af-text-muted);
    }
    .af-cal-weekday.is-sun { color: var(--af-danger); }
    .af-cal-grid {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 8px;
    }
    .af-cal-tile {
        width: 100%;
        min-height: 88px;
        border-radius: 13px;
        border: 1px solid var(--af-border);
        background: var(--af-surface-2);
        padding: 9px;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        justify-content: space-between;
        position: relative;
        cursor: pointer;
        text-align: left;
        font: inherit;
        color: var(--af-text);
        transition: background-color 140ms ease, border-color 140ms ease, transform 120ms ease;
    }
    .af-cal-tile:hover {
        background: var(--af-surface-3);
        border-color: var(--af-border-strong);
        transform: translateY(-1px);
    }
    .af-cal-tile.empty {
        visibility: hidden;
        pointer-events: none;
        background: transparent;
        border-color: transparent;
    }
    .af-cal-tile-head {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 4px;
    }
    .af-cal-day-num {
        font-size: 13px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: var(--af-text);
        line-height: 1;
    }
    .af-cal-today-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 6px;
        border-radius: 999px;
        background: rgba(243, 240, 236, 0.16);
        border: 1px solid rgba(243, 240, 236, 0.44);
        color: #F3F0EC;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        line-height: 1.1;
        flex-shrink: 0;
    }
    .af-cal-tile.sunday .af-cal-day-num { color: var(--af-danger); }
    .af-cal-tile:focus-visible,
    .af-cal-arrow:focus-visible,
    .af-cal-agenda-item:focus-visible {
        outline: 3px solid color-mix(in srgb, var(--af-rose) 46%, transparent);
        outline-offset: 2px;
    }
    .af-cal-tile.holiday-day,
    .af-cal-tile.has-event {
        background: var(--af-danger-bg);
        border-color: var(--af-danger-border);
    }
    .af-cal-tile.holiday-day .af-cal-day-num,
    .af-cal-tile.has-event .af-cal-day-num {
        color: var(--af-danger);
    }
    /* High-visibility current-date spotlight (takes precedence over event/holiday fill) */
    .af-cal-tile.today,
    .af-cal-tile.today.holiday-day,
    .af-cal-tile.today.has-event {
        background: linear-gradient(155deg, rgba(138, 48, 69, 0.64) 0%, rgba(78, 28, 40, 0.52) 58%, rgba(36, 14, 21, 0.92) 100%);
        border: 2px solid #F3F0EC;
        box-shadow: 0 0 0 3px rgba(243, 240, 236, 0.18), 0 10px 22px rgba(78, 28, 40, 0.48), inset 0 1px 0 rgba(255, 255, 255, 0.28);
    }
    .af-cal-tile.today:hover {
        background: linear-gradient(155deg, rgba(154, 55, 78, 0.74) 0%, rgba(92, 33, 47, 0.62) 58%, rgba(44, 17, 26, 0.94) 100%);
        border-color: #FFFFFF;
    }
    .af-cal-tile.today .af-cal-day-num,
    .af-cal-tile.today.sunday .af-cal-day-num,
    .af-cal-tile.today.holiday-day .af-cal-day-num,
    .af-cal-tile.today.has-event .af-cal-day-num {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 26px;
        height: 26px;
        padding: 0 6px;
        border-radius: 999px;
        background: #F3F0EC;
        color: #180C10;
        font-weight: 800;
        box-shadow: 0 2px 10px rgba(243, 240, 236, 0.34);
    }
    .af-cal-legend-dot.is-today {
        width: 11px;
        height: 11px;
        border-radius: 3.5px;
        background: rgba(138, 48, 69, 0.80);
        border: 1.5px solid #F3F0EC;
        box-shadow: 0 0 0 1px rgba(243, 240, 236, 0.24);
    }
    .af-cal-tile-pill {
        width: 100%;
        font-size: 10px;
        font-weight: 600;
        color: var(--af-text-soft);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        margin-top: 4px;
    }
    .af-cal-dots {
        display: flex;
        align-items: center;
        gap: 4px;
        margin-top: 4px;
    }
    .af-cal-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: var(--af-danger);
        flex-shrink: 0;
    }
    .af-cal-dot.t-local { background: var(--af-amber); }
    .af-cal-dot.t-school { background: var(--af-rose); }
    .af-cal-dot.t-no_class { background: #818CF8; }
    .af-cal-dot.t-announcement { background: var(--af-sky); }
    .af-cal-dot.t-school_event { background: var(--af-emerald); }

    .af-cal-legend {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 16px;
        margin-top: 18px;
        padding-top: 14px;
        border-top: 1px solid var(--af-border);
    }
    .af-cal-legend-item {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 11.5px;
        font-weight: 600;
        color: var(--af-text-secondary);
    }
    .af-cal-legend-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
    }

    /* Modals */
    .hcal-modal-overlay {
        position: fixed;
        inset: 0;
        z-index: 2100;
        background: var(--af-overlay);
        backdrop-filter: blur(6px);
        -webkit-backdrop-filter: blur(6px);
        display: none;
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .hcal-modal-overlay.active { display: flex; }
    .hcal-modal {
        width: 100%;
        max-width: 500px;
        background: var(--af-surface);
        border: 1px solid var(--af-border-strong);
        border-radius: 16px;
        box-shadow: var(--af-shadow-modal);
        overflow: hidden;
    }
    .hcal-modal-header {
        padding: 16px 20px;
        border-bottom: 1px solid var(--af-border);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }
    .hcal-modal-title {
        font-size: 15px;
        font-weight: 700;
        color: var(--af-text);
    }
    .hcal-modal-close {
        width: 30px;
        height: 30px;
        border-radius: 8px;
        border: 1px solid var(--af-border);
        background: var(--af-surface-2);
        color: var(--af-text-secondary);
        font-size: 18px;
        line-height: 1;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .hcal-modal-close:hover {
        color: var(--af-text);
        border-color: var(--af-border-strong);
    }
    .hcal-modal-body {
        padding: 18px 20px;
        max-height: 62dvh;
        overflow-y: auto;
    }
    .hcal-modal-footer {
        padding: 13px 20px;
        border-top: 1px solid var(--af-border);
        background: var(--af-surface-2);
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
    }
    .hcal-form-group { margin-bottom: 14px; }
    .hcal-form-label {
        display: block;
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--af-text-muted);
        margin-bottom: 6px;
    }
    .hcal-form-input,
    .hcal-form-select,
    .hcal-form-textarea {
        width: 100%;
        padding: 9px 12px;
        border-radius: 9px;
        border: 1px solid var(--af-border);
        background: var(--af-input-bg);
        color: var(--af-text);
        font-size: 13px;
    }
    .hcal-form-textarea { min-height: 82px; resize: vertical; }
    .hcal-details-item {
        padding: 13px 14px;
        border-radius: 11px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
    }
    .hcal-event-action-btn {
        width: 28px;
        height: 28px;
        border-radius: 7px;
        border: 1px solid var(--af-border);
        background: var(--af-surface);
        color: var(--af-text-soft);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
    }
    .hcal-event-action-btn:hover { color: var(--af-rose); border-color: var(--af-border-strong); }
    .hcal-event-action-btn.danger:hover { color: var(--af-danger); border-color: var(--af-danger-border); }

    @media (max-width: 1100px) {
        .af-cal-content { grid-template-columns: minmax(0, 1fr) 280px; }
    }
    @media (max-width: 900px) {
        .af-cal-content { grid-template-columns: minmax(0, 1fr); }
        .af-cal-agenda-list { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 767.98px) {
        .af-cal-overview { gap: 8px; }
        .af-cal-stat { align-items: flex-start; gap: 8px; padding: 11px 9px; }
        .af-cal-stat-icon { width: 31px; height: 31px; flex-basis: 31px; border-radius: 9px; font-size: 13px; }
        .af-cal-stat-value { font-size: 17px; }
        .af-cal-stat-label { font-size: 9.5px; line-height: 1.3; }
        .af-cal-board, .af-cal-agenda { padding: 14px 12px; border-radius: 14px; }
        .af-cal-grid { gap: 5px; }
        .af-cal-weekdays { gap: 2px; padding: 8px 2px; }
        .af-cal-weekday { font-size: 9px; }
        .af-cal-tile {
            min-height: 60px;
            padding: 6px 3px;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
        }
        .af-cal-tile-head { justify-content: center; }
        .af-cal-today-pill { display: none; }
        .af-cal-day-num { font-size: 12px; }
        .af-cal-tile.today .af-cal-day-num { min-width: 24px; height: 24px; font-size: 12px; }
        .af-cal-tile-pill { display: none; }
        .af-cal-dots { margin-top: 6px; }
        .af-cal-legend { justify-content: flex-start; gap: 10px 14px; }
        .af-cal-agenda-list { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 420px) {
        .af-cal-overview { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .af-cal-stat { flex-direction: row; align-items: center; padding: 11px 9px; }
        .af-cal-stat:last-child { grid-column: 1 / -1; }
        .af-cal-stat-label { min-height: 0; }
        .af-cal-month-title { font-size: 17px; }
        .af-cal-nav-row { gap: 7px; }
        .af-cal-arrow { width: 34px; height: 34px; flex: 0 0 34px; }
    }
</style>

@php
    $hcalStart = \Carbon\Carbon::create($calYear, $calMonth, 1);
    $hcalEnd = $hcalStart->copy()->endOfMonth();
    $hcalPrev = $hcalStart->copy()->subMonth();
    $hcalNext = $hcalStart->copy()->addMonth();
    $hcalStartDow = $hcalStart->dayOfWeek;
    $hcalNow = now('Asia/Manila');
    $hcalIsCurrentMonth = ($hcalNow->year == $calYear && $hcalNow->month == $calMonth);
    $hcalToday = $hcalNow->day;
    $isAuditor = (auth()->user()?->admin_sub_role ?? '') === 'auditor';
    $hcalMonthItems = collect($hcalEventsMap ?? [])
        ->filter(fn ($events, $dateKey) => str_starts_with((string) $dateKey, $hcalStart->format('Y-m')))
        ->flatten(1);
    $hcalMonthItemCount = $hcalMonthItems->count();
    $hcalHolidayCount = $hcalMonthItems->where('source', 'holiday')->count();
    $hcalSchoolEventCount = $hcalMonthItems->where('type', 'school_event')->count();
    $hcalUpcomingPreview = collect($hcalUpcoming ?? [])->take(6);
@endphp

<div class="af-cal-shell">
    <div class="af-cal-topbar">
        <div>
            <h1 class="af-cal-heading">
                <i class="bi bi-calendar3" aria-hidden="true"></i>
                School Calendar
            </h1>
            <p class="af-cal-sub">One view for school holidays, campus events, and announcements.</p>
        </div>

        <div class="af-cal-actions">
            @unless($isAuditor)
                <form action="{{ route('admin.calendar.syncHolidays') }}" method="POST" data-af-confirm="Auto-populate official Philippine and school holidays into the calendar?" data-af-confirm-title="Sync holidays" data-af-confirm-label="Sync holidays" data-af-confirm-tone="primary" style="margin: 0;">
                    @csrf
                    <button type="submit" class="af-btn af-btn-ghost" title="Auto-populate official national and school holidays">
                        <i class="bi bi-magic" aria-hidden="true"></i> Sync Holidays
                    </button>
                </form>
            @endunless
            <a href="?hcal_year={{ $hcalNow->year }}&hcal_month={{ $hcalNow->month }}" class="af-btn af-btn-ghost">
                <i class="bi bi-calendar-check me-1" aria-hidden="true"></i> Today
            </a>
            @unless($isAuditor)
                <button type="button" class="af-btn af-btn-primary" onclick="openHcalModal()">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add Holiday / Event
                </button>
            @endunless
        </div>
    </div>

    <div class="af-cal-overview" aria-label="Calendar summary for {{ $hcalStart->format('F Y') }}">
        <div class="af-cal-stat">
            <span class="af-cal-stat-icon"><i class="bi bi-calendar2-week" aria-hidden="true"></i></span>
            <span class="af-cal-stat-copy"><strong class="af-cal-stat-value">{{ $hcalMonthItemCount }}</strong><span class="af-cal-stat-label">Scheduled this month</span></span>
        </div>
        <div class="af-cal-stat">
            <span class="af-cal-stat-icon"><i class="bi bi-calendar-heart" aria-hidden="true"></i></span>
            <span class="af-cal-stat-copy"><strong class="af-cal-stat-value">{{ $hcalHolidayCount }}</strong><span class="af-cal-stat-label">Holiday entries</span></span>
        </div>
        <div class="af-cal-stat">
            <span class="af-cal-stat-icon"><i class="bi bi-megaphone" aria-hidden="true"></i></span>
            <span class="af-cal-stat-copy"><strong class="af-cal-stat-value">{{ $hcalSchoolEventCount }}</strong><span class="af-cal-stat-label">School events</span></span>
        </div>
    </div>

    <div class="af-cal-content">
    <section class="af-cal-board" aria-label="Monthly calendar">
        <div class="af-cal-nav-row">
            <a href="?hcal_year={{ $hcalPrev->year }}&hcal_month={{ $hcalPrev->month }}" class="af-cal-arrow" title="Previous Month" aria-label="Previous Month">
                <i class="bi bi-chevron-left"></i>
            </a>
            <div class="af-cal-month-meta">
                <div class="af-cal-month-title">{{ $hcalStart->format('F Y') }}</div>
                <div class="af-cal-month-count">{{ $hcalMonthItemCount }} {{ \Illuminate\Support\Str::plural('calendar item', $hcalMonthItemCount) }}</div>
            </div>
            <a href="?hcal_year={{ $hcalNext->year }}&hcal_month={{ $hcalNext->month }}" class="af-cal-arrow" title="Next Month" aria-label="Next Month">
                <i class="bi bi-chevron-right"></i>
            </a>
        </div>

        <div class="af-cal-weekdays">
            @foreach(['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'] as $idx => $dayLbl)
                <div class="af-cal-weekday {{ $idx === 0 ? 'is-sun' : '' }}">{{ $dayLbl }}</div>
            @endforeach
        </div>

        <div class="af-cal-grid">
            @for($i = 0; $i < $hcalStartDow; $i++)
                <div class="af-cal-tile empty" aria-hidden="true"></div>
            @endfor

            @for($d = 1; $d <= $hcalEnd->day; $d++)
                @php
                    $dt = \Carbon\Carbon::create($calYear, $calMonth, $d);
                    $dateKey = $dt->format('Y-m-d');
                    $formattedDate = $dt->format('l, F j, Y');
                    $isToday = $hcalIsCurrentMonth && $d === $hcalToday;
                    $isSunday = $dt->dayOfWeek === 0;
                    $dayEvents = $hcalEventsMap[$dateKey] ?? [];
                    $hasEvents = count($dayEvents) > 0;
                    $isHoliday = collect($dayEvents)->where('source', 'holiday')->isNotEmpty();

                    $cls = '';
                    if ($isToday) $cls .= ' today';
                    if ($isSunday) $cls .= ' sunday';
                    if ($hasEvents) $cls .= ' has-event';
                    if ($isHoliday) $cls .= ' holiday-day';
                @endphp
                <button type="button" class="af-cal-tile{{ $cls }}" @if($isToday) aria-current="date" @endif onclick="openHcalDateDetails('{{ $dateKey }}', '{{ $formattedDate }}')" aria-label="{{ $formattedDate }}{{ $isToday ? ', today' : '' }}{{ $hasEvents ? ', ' . count($dayEvents) . ' scheduled ' . \Illuminate\Support\Str::plural('item', count($dayEvents)) : ', no scheduled events' }}" title="{{ $hasEvents ? collect($dayEvents)->pluck('name')->join(', ') : 'View or add events' }}">
                    <span class="af-cal-tile-head">
                        <span class="af-cal-day-num">{{ $d }}</span>
                        @if($isToday)
                            <span class="af-cal-today-pill">Today</span>
                        @endif
                    </span>
                    @if($hasEvents)
                        <span class="af-cal-tile-pill">{{ $dayEvents[0]['name'] ?? 'Event' }}</span>
                        <span class="af-cal-dots">
                            @foreach(collect($dayEvents)->unique('type')->take(3) as $evt)
                                <span class="af-cal-dot t-{{ $evt['type'] ?? 'national' }}"></span>
                            @endforeach
                        </span>
                    @endif
                </button>
            @endfor
        </div>

        <div class="af-cal-legend">
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot is-today"></span> Today</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-danger);"></span> National</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-amber);"></span> Local</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-rose);"></span> School</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:#818CF8;"></span> No Class</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-sky);"></span> Announcement</div>
        </div>
    </section>

    <aside class="af-cal-agenda" aria-labelledby="hcalAgendaTitle">
        <div class="af-cal-agenda-head">
            <div>
                <h2 class="af-cal-agenda-title" id="hcalAgendaTitle">Coming up</h2>
                <p class="af-cal-agenda-sub">The next dates on the school calendar</p>
            </div>
            <span class="af-cal-agenda-count">{{ $hcalUpcomingPreview->count() }}</span>
        </div>
        @if($hcalUpcomingPreview->isNotEmpty())
            <div class="af-cal-agenda-list">
                @foreach($hcalUpcomingPreview as $upcomingItem)
                    @php
                        $upcomingDate = \Carbon\Carbon::parse($upcomingItem->date);
                        $upcomingUrl = route('admin.calendar', ['hcal_year' => $upcomingDate->year, 'hcal_month' => $upcomingDate->month]);
                    @endphp
                    <a class="af-cal-agenda-item" href="{{ $upcomingUrl }}" title="View {{ $upcomingItem->name }} on {{ $upcomingDate->format('F j, Y') }}">
                        <span class="af-cal-agenda-date"><span class="af-cal-agenda-month">{{ $upcomingDate->format('M') }}</span><span class="af-cal-agenda-day">{{ $upcomingDate->format('j') }}</span></span>
                        <span class="af-cal-agenda-copy"><span class="af-cal-agenda-name">{{ $upcomingItem->name }}</span><span class="af-cal-agenda-type">{{ $upcomingItem->type_label }}</span></span>
                    </a>
                @endforeach
            </div>
        @else
            <div class="af-cal-agenda-empty"><i class="bi bi-calendar2-check d-block mb-2" aria-hidden="true"></i>No upcoming school dates are scheduled.</div>
        @endif
    </aside>
    </div>
</div>

{{-- Calendar Event Details Modal --}}
<div class="hcal-modal-overlay" id="hcalDetailsModalOverlay">
    <div class="hcal-modal" style="max-width: 520px;">
        <div class="hcal-modal-header">
            <div style="display: flex; align-items: center; gap: 11px;">
                <div class="af-kpi-icon" style="width: 34px; height: 34px;">
                    <i class="bi bi-calendar-event"></i>
                </div>
                <div>
                    <div class="hcal-modal-title">Calendar Event Details</div>
                    <div id="hcalDetailsDateLabel" style="font-size: 11.5px; color: var(--af-text-muted); margin-top: 2px;"></div>
                </div>
            </div>
            <button type="button" class="hcal-modal-close" onclick="closeHcalDetailsModal()" aria-label="Close">&times;</button>
        </div>
        <div class="hcal-modal-body" id="hcalDetailsBody"></div>
        <div class="hcal-modal-footer" style="justify-content: space-between;">
            <button type="button" class="af-btn af-btn-ghost" onclick="closeHcalDetailsModal()">Close</button>
            @unless($isAuditor)
                <button type="button" class="af-btn af-btn-primary" id="hcalDetailsAddBtn" onclick="addEventForCurrentDate()">
                    <i class="bi bi-plus-lg"></i> Add Event
                </button>
            @endunless
        </div>
    </div>
</div>

{{-- Add/Edit Holiday & Event Modal --}}
<div class="hcal-modal-overlay" id="hcalModalOverlay">
    <div class="hcal-modal">
        <div class="hcal-modal-header">
            <div class="hcal-modal-title" id="hcalModalTitle">Add Holiday / Event</div>
            <button type="button" class="hcal-modal-close" onclick="closeHcalModal()" aria-label="Close">&times;</button>
        </div>
        <form id="hcalForm" method="POST" action="{{ route('admin.calendar.store') }}">
            @csrf
            <div id="hcalMethodField"></div>
            <div class="hcal-modal-body">
                <div class="hcal-form-group">
                    <label class="hcal-form-label" for="hcalName">Event Name *</label>
                    <input type="text" name="name" class="hcal-form-input" id="hcalName" required placeholder="e.g. Midterm Examinations / National Heroes Day">
                </div>
                <div class="hcal-form-group">
                    <label class="hcal-form-label" for="hcalDate">Date *</label>
                    <input type="date" name="date" class="hcal-form-input" id="hcalDate" required>
                </div>
                <div class="hcal-form-group">
                    <label class="hcal-form-label" for="hcalType">Type *</label>
                    <select name="type" class="hcal-form-select" id="hcalType" required>
                        <option value="national">National Holiday</option>
                        <option value="local">Local Holiday</option>
                        <option value="school">School Holiday</option>
                        <option value="no_class">No Classes</option>
                        <option value="school_event">School Event</option>
                    </select>
                </div>
                <div class="hcal-form-group" style="margin-bottom:0;">
                    <label class="hcal-form-label" for="hcalDesc">Description (Optional)</label>
                    <textarea name="description" class="hcal-form-textarea" id="hcalDesc" placeholder="Additional details or guidelines..."></textarea>
                </div>
            </div>
            <div class="hcal-modal-footer">
                <button type="button" class="af-btn af-btn-ghost" onclick="closeHcalModal()">Cancel</button>
                <button type="submit" class="af-btn af-btn-primary" id="hcalSubmitBtn">
                    <i class="bi bi-check-lg"></i> Save Event
                </button>
            </div>
        </form>
    </div>
</div>

<script @cspNonce>
window.hcalEventsMap = @json($hcalEventsMap ?? []);
const hcalIsAuditor = @json($isAuditor);
let selectedHcalDate = null;
let selectedHcalDateFormatted = '';

function openHcalDateDetails(dateKey, formattedDate) {
    selectedHcalDate = dateKey;
    selectedHcalDateFormatted = formattedDate;

    document.getElementById('hcalDetailsDateLabel').textContent = formattedDate;
    const body = document.getElementById('hcalDetailsBody');
    const events = window.hcalEventsMap[dateKey] || [];

    if (events.length === 0) {
        body.innerHTML = `
            <div style="text-align: center; padding: 28px 14px;">
                <div class="af-kpi-icon" style="width: 48px; height: 48px; margin: 0 auto 12px; font-size: 1.35rem;">
                    <i class="bi bi-calendar2-plus"></i>
                </div>
                <h4 style="font-size: 14.5px; font-weight: 700; color: var(--af-text); margin: 0 0 6px;">No Scheduled Events</h4>
                <p style="font-size: 12.5px; color: var(--af-text-muted); margin: 0 0 16px;">There are no holidays or announcements scheduled for this date.</p>
                ${hcalIsAuditor ? '' : `<button type="button" class="af-btn af-btn-primary" onclick="addEventForCurrentDate()"><i class="bi bi-plus-lg"></i> Add Event for this Date</button>`}
            </div>
        `;
    } else {
        let html = '<div style="display: flex; flex-direction: column; gap: 10px;">';
        events.forEach((evt, idx) => {
            const isHoliday = evt.source === 'holiday';
            const typeColorMap = {
                national: '#F07184',
                local: '#EAB354',
                school: '#D8BEC4',
                no_class: '#B794E6',
                announcement: '#6CB6E8',
                event: '#45C997',
                school_event: '#45C997'
            };
            const borderColor = typeColorMap[evt.type] || '#D8BEC4';
            const csrfToken = document.querySelector('meta[name="csrf-token"]') ? document.querySelector('meta[name="csrf-token"]').content : '';
            const safeId = Number.parseInt(evt.id, 10);

            html += `
                <div class="hcal-details-item" data-type="${escapeHtml(evt.type)}" style="border-left: 3px solid ${borderColor};">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; gap: 8px;">
                        <span class="af-pill af-pill-muted" style="text-transform: uppercase; font-size: 10px;">
                            <i class="bi ${isHoliday ? 'bi-calendar-heart' : 'bi-megaphone'}"></i>
                            ${escapeHtml(evt.type_label || evt.type)}
                        </span>
                        ${(isHoliday && !hcalIsAuditor && Number.isFinite(safeId)) ? `
                            <div style="display: flex; gap: 6px;">
                                <button type="button" class="hcal-event-action-btn" title="Edit Holiday" data-hcal-edit="1" data-date-key="${escapeHtml(dateKey)}" data-evt-idx="${idx}">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form action="/admin/calendar/${safeId}" method="POST" style="display:inline;" data-af-confirm="Delete this holiday?" data-af-confirm-title="Delete holiday" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                                    <input type="hidden" name="_token" value="${escapeHtml(csrfToken)}">
                                    <input type="hidden" name="_method" value="DELETE">
                                    <input type="hidden" name="entity_type" value="holiday">
                                    <button type="submit" class="hcal-event-action-btn danger" title="Delete Holiday"><i class="bi bi-trash3"></i></button>
                                </form>
                            </div>
                        ` : ''}
                    </div>
                    <div style="font-size: 14px; font-weight: 700; color: var(--af-text); margin-bottom: 4px;">${escapeHtml(evt.name)}</div>
                    ${evt.author ? `<div style="font-size: 11.5px; color: var(--af-text-secondary); margin-bottom: 4px;"><i class="bi bi-person me-1"></i>Posted by <strong>${escapeHtml(evt.author)}</strong></div>` : ''}
                    ${evt.location ? `<div style="font-size: 11.5px; color: var(--af-text-secondary); margin-bottom: 4px;"><i class="bi bi-geo-alt me-1"></i>${escapeHtml(evt.location)}</div>` : ''}
                    ${evt.description ? `<div style="font-size: 12.5px; color: var(--af-text-soft); line-height: 1.5; margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--af-border);">${escapeHtml(evt.description)}</div>` : ''}
                </div>
            `;
        });
        html += '</div>';
        body.innerHTML = html;
    }

    document.getElementById('hcalDetailsModalOverlay').classList.add('active');
}

function closeHcalDetailsModal() {
    const overlay = document.getElementById('hcalDetailsModalOverlay');
    if (overlay) overlay.classList.remove('active');
}

function addEventForCurrentDate() {
    closeHcalDetailsModal();
    openHcalModal(selectedHcalDate);
}

function editFromDetails(id, name, desc, type, date) {
    closeHcalDetailsModal();
    openHcalEditModal(id, name, desc, type, date);
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function escapeJs(str) {
    if (!str) return '';
    return String(str).replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/\r?\n/g, ' ');
}

function openHcalModal(prefillDate = null) {
    document.getElementById('hcalModalTitle').textContent = 'Add Holiday / Event';
    document.getElementById('hcalForm').action = '{{ route("admin.calendar.store") }}';
    document.getElementById('hcalMethodField').innerHTML = '';
    document.getElementById('hcalName').value = '';
    document.getElementById('hcalDate').value = prefillDate || selectedHcalDate || '';
    document.getElementById('hcalType').value = 'national';
    document.getElementById('hcalDesc').value = '';
    document.getElementById('hcalSubmitBtn').innerHTML = '<i class="bi bi-check-lg"></i> Save Event';
    document.getElementById('hcalModalOverlay').classList.add('active');
}

function openHcalEditModal(id, name, desc, type, date) {
    document.getElementById('hcalModalTitle').textContent = 'Edit Holiday';
    document.getElementById('hcalForm').action = '/admin/calendar/' + Number.parseInt(id, 10);
    document.getElementById('hcalMethodField').innerHTML = '<input type="hidden" name="_method" value="PUT"><input type="hidden" name="entity_type" value="holiday">';
    document.getElementById('hcalName').value = name || '';
    document.getElementById('hcalDate').value = date || '';
    document.getElementById('hcalType').value = type || 'national';
    document.getElementById('hcalDesc').value = desc || '';
    document.getElementById('hcalSubmitBtn').innerHTML = '<i class="bi bi-check-lg"></i> Update Event';
    document.getElementById('hcalModalOverlay').classList.add('active');
}

document.getElementById('hcalDetailsBody').addEventListener('click', function(e) {
    const btn = e.target.closest('[data-hcal-edit]');
    if (!btn) return;
    const dateKey = btn.getAttribute('data-date-key');
    const idx = Number.parseInt(btn.getAttribute('data-evt-idx'), 10);
    const list = (window.hcalEventsMap && window.hcalEventsMap[dateKey]) || [];
    const evt = list[idx];
    if (evt) {
        editFromDetails(evt.id, evt.name || '', evt.description || '', evt.type || 'national', evt.date || dateKey);
    }
});

function closeHcalModal() {
    const overlay = document.getElementById('hcalModalOverlay');
    if (overlay) overlay.classList.remove('active');
}

document.getElementById('hcalModalOverlay').addEventListener('click', function(e) {
    if (e.target === this) closeHcalModal();
});
document.getElementById('hcalDetailsModalOverlay').addEventListener('click', function(e) {
    if (e.target === this) closeHcalDetailsModal();
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeHcalModal();
        closeHcalDetailsModal();
    }
});
</script>
</div>
@endsection
