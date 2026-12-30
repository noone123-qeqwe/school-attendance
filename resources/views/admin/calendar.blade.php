@extends('layouts.app')

@section('page-title', 'School Calendar')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/attendance-calendar.css') }}?v={{ filemtime(public_path('css/attendance-calendar.css')) }}">
@endpush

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
    .af-cal-heading {
        margin: 0;
        font-size: 1.25rem;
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
        font-size: 0.78125rem;
        color: var(--af-text-secondary);
        line-height: 1.55;
    }
    .af-cal-content {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(280px, 340px);
        align-items: start;
        gap: 16px;
    }
    .af-cal-board,
    .af-cal-agenda {
        background: var(--af-surface-card);
        border: 1px solid var(--af-border);
        border-radius: 16px;
        padding: 18px 20px;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.05), var(--af-shadow-card);
    }
    .af-cal-board {
        display: flex;
        flex-direction: column;
    }
    .af-cal-agenda {
        min-width: 0;
        display: flex;
        flex-direction: column;
    }
    .af-cal-agenda-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 14px;
        padding-bottom: 12px;
        border-bottom: 1px solid var(--af-border);
    }
    .af-cal-agenda-title {
        margin: 0;
        color: var(--af-text);
        font-size: 0.875rem;
        font-weight: 750;
        letter-spacing: -0.01em;
    }
    .af-cal-agenda-sub {
        margin: 3px 0 0;
        color: var(--af-text-muted);
        font-size: 0.75rem;
        line-height: 1.4;
    }
    .af-cal-agenda-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 26px;
        height: 24px;
        padding: 0 7px;
        border-radius: 999px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
        color: var(--af-text-secondary);
        font-size: 0.75rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .af-cal-agenda-list {
        display: flex;
        flex-direction: column;
        gap: 6px;
        flex: 1;
        overflow-y: auto;
        scrollbar-width: thin;
        scrollbar-color: rgba(216, 190, 196, 0.22) transparent;
    }
    .af-cal-agenda-list::-webkit-scrollbar { width: 5px; }
    .af-cal-agenda-list::-webkit-scrollbar-track { background: transparent; }
    .af-cal-agenda-list::-webkit-scrollbar-thumb { background: rgba(216, 190, 196, 0.22); border-radius: 999px; }
    .af-cal-agenda-item {
        display: grid;
        grid-template-columns: 42px minmax(0, 1fr) auto;
        align-items: center;
        gap: 10px;
        padding: 8px 10px;
        border: 1px solid transparent;
        border-left: 2.5px solid var(--af-danger);
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.025);
        color: inherit;
        text-decoration: none;
        transition: border-color 140ms ease, background-color 140ms ease;
    }
    .af-cal-agenda-item:hover {
        color: inherit;
        border-color: var(--af-border);
        background: rgba(255, 255, 255, 0.055);
    }
    .af-cal-agenda-date {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        width: 42px;
        min-height: 44px;
        border-radius: 8px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
        line-height: 1;
    }
    .af-cal-agenda-month {
        color: var(--af-text-muted);
        font-size: 0.75rem;
        font-weight: 800;
        letter-spacing: .07em;
        text-transform: uppercase;
    }
    .af-cal-agenda-day {
        margin-top: 3px;
        color: var(--af-text);
        font-size: 0.9375rem;
        font-weight: 750;
        font-variant-numeric: tabular-nums;
    }
    .af-cal-agenda-copy { min-width: 0; }
    .af-cal-agenda-name {
        display: block;
        overflow: hidden;
        color: var(--af-text);
        font-size: 0.75rem;
        font-weight: 650;
        line-height: 1.35;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .af-cal-agenda-type {
        display: block;
        margin-top: 2px;
        color: var(--af-text-muted);
        font-size: 0.75rem;
        font-weight: 500;
    }
    .af-cal-agenda-rel {
        font-size: 0.75rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        padding: 2px 6px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.05);
        color: var(--af-text-secondary);
        white-space: nowrap;
    }
    .af-cal-agenda-rel.is-today {
        background: #F3F0EC;
        color: #180C10;
        font-weight: 800;
    }
    .af-cal-agenda-empty {
        padding: 24px 12px;
        border: 1px dashed rgba(255, 255, 255, 0.11);
        border-radius: 11px;
        color: var(--af-text-muted);
        text-align: center;
        font-size: 0.75rem;
        line-height: 1.5;
    }
    .af-cal-nav-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 14px;
    }
    .af-cal-arrow {
        width: 34px;
        height: 34px;
        border-radius: 9px;
        background: var(--af-surface-2);
        border: 1px solid var(--af-border);
        color: var(--af-text-soft);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.875rem;
        text-decoration: none;
        transition: background-color 140ms ease, border-color 140ms ease, color 140ms ease;
    }
    .af-cal-arrow:hover {
        background: var(--af-surface-3);
        border-color: var(--af-border-strong);
        color: var(--af-rose);
    }
    .af-cal-month-title {
        font-size: 1.1875rem;
        font-weight: 750;
        letter-spacing: -0.025em;
        color: var(--af-text);
        font-variant-numeric: tabular-nums;
    }
    .af-cal-filterbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin: 0 0 12px;
        padding: 10px 11px;
        border: 1px solid var(--af-border);
        border-radius: 11px;
        background: rgba(255, 255, 255, 0.025);
    }
    .af-cal-filter-copy { min-width: 0; }
    .af-cal-filter-label {
        display: block;
        color: var(--af-text);
        font-size: 0.75rem;
        font-weight: 700;
    }
    .af-cal-filter-status {
        display: block;
        margin-top: 2px;
        color: var(--af-text-muted);
        font-size: 0.75rem;
        line-height: 1.35;
    }
    .af-cal-filter-pills {
        display: flex;
        align-items: center;
        gap: 5px;
        min-width: 0;
        flex: 0 1 auto;
        max-width: 100%;
        overflow-x: auto;
        scrollbar-width: thin;
    }
    .af-cal-filter-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        min-height: 40px;
        padding: 0 9px;
        border: 1px solid transparent;
        border-radius: 8px;
        background: transparent;
        color: var(--af-text-secondary);
        font: inherit;
        font-size: 0.75rem;
        font-weight: 650;
        white-space: nowrap;
        cursor: pointer;
        transition: background-color 140ms ease, border-color 140ms ease, color 140ms ease;
    }
    .af-cal-filter-pill:hover { border-color: var(--af-border-strong); background: var(--af-surface-2); color: var(--af-text); }
    .af-cal-filter-pill[aria-pressed="true"] { border-color: var(--af-brand-pill-border); background: var(--af-brand-pill-bg); color: var(--af-text); }
    .af-cal-filter-pill:focus-visible { outline: 2px solid var(--af-rose); outline-offset: 2px; }
    .af-cal-filter-count {
        min-width: 18px;
        padding: 2px 5px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.07);
        color: inherit;
        font-size: 0.75rem;
        font-variant-numeric: tabular-nums;
        text-align: center;
    }
    .af-cal-tile-pill[hidden], .af-cal-dot[hidden], .af-cal-tile-more[hidden], .af-cal-agenda-item[hidden], .af-cal-agenda-filter-empty[hidden] { display: none; }
    .af-cal-agenda-filter-empty { margin-top: 8px; }
    /* Nocturne Chronicle 1px Hairline Matrix Frame */
    .af-cal-matrix-frame {
        border-radius: 12px;
        overflow: hidden;
        border: 1px solid rgba(255, 255, 255, 0.085);
        background: rgba(255, 255, 255, 0.075);
        display: flex;
        flex-direction: column;
        gap: 1px;
        flex: 1;
    }
    .af-cal-weekdays {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 1px;
        background: rgba(255, 255, 255, 0.06);
    }
    .af-cal-weekday {
        text-align: center;
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.09em;
        color: var(--af-text-muted);
        background: #140B0E;
        padding: 8px 0;
    }
    .af-cal-weekday.is-sun { color: #F08A9B; background: #12090C; }
    .af-cal-weekday.is-sat { background: #12090C; }
    .af-cal-grid {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 1px;
        background: rgba(255, 255, 255, 0.075);
        flex: 1;
    }
    .af-cal-tile {
        width: 100%;
        min-width: 0;
        min-height: 92px;
        border-radius: 0;
        border: none;
        background: #170D11;
        padding: 8px 8px 7px;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        justify-content: flex-start;
        gap: 5px;
        position: relative;
        cursor: pointer;
        text-align: left;
        font: inherit;
        color: var(--af-text);
        text-decoration: none;
        transition: background-color 140ms ease, box-shadow 140ms ease;
    }
    .af-cal-tile.sunday,
    .af-cal-tile.saturday {
        background: #130A0D;
    }
    .af-cal-tile.is-outside {
        background: #0F080A;
        color: rgba(176, 152, 160, 0.32);
    }
    .af-cal-tile.is-outside .af-cal-day-num {
        color: rgba(176, 152, 160, 0.32) !important;
        font-weight: 500;
    }
    .af-cal-tile.is-outside:hover {
        background: #1B1014;
    }
    .af-cal-tile.is-outside:hover .af-cal-day-num {
        color: rgba(226, 210, 216, 0.72) !important;
    }
    .af-cal-tile:not(.is-outside):not(.today):hover {
        background: #211318;
    }
    .af-cal-tile-head {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 4px;
    }
    .af-cal-day-num {
        font-size: 0.78125rem;
        font-weight: 650;
        font-variant-numeric: tabular-nums;
        color: var(--af-text);
        line-height: 1;
    }
    .af-cal-today-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 6px;
        border-radius: 999px;
        background: rgba(243, 240, 236, 0.14);
        border: 1px solid rgba(243, 240, 236, 0.38);
        color: #F3F0EC;
        font-size: 0.75rem;
        font-weight: 800;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        line-height: 1.1;
        flex-shrink: 0;
    }
    .af-cal-tile.sunday:not(.is-outside) .af-cal-day-num { color: #F08A9B; }
    .af-cal-tile:focus-visible,
    .af-cal-arrow:focus-visible,
    .af-cal-agenda-item:focus-visible {
        outline: none;
        box-shadow: inset 0 0 0 2px #E5C7CF;
        z-index: 3;
    }

    /* High-visibility current-date spotlight */
    .af-cal-tile.today,
    .af-cal-tile.today.holiday-day,
    .af-cal-tile.today.has-event {
        background: radial-gradient(circle at 24% 18%, rgba(154, 52, 76, 0.58) 0%, rgba(74, 25, 38, 0.64) 55%, rgba(28, 12, 18, 0.96) 100%) !important;
        box-shadow: inset 0 0 0 1.5px rgba(243, 240, 236, 0.88), inset 0 1px 0 rgba(255, 255, 255, 0.25);
        z-index: 2;
    }
    .af-cal-tile.today:hover {
        box-shadow: inset 0 0 0 2px #FFFFFF;
    }
    .af-cal-tile.today .af-cal-day-num,
    .af-cal-tile.today.sunday .af-cal-day-num,
    .af-cal-tile.today.holiday-day .af-cal-day-num,
    .af-cal-tile.today.has-event .af-cal-day-num {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 24px;
        height: 24px;
        padding: 0 6px;
        border-radius: 999px;
        background: #F3F0EC;
        color: #180C10;
        font-weight: 800;
        font-size: 0.75rem;
        box-shadow: 0 2px 10px rgba(243, 240, 236, 0.32);
    }
    .af-cal-legend-dot.is-today {
        width: 10px;
        height: 10px;
        border-radius: 3px;
        background: rgba(138, 48, 69, 0.84);
        border: 1.5px solid #F3F0EC;
    }
    .af-cal-pills-stack {
        width: 100%;
        display: flex;
        flex-direction: column;
        gap: 3px;
        min-width: 0;
    }
    .af-cal-tile-pill {
        display: block;
        width: 100%;
        padding: 3px 6px;
        border-radius: 5px;
        font-size: 0.75rem;
        font-weight: 600;
        line-height: 1.25;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        border: 1px solid rgba(240, 113, 132, 0.26);
        border-left: 2.5px solid #F07184;
        background: rgba(240, 113, 132, 0.14);
        color: #FCD2DF;
    }
    .af-cal-tile-more {
        font-size: 0.75rem;
        font-weight: 700;
        color: var(--af-rose);
        padding-left: 3px;
    }
    .af-cal-dots {
        display: none;
        align-items: center;
        justify-content: center;
        gap: 3px;
        margin-top: 3px;
    }
    .af-cal-dot {
        width: 5.5px;
        height: 5.5px;
        border-radius: 50%;
        background: var(--af-danger);
        flex-shrink: 0;
    }

    .af-cal-legend {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-start;
        gap: 8px 14px;
        margin-top: 14px;
        padding-top: 12px;
        border-top: 1px solid var(--af-border);
    }
    .af-cal-legend-item {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.75rem;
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
        z-index: 1990; /* Under the confirmation box (2000) that asks before a delete. */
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
        font-size: 0.9375rem;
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
        font-size: 1.125rem;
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
        max-height: calc(var(--oc-usable-h, 100svh) * 0.62);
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
    .hcal-form-group[hidden] { display: none; }
    .hcal-form-hint { margin: 6px 0 0; font-size: 0.75rem; line-height: 1.45; color: var(--af-text-muted); }
    .hcal-form-label {
        display: block;
        font-size: 0.75rem;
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
        font-size: 0.8125rem;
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

    /* Below this the month would be too narrow to show names beside the list. */
    @media (max-width: 1359.98px) {
        .af-cal-content { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 767.98px) {
        .af-cal-filterbar { align-items: stretch; flex-direction: column; gap: 8px; }
        .af-cal-filter-pills { width: 100%; padding: 1px 1px 3px; }
        .af-cal-filter-pill { min-height: 44px; }
        .af-cal-board, .af-cal-agenda { padding: 13px 11px; border-radius: 14px; }
        .af-cal-weekday { font-size: 0.75rem; padding: 7px 0; }
        .af-cal-tile {
            min-height: 50px;
            height: 50px;
            padding: 4px 1px;
            align-items: center;
            justify-content: center;
            gap: 3px;
        }
        .af-cal-tile-head { justify-content: center; }
        .af-cal-today-pill { display: none; }
        .af-cal-day-num { font-size: 0.75rem; }
        .af-cal-tile.today .af-cal-day-num { min-width: 22px; height: 22px; font-size: 0.75rem; }
        .af-cal-pills-stack { display: none; }
        .af-cal-dots { display: flex; margin-top: 2px; }
        .af-cal-legend { justify-content: flex-start; gap: 8px 12px; }
    }
    @media (max-width: 420px) {
        .af-cal-month-title { font-size: 1.0625rem; }
        .af-cal-nav-row { gap: 7px; }
    }
</style>

@php
    $hcalStart = \Carbon\Carbon::create($calYear, $calMonth, 1);
    $hcalEnd = $hcalStart->copy()->endOfMonth();
    $hcalPrev = $hcalStart->copy()->subMonth();
    $hcalNext = $hcalStart->copy()->addMonth();
    $hcalStartDow = $hcalStart->dayOfWeek;
    $hcalPrevLast = $hcalStart->copy()->subDay();
    $hcalTotalCells = $hcalStartDow + $hcalEnd->day;
    $hcalTrailingDays = (7 - ($hcalTotalCells % 7)) % 7;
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
    $hcalCategoryFor = static function (array $item): string {
        $type = (string) ($item['type'] ?? '');
        $source = (string) ($item['source'] ?? '');
        if ($source === 'holiday' || in_array($type, ['national', 'local', 'school', 'no_class', 'holiday'], true)) {
            return 'holiday';
        }
        return $source === 'announcement' || $type === 'announcement' ? 'announcement' : 'school_event';
    };
    $hcalCategoryCounts = $hcalMonthItems->countBy($hcalCategoryFor);
    $hcalUpcomingPreview = collect($hcalUpcoming ?? [])->take(8);
@endphp

<div class="af-cal-shell">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 directory-page-header">
        <div>
            <h1 data-same-title class="saas-heading saas-heading-lg mb-1">School calendar</h1>
            <p class="saas-text-muted m-0">Holidays, school events and announcements. Select a day to see its details.</p>
        </div>

        <div class="d-flex gap-2 flex-wrap directory-page-actions">
            @unless($isAuditor)
                <form action="{{ route('admin.calendar.syncHolidays') }}" method="POST" data-af-confirm="Add the official Philippine and school holidays to the calendar?" data-af-confirm-title="Add official holidays" data-af-confirm-label="Add holidays" data-af-confirm-tone="primary" style="margin: 0;">
                    @csrf
                    <button type="submit" class="af-btn af-btn-ghost" title="Auto-populate official national and school holidays">
                        <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Add official holidays
                    </button>
                </form>
            @endunless
            @unless($isAuditor)
                <button type="button" class="af-btn af-btn-primary" onclick="openHcalModal()">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add date
                </button>
            @endunless
        </div>
    </div>

    <div class="af-cal-content">
    <section class="af-cal-board" aria-label="Monthly calendar">
        <div class="af-cal-nav-row">
            <div class="af-cal-month-title">{{ $hcalStart->format('F Y') }}</div>
            <div class="pg-step">
                <a href="?hcal_year={{ $hcalPrev->year }}&hcal_month={{ $hcalPrev->month }}" class="af-cal-arrow" title="Previous Month" aria-label="Previous Month"><i class="bi bi-chevron-left"></i></a>
                <a @unless($hcalIsCurrentMonth) href="?hcal_year={{ $hcalNow->year }}&hcal_month={{ $hcalNow->month }}" @endunless class="af-cal-nav-today ac-today" role="link" aria-disabled="{{ $hcalIsCurrentMonth ? 'true' : 'false' }}">Today</a>
                <a href="?hcal_year={{ $hcalNext->year }}&hcal_month={{ $hcalNext->month }}" class="af-cal-arrow" title="Next Month" aria-label="Next Month"><i class="bi bi-chevron-right"></i></a>
            </div>
        </div>

        <div class="af-cal-filterbar">
            <div class="af-cal-filter-copy">
                <span class="af-cal-filter-status" id="hcalFilterStatus" aria-live="polite">Showing all {{ $hcalMonthItemCount }} {{ \Illuminate\Support\Str::plural('item', $hcalMonthItemCount) }} this month.</span>
            </div>
            <div class="af-cal-filter-pills" role="group" aria-label="Filter calendar by item type">
                <button type="button" class="af-cal-filter-pill" data-hcal-filter="all" aria-pressed="true">
                    All <span class="af-cal-filter-count">{{ $hcalMonthItemCount }}</span>
                </button>
                <button type="button" class="af-cal-filter-pill" data-hcal-filter="holiday" aria-pressed="false">
                    Holidays <span class="af-cal-filter-count">{{ $hcalCategoryCounts->get('holiday', 0) }}</span>
                </button>
                <button type="button" class="af-cal-filter-pill" data-hcal-filter="school_event" aria-pressed="false">
                    School events <span class="af-cal-filter-count">{{ $hcalCategoryCounts->get('school_event', 0) }}</span>
                </button>
                <button type="button" class="af-cal-filter-pill" data-hcal-filter="announcement" aria-pressed="false">
                    Announcements <span class="af-cal-filter-count">{{ $hcalCategoryCounts->get('announcement', 0) }}</span>
                </button>
            </div>
        </div>

        <div class="af-cal-matrix-frame">
            <div class="af-cal-weekdays">
                @foreach(['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'] as $idx => $dayLbl)
                    <div class="af-cal-weekday {{ $idx === 0 ? 'is-sun' : ($idx === 6 ? 'is-sat' : '') }}">{{ $dayLbl }}</div>
                @endforeach
            </div>

            <div class="af-cal-grid" data-circle-rows>
                @for($i = $hcalStartDow - 1; $i >= 0; $i--)
                    @php $outDt = $hcalPrevLast->copy()->subDays($i); @endphp
                    <a href="?hcal_year={{ $outDt->year }}&hcal_month={{ $outDt->month }}"
                       class="af-cal-tile is-outside{{ $outDt->isSunday() ? ' sunday' : ($outDt->isSaturday() ? ' saturday' : '') }}"
                       aria-label="Go to {{ $outDt->format('F j, Y') }}"
                       tabindex="-1">
                        <span class="af-cal-tile-head">
                            <span class="af-cal-day-num">{{ $outDt->day }}</span>
                        </span>
                    </a>
                @endfor

                @for($d = 1; $d <= $hcalEnd->day; $d++)
                    @php
                        $dt = \Carbon\Carbon::create($calYear, $calMonth, $d);
                        $dateKey = $dt->format('Y-m-d');
                        $formattedDate = $dt->format('l, F j, Y');
                        $isToday = $hcalIsCurrentMonth && $d === $hcalToday;
                        $isSunday = $dt->dayOfWeek === 0;
                        $isSaturday = $dt->dayOfWeek === 6;
                        $dayEvents = $hcalEventsMap[$dateKey] ?? [];
                        $hasEvents = count($dayEvents) > 0;
                        $dayCategoryCounts = collect($dayEvents)->countBy($hcalCategoryFor);
                        $isHoliday = collect($dayEvents)->where('source', 'holiday')->isNotEmpty();
                        $primaryType = $hasEvents ? ($dayEvents[0]['type'] ?? 'national') : null;

                        $cls = '';
                        if ($isToday) $cls .= ' today';
                        if ($isSunday) $cls .= ' sunday';
                        if ($isSaturday) $cls .= ' saturday';
                        if ($hasEvents) $cls .= ' has-event has-type-' . $primaryType;
                        if ($isHoliday) $cls .= ' holiday-day';
                    @endphp
                    <button type="button" class="af-cal-tile{{ $cls }}" data-hcal-date="{{ $dateKey }}" data-hcal-category-counts='@json($dayCategoryCounts)' data-hcal-event-count="{{ count($dayEvents) }}" @if($isToday) aria-current="date" @endif onclick="openHcalDateDetails('{{ $dateKey }}', '{{ $formattedDate }}')" aria-label="{{ $formattedDate }}{{ $isToday ? ', today' : '' }}{{ $hasEvents ? ', ' . count($dayEvents) . ' scheduled ' . \Illuminate\Support\Str::plural('item', count($dayEvents)) : ', no scheduled events' }}" title="{{ $hasEvents ? collect($dayEvents)->map(fn ($event) => ($event['name'] ?? 'Event') . (filled($event['type_label'] ?? null) ? ' (' . $event['type_label'] . ')' : ''))->join(', ') : 'View or add events' }}">
                        <span class="af-cal-tile-head">
                            <span class="af-cal-day-num">{{ $d }}</span>
                            @if($isToday)
                                <span class="af-cal-today-pill">Today</span>
                            @endif
                        </span>
                        @if($hasEvents)
                            <span class="af-cal-pills-stack">
                                @foreach($dayEvents as $evt)
                                    <span class="af-cal-tile-pill t-{{ $evt['type'] ?? 'national' }} {{ preg_match('/\S{10,}/u', (string) ($evt['name'] ?? '')) ? 'is-one-line' : '' }}" data-hcal-item-category="{{ $hcalCategoryFor($evt) }}" @if($loop->iteration > 2) hidden @endif>{{ $evt['name'] ?? 'Event' }}</span>
                                @endforeach
                                <span class="af-cal-tile-more" data-hcal-more @if(count($dayEvents) <= 2) hidden @endif>{{ count($dayEvents) > 2 ? '+' . (count($dayEvents) - 2) . ' more' : '' }}</span>
                            </span>
                            <span class="af-cal-dots">
                                @foreach(collect($dayEvents)->unique('type') as $evt)
                                    <span class="af-cal-dot t-{{ $evt['type'] ?? 'national' }}" data-hcal-item-category="{{ $hcalCategoryFor($evt) }}" data-label="{{ collect($dayEvents)->where('type', $evt['type'] ?? null)->map(fn ($item) => $item['name'] ?? 'Event')->implode(', ') }}"></span>
                                @endforeach
                                @foreach($dayCategoryCounts->keys() as $dayCategory)
                                    <span class="af-cal-dot t-filter-{{ $dayCategory }}" data-hcal-filter-dot="{{ $dayCategory }}" hidden></span>
                                @endforeach
                            </span>
                        @endif
                    </button>
                @endfor

                @for($t = 1; $t <= $hcalTrailingDays; $t++)
                    @php $outDt = $hcalNext->copy()->day($t); @endphp
                    <a href="?hcal_year={{ $outDt->year }}&hcal_month={{ $outDt->month }}"
                       class="af-cal-tile is-outside{{ $outDt->isSunday() ? ' sunday' : ($outDt->isSaturday() ? ' saturday' : '') }}"
                       aria-label="Go to {{ $outDt->format('F j, Y') }}"
                       tabindex="-1">
                        <span class="af-cal-tile-head">
                            <span class="af-cal-day-num">{{ $t }}</span>
                        </span>
                    </a>
                @endfor
            </div>
        </div>

        <div class="af-cal-legend">
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot is-today"></span> Today</div>
            <div class="af-cal-legend-item"><span class="af-cal-dot"></span> Holiday or no classes</div>
            <div class="af-cal-legend-item"><span class="af-cal-dot t-school_event"></span> School event</div>
            <div class="af-cal-legend-item"><span class="af-cal-dot t-announcement"></span> Announcement</div>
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
                        $upcomingCategory = $hcalCategoryFor(['type' => $upcomingItem->type ?? '', 'source' => $upcomingItem->source ?? '']);
                        $daysDiff = (int) round($hcalNow->copy()->startOfDay()->diffInDays(\Carbon\Carbon::parse($upcomingDate->toDateString(), 'Asia/Manila'), false));
                        $relLabel = $daysDiff === 0 ? 'Today' : ($daysDiff === 1 ? 'Tomorrow' : ($daysDiff > 1 ? 'In ' . $daysDiff . 'd' : abs($daysDiff) . 'd ago'));
                    @endphp
                    <a class="af-cal-agenda-item t-{{ $upcomingItem->type ?? 'national' }}" data-hcal-agenda-category="{{ $upcomingCategory }}" href="{{ $upcomingUrl }}" title="View {{ $upcomingItem->name }} on {{ $upcomingDate->format('F j, Y') }}">
                        <span class="af-cal-agenda-date"><span class="af-cal-agenda-month">{{ $upcomingDate->format('M') }}</span><span class="af-cal-agenda-day">{{ $upcomingDate->format('j') }}</span></span>
                        <span class="af-cal-agenda-copy"><span class="af-cal-agenda-name">{{ $upcomingItem->name }}</span><span class="af-cal-agenda-type">{{ $upcomingItem->type_label }}</span></span>
                        <span class="af-cal-agenda-rel{{ $daysDiff === 0 ? ' is-today' : '' }}">{{ $relLabel }}</span>
                    </a>
                @endforeach
            </div>
            <div class="af-cal-agenda-empty af-cal-agenda-filter-empty" data-hcal-filter-empty hidden>No upcoming dates match this filter.</div>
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
                    <div id="hcalDetailsDateLabel" style="font-size: 0.75rem; color: var(--af-text-muted); margin-top: 2px;"></div>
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
        <form data-guard-unsaved id="hcalForm" method="POST" action="{{ route('admin.calendar.store') }}">
            @csrf
            <div id="hcalMethodField"></div>
            <div class="hcal-modal-body">
                <div class="hcal-form-group">
                    <label class="hcal-form-label" for="hcalName">Event Name *</label>
                    <input type="text" name="name" class="hcal-form-input" id="hcalName" required placeholder="e.g. Midterm Examinations / National Heroes Day">
                </div>
                <div class="hcal-form-group">
                    <label class="hcal-form-label" for="hcalDate" id="hcalDateLabel">First day *</label>
                    <input type="date" name="date" class="hcal-form-input" id="hcalDate" required>
                </div>
                <div class="hcal-form-group" id="hcalEndGroup">
                    <label class="hcal-form-label" for="hcalEndDate">Last day (for a break)</label>
                    <input type="date" name="end_date" class="hcal-form-input" id="hcalEndDate" aria-describedby="hcalEndHint">
                    <p class="hcal-form-hint" id="hcalEndHint">Leave empty for one day. No attendance is taken from the first day to the last day.</p>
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
    document.querySelectorAll('.af-cal-tile[data-hcal-date]').forEach(tile => {
        tile.classList.toggle('is-selected', tile.dataset.hcalDate === dateKey);
    });
    const body = document.getElementById('hcalDetailsBody');
    const events = window.hcalEventsMap[dateKey] || [];

    if (events.length === 0) {
        body.innerHTML = `
            <div style="text-align: center; padding: 28px 14px;">
                <div class="af-kpi-icon" style="width: 48px; height: 48px; margin: 0 auto 12px; font-size: 1.35rem;">
                    <i class="bi bi-calendar2-plus"></i>
                </div>
                <h4 style="font-size: 0.90625rem; font-weight: 700; color: var(--af-text); margin: 0 0 6px;">No Scheduled Events</h4>
                <p style="font-size: 0.78125rem; color: var(--af-text-muted); margin: 0 0 16px;">There are no holidays or announcements scheduled for this date.</p>
                ${hcalIsAuditor ? '' : `<button type="button" class="af-btn af-btn-primary" onclick="addEventForCurrentDate()"><i class="bi bi-plus-lg"></i> Add Event for this Date</button>`}
            </div>
        `;
    } else {
        let html = '<div style="display: flex; flex-direction: column; gap: 10px;">';
        events.forEach((evt, idx) => {
            const isHoliday = evt.source === 'holiday';
            const typeColorMap = {
                announcement: 'var(--oc-sky)',
                event: 'var(--oc-violet)',
                school_event: 'var(--oc-violet)'
            };
            const borderColor = typeColorMap[evt.type] || 'var(--oc-teal)';
            const csrfToken = document.querySelector('meta[name="csrf-token"]') ? document.querySelector('meta[name="csrf-token"]').content : '';
            const safeId = Number.parseInt(evt.id, 10);

            html += `
                <div class="hcal-details-item" data-type="${escapeHtml(evt.type)}" style="border-left: 3px solid ${borderColor};">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; gap: 8px;">
                        <span class="af-pill af-pill-muted" style="text-transform: uppercase; font-size: 0.75rem;">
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
                    <div style="font-size: 0.875rem; font-weight: 700; color: var(--af-text); margin-bottom: 4px;">${escapeHtml(evt.name)}</div>
                    ${evt.author ? `<div style="font-size: 0.75rem; color: var(--af-text-secondary); margin-bottom: 4px;"><i class="bi bi-person me-1"></i>Posted by <strong>${escapeHtml(evt.author)}</strong></div>` : ''}
                    ${evt.location ? `<div style="font-size: 0.75rem; color: var(--af-text-secondary); margin-bottom: 4px;"><i class="bi bi-geo-alt me-1"></i>${escapeHtml(evt.location)}</div>` : ''}
                    ${(isHoliday && !hcalIsAuditor && Number.isFinite(safeId) && evt.break_days > 1) ? `
                        <form action="/admin/calendar/${safeId}" method="POST" style="margin: 8px 0 0;" data-af-confirm="Remove all ${Number(evt.break_days)} days of this break? Attendance opens again on those days." data-af-confirm-title="Remove whole break" data-af-confirm-label="Remove break" data-af-confirm-tone="danger">
                            <input type="hidden" name="_token" value="${escapeHtml(csrfToken)}">
                            <input type="hidden" name="_method" value="DELETE">
                            <input type="hidden" name="entity_type" value="holiday">
                            <input type="hidden" name="whole_break" value="1">
                            <button type="submit" class="af-btn af-btn-ghost">Remove whole break (${Number(evt.break_days)} days)</button>
                        </form>
                    ` : ''}
                    ${evt.description ? `<div style="font-size: 0.78125rem; color: var(--af-text-soft); line-height: 1.5; margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--af-border);">${escapeHtml(evt.description)}</div>` : ''}
                </div>
            `;
        });
        html += '</div>';
        body.innerHTML = html;
    }

    const overlay = document.getElementById('hcalDetailsModalOverlay');
    window.Motion.grow(hcalTile(), overlay.querySelector('.hcal-modal'), () => overlay.classList.add('active'));
}

const hcalTile = () => document.querySelector(`.af-cal-tile[data-hcal-date="${selectedHcalDate}"]`);

// Shrinks back into its day, unless another dialog opens next.
function closeHcalDetailsModal(shrink = true) {
    const overlay = document.getElementById('hcalDetailsModalOverlay');
    if (!overlay?.classList.contains('active')) return;
    window.Motion.grow(shrink && overlay.querySelector('.hcal-modal'), hcalTile, () => overlay.classList.remove('active'));
}

function addEventForCurrentDate() {
    closeHcalDetailsModal(false);
    openHcalModal(selectedHcalDate);
}

function editFromDetails(id, name, desc, type, date) {
    closeHcalDetailsModal(false);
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

function applyHcalFilter(category) {
    const filterButtons = Array.from(document.querySelectorAll('[data-hcal-filter]'));
    const selectedButton = filterButtons.find(button => button.dataset.hcalFilter === category);
    if (!selectedButton) return;

    filterButtons.forEach(button => {
        const selected = button === selectedButton;
        button.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });

    document.querySelectorAll('.af-cal-tile[data-hcal-category-counts]').forEach(tile => {
        let counts = {};
        try { counts = JSON.parse(tile.dataset.hcalCategoryCounts || '{}'); } catch (_) {}
        const matchingCount = category === 'all'
            ? Number(tile.dataset.hcalEventCount || 0)
            : Number(counts[category] || 0);

        let shownNames = 0;
        tile.querySelectorAll('.af-cal-tile-pill[data-hcal-item-category]').forEach(pill => {
            const matches = category === 'all' || pill.dataset.hcalItemCategory === category;
            pill.hidden = !matches || shownNames >= 2;
            if (matches) shownNames += 1;
        });
        tile.querySelectorAll('.af-cal-dot[data-hcal-item-category]').forEach(dot => {
            dot.hidden = category !== 'all';
        });
        tile.querySelectorAll('.af-cal-dot[data-hcal-filter-dot]').forEach(dot => {
            dot.hidden = category === 'all' || dot.dataset.hcalFilterDot !== category;
        });

        const more = tile.querySelector('[data-hcal-more]');
        if (more) {
            const hiddenCount = Math.max(0, matchingCount - 2);
            more.hidden = hiddenCount === 0;
            more.textContent = `+${hiddenCount} more`;
        }
    });

    const agendaItems = Array.from(document.querySelectorAll('[data-hcal-agenda-category]'));
    let visibleAgendaItems = 0;
    agendaItems.forEach(item => {
        const visible = category === 'all' || item.dataset.hcalAgendaCategory === category;
        item.hidden = !visible;
        if (visible) visibleAgendaItems += 1;
    });
    const agendaEmpty = document.querySelector('[data-hcal-filter-empty]');
    if (agendaEmpty) agendaEmpty.hidden = visibleAgendaItems > 0;

    const status = document.getElementById('hcalFilterStatus');
    if (status) {
        const count = selectedButton.querySelector('.af-cal-filter-count')?.textContent.trim() || '0';
        const label = category === 'all' ? 'calendar item' : category === 'school_event' ? 'school event' : category;
        status.textContent = `Showing ${count} ${label}${count === '1' ? '' : 's'} in ${document.querySelector('.af-cal-month-title')?.textContent.trim() || 'this month'}.`;
    }
}

document.querySelectorAll('[data-hcal-filter]').forEach(button => {
    button.addEventListener('click', () => applyHcalFilter(button.dataset.hcalFilter));
});
applyHcalFilter('all');

// A break has a last day. A school event, or one day being edited, does not.
function syncHcalBreakFields() {
    const editing = document.getElementById('hcalMethodField').innerHTML !== '';
    const canRepeat = !editing && document.getElementById('hcalType').value !== 'school_event';
    const end = document.getElementById('hcalEndDate');
    document.getElementById('hcalEndGroup').hidden = !canRepeat;
    document.getElementById('hcalDateLabel').textContent = canRepeat ? 'First day *' : 'Date *';
    end.disabled = !canRepeat;
    end.min = document.getElementById('hcalDate').value;
}
document.getElementById('hcalType').addEventListener('change', syncHcalBreakFields);
document.getElementById('hcalDate').addEventListener('change', syncHcalBreakFields);

function openHcalModal(prefillDate = null) {
    document.getElementById('hcalModalTitle').textContent = 'Add Holiday / Event';
    document.getElementById('hcalForm').action = '{{ route("admin.calendar.store") }}';
    document.getElementById('hcalMethodField').innerHTML = '';
    document.getElementById('hcalName').value = '';
    document.getElementById('hcalDate').value = prefillDate || selectedHcalDate || '';
    document.getElementById('hcalType').value = 'national';
    document.getElementById('hcalEndDate').value = '';
    syncHcalBreakFields();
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
    document.getElementById('hcalEndDate').value = '';
    syncHcalBreakFields();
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
