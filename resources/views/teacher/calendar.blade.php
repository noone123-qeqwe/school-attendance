@extends('layouts.app')

@section('page-title', 'School Calendar')

@section('content')
<div id="schoolCalendarPage" class="holiday-dashboard">
<style>
    #schoolCalendarPage { padding-bottom: 18px; }
    .holiday-dashboard .glass-card {
        background: var(--tf-surface);
        border: 1px solid var(--tf-border);
        box-shadow: var(--tf-shadow-card);
        border-radius: 18px;
    }
    .holiday-dashboard .glass-card .adm-card-head {
        padding: 18px 22px;
        border-bottom: 1px solid var(--tf-border);
    }
    .holiday-dashboard .glass-card .adm-card-title {
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--tf-text);
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .holiday-dashboard .glass-card .adm-card-icon {
        background: var(--tf-brand-pill-bg);
        color: var(--tf-rose);
        border: 1px solid var(--tf-brand-pill-border);
        width: 36px;
        height: 36px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 10px;
        font-size: 1rem;
    }
    .holiday-dashboard .calendar-controls {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
        justify-content: flex-end;
    }
    .holiday-dashboard .calendar-header {
        font-weight: 700;
        color: var(--tf-text);
        min-width: 156px;
        text-align: center;
        font-size: 0.98rem;
    }
    .holiday-dashboard .adm-btn-ghost {
        background: var(--tf-surface-2);
        color: var(--tf-text-secondary);
        border: 1px solid var(--tf-border);
        border-radius: 10px;
        padding: 7px 12px;
        transition: background-color 160ms ease, color 160ms ease, border-color 160ms ease;
    }
    .holiday-dashboard .adm-btn-ghost:hover {
        background: var(--tf-hover);
        color: var(--tf-text);
        border-color: var(--tf-border-strong);
    }
    .holiday-dashboard .adm-btn-primary {
        background: var(--tf-cta-bg);
        color: var(--tf-cta-text);
        border: none;
        border-radius: 10px;
        padding: 8px 18px;
        font-weight: 700;
    }

    .fc { color: var(--tf-text); font-family: inherit; }
    .fc-theme-standard td, .fc-theme-standard th, .fc-theme-standard .fc-scrollgrid {
        border-color: var(--tf-border) !important;
    }
    .fc .fc-col-header-cell {
        background: var(--tf-surface-2) !important;
        padding: 12px 0;
        border: none !important;
    }
    .fc .fc-col-header-cell-cushion {
        color: var(--tf-rose);
        text-transform: uppercase;
        font-size: 0.75rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-decoration: none !important;
    }
    .fc .fc-daygrid-day-frame {
        border-radius: 12px !important;
        background: var(--tf-surface-2);
        border: 1px solid var(--tf-border) !important;
        margin: 3px !important;
        min-height: 88px !important;
        transition: border-color 160ms ease, background-color 160ms ease;
    }
    .fc .fc-daygrid-day-frame:hover {
        border-color: var(--tf-brand-pill-border) !important;
    }
    .fc .fc-daygrid-day-number {
        color: var(--tf-text);
        font-weight: 650;
        font-size: 0.92rem;
        padding: 7px 10px !important;
        text-decoration: none !important;
    }
    .fc .fc-day-sun .fc-daygrid-day-number { color: var(--tf-danger) !important; }
    .fc .fc-day-other .fc-daygrid-day-number { color: var(--tf-text-muted); opacity: 0.5; }
    .fc a { text-decoration: none !important; }
    .fc .fc-day-today .fc-daygrid-day-frame {
        background: linear-gradient(155deg, rgba(138, 48, 69, 0.64) 0%, rgba(78, 28, 40, 0.52) 58%, rgba(36, 14, 21, 0.92) 100%) !important;
        border: 2px solid #F3F0EC !important;
        box-shadow: 0 0 0 3px rgba(243, 240, 236, 0.18), 0 10px 22px rgba(78, 28, 40, 0.45) !important;
    }
    .fc .fc-day-today .fc-daygrid-day-number {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        min-width: 26px !important;
        height: 26px !important;
        padding: 0 7px !important;
        margin: 5px 6px !important;
        border-radius: 999px !important;
        background: #F3F0EC !important;
        color: #180C10 !important;
        font-weight: 800 !important;
        box-shadow: 0 2px 10px rgba(243, 240, 236, 0.34) !important;
    }
    .fc .fc-daygrid-event {
        border: none !important;
        border-radius: 8px !important;
        padding: 3px 7px;
        font-size: 0.76rem;
        font-weight: 650;
        color: #ffffff !important;
        margin: 2px 4px !important;
    }
    
    /* Force Saturday to display in case it is hidden by CSS */
    .fc-day-sat, th.fc-day-sat, td.fc-day-sat {
        display: table-cell !important;
    }
    .fc-scrollgrid th:last-child, .fc-scrollgrid td:last-child {
        display: table-cell !important;
    }
    .fc-scrollgrid th:nth-child(7), .fc-scrollgrid td:nth-child(7) {
        display: table-cell !important;
    }
    
    /* Ensure calendar table shows all 7 columns */
    .fc .fc-scrollgrid-sync-table { width: 100% !important; min-width: 100% !important; }
    .fc-col-header { display: table !important; width: 100% !important; }
    .fc-daygrid-body { width: 100% !important; }
    .fc-scrollgrid { width: 100% !important; }
    
    /* Mobile Responsive Enhancements */
    @media (max-width: 768px) {
        /* Mobile Page Layout */
        #schoolCalendarPage {
            padding-bottom: 0 !important;
        }
        
        .holiday-dashboard .glass-card {
            margin: 0 !important;
            border-radius: 0 !important;
            box-shadow: none !important;
        }
        
        /* Mobile Calendar Header (offset cleanly below sticky .tf-topbar) */
        .holiday-dashboard .glass-card .adm-card-head {
            position: sticky !important;
            top: calc(56px + var(--sat, env(safe-area-inset-top, 0px))) !important;
            z-index: 100 !important;
            flex-direction: row !important;
            gap: 10px !important;
            padding: 12px 16px !important;
            align-items: center !important;
            background: var(--tf-surface) !important;
            backdrop-filter: blur(10px) !important;
            border-bottom: 1px solid var(--tf-border) !important;
        }
        
        .holiday-dashboard .glass-card .adm-card-title {
            display: none !important; /* Hide title to save space */
        }
        
        /* Month Navigation */
        .holiday-dashboard .calendar-controls {
            width: 100% !important;
            justify-content: space-between !important;
            gap: 10px !important;
            flex-wrap: nowrap !important;
        }
        
        .holiday-dashboard .calendar-controls button {
            min-width: 44px !important;
            height: 44px !important;
            padding: 0 !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            background: var(--tf-surface-2) !important;
            border: 1px solid var(--tf-border) !important;
            border-radius: 12px !important;
            font-size: 1.1rem !important;
            flex-shrink: 0 !important;
            transition: background-color 150ms ease, border-color 150ms ease !important;
        }
        
        .holiday-dashboard .calendar-controls button:active {
            transform: scale(0.95) !important;
        }
        
        .holiday-dashboard .calendar-header {
            flex: 1 !important;
            min-width: auto !important;
            font-size: 1.15rem !important;
            font-weight: 800 !important;
            letter-spacing: 0.3px !important;
        }
        
        .holiday-dashboard .adm-btn-primary {
            min-width: 80px !important;
            height: 44px !important;
            padding: 0 18px !important;
            font-size: 0.92rem !important;
            border-radius: 12px !important;
        }
        
        /* Inline Legend on Mobile */
        .holiday-dashboard .glass-card > div[style*="padding"]:first-of-type {
            position: static !important;
            padding: 8px 12px !important;
        }
        
        .legend-container {
            margin-top: 0 !important;
            padding: 10px 14px !important;
            gap: 10px !important;
            background: var(--tf-surface-2) !important;
            border: 1px solid var(--tf-border) !important;
            border-radius: 12px !important;
        }
        
        .legend-item {
            font-size: 0.75rem !important;
            gap: 8px !important;
        }
        
        .legend-dot {
            width: 10px !important;
            height: 10px !important;
        }
        
        /* Calendar Container */
        .holiday-dashboard .glass-card > div:last-child {
            padding: 8px !important;
        }
        
        #calendar {
            min-width: 0 !important;
            width: 100% !important;
            min-height: auto !important;
        }
        
        /* FullCalendar Mobile Optimizations */
        .fc {
            font-size: 0.75rem !important;
            background: var(--tf-surface) !important;
            border-radius: 12px !important;
            overflow: hidden !important;
            border: 1px solid var(--tf-border) !important;
        }
        
        /* Force calendar to fit width */
        .fc-scrollgrid,
        .fc-scrollgrid-sync-table {
            width: 100% !important;
            min-width: 0 !important;
        }
        
        .fc table {
            width: 100% !important;
            table-layout: fixed !important;
        }
        
        /* Day headers */
        .fc .fc-col-header-cell {
            padding: 10px 4px !important;
            background: var(--tf-surface-2) !important;
            border-bottom: 1px solid var(--tf-border) !important;
            border-right: none !important;
        }

        .fc .fc-col-header-cell-cushion {
            font-size: 0.75rem !important;
            font-weight: 800 !important;
            letter-spacing: 0.08em !important;
            color: var(--tf-rose) !important;
        }

        /* Day cells - Larger touch targets */
        .fc .fc-daygrid-day {
            min-height: 76px !important;
            border-right: 1px solid var(--tf-border) !important;
            border-bottom: 1px solid var(--tf-border) !important;
        }

        .fc .fc-daygrid-day-frame {
            min-height: 76px !important;
            padding: 4px !important;
        }

        .fc .fc-daygrid-day-number {
            font-size: 0.92rem !important;
            font-weight: 700 !important;
            padding: 6px 8px !important;
            text-align: center !important;
        }

        /* Other month days */
        .fc .fc-day-other {
            opacity: 0.35 !important;
            background: var(--tf-bg) !important;
        }

        /* Today cell - Dark Oxblood Rose */
        .fc .fc-day-today {
            background: var(--tf-brand-pill-bg) !important;
            box-shadow: inset 0 0 0 1.5px var(--tf-rose) !important;
        }

        .fc .fc-day-today .fc-daygrid-day-number {
            color: var(--tf-text) !important;
            font-weight: 800 !important;
            background: var(--tf-brand) !important;
            border-radius: 8px !important;
            padding: 4px 10px !important;
        }

        /* Events - Better visibility */
        .fc .fc-daygrid-event {
            font-size: 0.75rem !important;
            padding: 3px 6px !important;
            margin: 2px !important;
            border-radius: 6px !important;
            min-height: 20px !important;
            transition: transform 0.15s ease !important;
        }

        .fc .fc-daygrid-event:active {
            transform: scale(0.98) !important;
        }

        .fc .fc-daygrid-event .fc-event-title {
            white-space: nowrap !important;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
        }

        /* Better touch targets */
        .fc .fc-daygrid-day-top {
            padding: 2px !important;
            min-height: 32px !important;
            justify-content: center !important;
        }

        .fc .fc-daygrid-day-events {
            margin-top: 2px !important;
            min-height: 36px !important;
        }

        /* More events indicator */
        .fc .fc-daygrid-more-link {
            font-size: 0.75rem !important;
            font-weight: 700 !important;
            color: var(--tf-rose) !important;
            background: var(--tf-brand-pill-bg) !important;
            padding: 2px 6px !important;
            border-radius: 4px !important;
            margin: 2px !important;
        }

        /* Event Modal - Scoped Bottom Sheet */
        #eventDetailModal .modal-dialog-centered {
            margin: 0 !important;
            max-width: 100% !important;
            height: var(--oc-usable-h, 100svh) !important;
            display: flex !important;
            align-items: flex-end !important;
        }

        #eventDetailModal .event-modal-content {
            border-radius: 24px 24px 0 0 !important;
            margin: 0 !important;
            width: 100% !important;
            max-height: calc(var(--oc-usable-h, 100svh) * 0.8) !important;
            padding-bottom: var(--sab, env(safe-area-inset-bottom, 0px));
        }

        #eventDetailModal .event-modal-header {
            padding: 24px 24px 16px !important;
            border-radius: 24px 24px 0 0 !important;
            position: relative !important;
        }

        #eventDetailModal .event-modal-header::before {
            content: '';
            position: absolute;
            top: 10px;
            left: 50%;
            transform: translateX(-50%);
            width: 48px;
            height: 5px;
            background: var(--tf-border-strong);
            border-radius: 3px;
        }

        #eventDetailModal .event-modal-header .modal-title {
            font-size: 1.15rem !important;
            margin-top: 12px !important;
            line-height: 1.3 !important;
        }

        #eventDetailModal .event-modal-body {
            padding: 20px 24px 32px !important;
            max-height: calc(var(--oc-usable-h, 100svh) * 0.8 - 100px) !important;
            overflow-y: auto !important;
            -webkit-overflow-scrolling: touch !important;
        }

        #eventDetailModal .event-detail-item {
            margin-bottom: 18px !important;
            padding-bottom: 18px !important;
        }

        #eventDetailModal .event-detail-label {
            font-size: 0.75rem !important;
            margin-bottom: 6px !important;
        }

        #eventDetailModal .event-detail-value {
            font-size: 0.96rem !important;
        }

        /* Tap highlighting */
        .fc .fc-daygrid-day {
            -webkit-tap-highlight-color: rgba(216, 190, 196, 0.14);
            cursor: pointer;
        }

        /* Swipe hint positioned cleanly above .tf-bottom-nav */
        .swipe-hint {
            position: fixed;
            bottom: calc(92px + var(--sab, env(safe-area-inset-bottom, 0px)));
            left: 50%;
            transform: translateX(-50%);
            background: var(--tf-surface-2);
            border: 1px solid var(--tf-border-strong);
            color: var(--tf-text);
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            z-index: 1045;
            pointer-events: none;
            opacity: 0;
            transition: opacity 0.25s;
            backdrop-filter: blur(10px);
        }

        .swipe-hint.show {
            opacity: 1;
        }
    }

    /* Legend */
    .legend-container {
        display: flex;
        flex-wrap: wrap;
        gap: 20px;
        margin-top: 20px;
        padding: 14px 20px;
        background: var(--tf-surface-2);
        border: 1px solid var(--tf-border);
        border-radius: 14px;
    }
    .legend-item {
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--tf-text-secondary);
        letter-spacing: 0.5px;
        text-transform: uppercase;
    }
    .legend-dot {
        width: 10px;
        height: 10px;
        border-radius: 50%;
        box-shadow: 0 2px 8px rgba(0,0,0,0.3);
    }
    
    /* Inputs and Chips for Modals */
    .holiday-dashboard .adm-input {
        background: var(--tf-input-bg);
        border: 1px solid var(--tf-border);
        color: var(--tf-text);
        border-radius: 10px;
        padding: 10px 14px;
        width: 100%;
        transition: border-color 150ms ease, box-shadow 150ms ease;
    }
    .holiday-dashboard .adm-input:focus {
        outline: none;
        border-color: var(--tf-rose);
        box-shadow: 0 0 0 3px var(--tf-brand-pill-bg);
    }
    .holiday-dashboard .form-label {
        color: var(--tf-text-secondary);
        font-size: 0.8rem;
        font-weight: 600;
        margin-bottom: 8px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }
    
    .invitee-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 12px;
    }
    .chip {
        background: var(--tf-brand-pill-bg);
        border: 1px solid var(--tf-brand-pill-border);
        padding: 6px 14px;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 600;
        display: flex;
        align-items: center;
        gap: 8px;
        color: var(--tf-rose);
    }
    .chip button {
        background: none;
        border: none;
        color: var(--tf-rose);
        padding: 0;
        display: flex;
        align-items: center;
        cursor: pointer;
        opacity: 0.7;
    }
    .chip button:hover {
        opacity: 1;
    }
    
    .search-results {
        background: var(--tf-surface);
        border: 1px solid var(--tf-border-strong);
        border-radius: 12px;
        margin-top: 4px;
        max-height: 200px;
        overflow-y: auto;
        position: absolute;
        width: 100%;
        z-index: 10;
        display: none;
        box-shadow: var(--tf-shadow-modal);
    }
    .search-result-item {
        padding: 12px 16px;
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 12px;
        border-bottom: 1px solid var(--tf-border);
    }
    .search-result-item:last-child {
        border-bottom: none;
    }
    .search-result-item:hover {
        background: var(--tf-hover);
    }

    /* Event Details Modal */
    .event-modal-content {
        background: var(--tf-surface);
        border: 1px solid var(--tf-border-strong);
        box-shadow: var(--tf-shadow-modal);
        border-radius: 18px;
        color: var(--tf-text);
    }
    .event-modal-header {
        border-bottom: 1px solid var(--tf-border);
        padding: 18px 22px;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .event-modal-header .modal-title {
        font-size: 1.1rem;
        font-weight: 700;
        color: var(--tf-text);
        margin: 0;
    }
    .event-modal-body {
        padding: 20px 22px;
    }
    .event-detail-item {
        margin-bottom: 16px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--tf-border);
    }
    .event-detail-item:last-child {
        margin-bottom: 0;
        padding-bottom: 0;
        border-bottom: none;
    }
    .event-detail-label {
        font-size: 0.75rem;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        font-weight: 600;
        color: var(--tf-text-muted);
        margin-bottom: 6px;
    }
    .event-detail-value {
        font-size: 0.95rem;
        color: var(--tf-text);
        display: flex;
        align-items: center;
        gap: 10px;
        font-weight: 500;
    }
    .event-type-badge {
        display: inline-flex;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #FFFFFF !important;
    }
</style>

<div class="row g-3">
    <!-- Calendar -->
    <div class="col-12">
        <div class="adm-card glass-card">
            <div class="adm-card-head">
                <h1 class="adm-card-title" style="margin: 0;">
                    <div class="adm-card-icon">
                        <i class="bi bi-calendar3" aria-hidden="true"></i>
                    </div>
                    School Calendar
                </h1>
                <div class="calendar-controls">
                    <button type="button" id="calPrevMonthBtn" class="adm-btn adm-btn-ghost" aria-label="Previous month" title="Previous month" style="padding: 6px 10px;">
                        <i class="bi bi-chevron-left" aria-hidden="true"></i>
                    </button>
                    <span id="currentMonth" class="calendar-header">
                        {{ \Carbon\Carbon::create($year, $month)->format('F Y') }}
                    </span>
                    <button type="button" id="calNextMonthBtn" class="adm-btn adm-btn-ghost" aria-label="Next month" title="Next month" style="padding: 6px 10px;">
                        <i class="bi bi-chevron-right" aria-hidden="true"></i>
                    </button>
                    <button type="button" id="calTodayBtn" class="adm-btn adm-btn-ghost" style="margin-left: 10px; margin-right: 10px;">
                        Today
                    </button>
                </div>
            </div>
            
            <div style="padding: 0 20px;">
                <div class="legend-container">
                    <div class="legend-item"><div class="legend-dot" style="background: #6CB6E8;"></div> Class</div>
                    <div class="legend-item"><div class="legend-dot" style="background: #D8BEC4;"></div> Exam</div>
                    <div class="legend-item"><div class="legend-dot" style="background: #B794E6;"></div> School Event</div>
                    <div class="legend-item"><div class="legend-dot" style="background: #45C997;"></div> Holiday</div>
                </div>
            </div>
            
            <div style="padding: 20px; overflow-x: auto;">
                <div id="calendar" style="min-height: 540px; width: 100%;"></div>
            </div>
        </div>
    </div>
</div>

<!-- Event Detail Modal -->
<div class="modal fade" id="eventDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content event-modal-content w-100">
            <div class="event-modal-header">
                <h5 class="modal-title" style="margin: 0; font-weight: 700;" id="eventTitle">Event Title</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="event-modal-body">
                <div class="event-detail-item">
                    <div class="event-detail-label">Event Type</div>
                    <div class="event-detail-value">
                        <span id="eventTypeBadge" class="event-type-badge">Type</span>
                    </div>
                </div>
                <div class="event-detail-item">
                    <div class="event-detail-label">Date & Time</div>
                    <div class="event-detail-value">
                        <i class="bi bi-clock" style="color: #94a3b8;"></i>
                        <span id="eventTime">Date</span>
                    </div>
                </div>
                <div class="event-detail-item" id="eventLocationContainer">
                    <div class="event-detail-label">Location</div>
                    <div class="event-detail-value">
                        <i class="bi bi-geo-alt" style="color: #94a3b8;"></i>
                        <span id="eventLocation">Location</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script @cspNonce src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.21/index.global.min.js" integrity="sha384-WDvnzcla8X1CQM97EnYyl4OoTCvmMFp5lBiVNO3IjVdvLMOUjwt+iuYb/Mru5A9v" crossorigin="anonymous"></script>
<script @cspNonce>
let calendar;
let currentYear = {{ $year }};
let currentMonth = {{ $month }};

document.addEventListener('DOMContentLoaded', function() {
    const calendarEl = document.getElementById('calendar');
    
    calendar = new FullCalendar.Calendar(calendarEl, {
        initialView: 'dayGridMonth',
        initialDate: new Date(currentYear, currentMonth - 1, 1),
        headerToolbar: false,
        height: 'auto',
        firstDay: 0,
        weekends: true,
        hiddenDays: [],
        dayHeaders: true,
        dayHeaderFormat: { weekday: 'short' },
        showNonCurrentDates: true,
        fixedWeekCount: false,
        events: function(fetchInfo, successCallback, failureCallback) {
            fetch(`{{ route('teacher.calendar.data') }}?start=${fetchInfo.startStr}&end=${fetchInfo.endStr}`)
                .then(response => response.json())
                .then(data => {
                    const events = data.map(event => ({
                        id: event.id,
                        title: event.title,
                        start: event.start,
                        end: event.end,
                        backgroundColor: event.color,
                        borderColor: event.color,
                        extendedProps: {
                            type: event.type,
                            location: event.location,
                            status: event.status
                        }
                    }));
                    successCallback(events);
                })
                .catch(error => {
                    console.error('Error fetching calendar data:', error);
                    failureCallback(error);
                });
        },
        eventClick: function(info) {
            const props = info.event.extendedProps;
            
            document.getElementById('eventTitle').textContent = info.event.title;
            
            const badge = document.getElementById('eventTypeBadge');
            badge.textContent = props.type.replace('_', ' ');
            badge.style.backgroundColor = info.event.backgroundColor;
            
            const start = info.event.start;
            const end = info.event.end;
            
            let timeStr = start.toLocaleDateString('en-US', { weekday: 'long', month: 'short', day: 'numeric' });
            if (props.type !== 'holiday' && !info.event.allDay) {
                timeStr += ` \u2022 ${start.toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'})}`;
                if (end) {
                    timeStr += ` - ${end.toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'})}`;
                }
            }
            document.getElementById('eventTime').textContent = timeStr;
            
            if (props.location) {
                document.getElementById('eventLocation').textContent = props.location;
                document.getElementById('eventLocationContainer').style.display = 'block';
            } else {
                document.getElementById('eventLocationContainer').style.display = 'none';
            }
            
            bootstrap.Modal.getOrCreateInstance(document.getElementById('eventDetailModal')).show();
        },
        dayCellClassNames: function(arg) {
            const today = new Date();
            if (arg.date.toDateString() === today.toDateString()) {
                return ['fc-day-today'];
            }
            return [];
        }
    });
    
    calendar.render();

    document.getElementById('calPrevMonthBtn')?.addEventListener('click', previousMonth);
    document.getElementById('calNextMonthBtn')?.addEventListener('click', nextMonth);
    document.getElementById('calTodayBtn')?.addEventListener('click', goToToday);
    
    // Mobile touch enhancements
    if (window.innerWidth <= 768) {
        // Swipe gesture support for month navigation (improved)
        let touchStartX = 0;
        let touchStartY = 0;
        let touchEndX = 0;
        let touchEndY = 0;
        const calendarEl = document.getElementById('calendar');
        
        calendarEl.addEventListener('touchstart', (e) => {
            touchStartX = e.changedTouches[0].screenX;
            touchStartY = e.changedTouches[0].screenY;
        }, { passive: true });
        
        calendarEl.addEventListener('touchend', (e) => {
            touchEndX = e.changedTouches[0].screenX;
            touchEndY = e.changedTouches[0].screenY;
            handleSwipeGesture();
        }, { passive: true });
        
        function handleSwipeGesture() {
            const swipeThreshold = 80;
            const diffX = touchStartX - touchEndX;
            const diffY = Math.abs(touchStartY - touchEndY);
            
            // Only trigger if horizontal swipe is more dominant than vertical
            if (Math.abs(diffX) > swipeThreshold && diffY < swipeThreshold) {
                if (diffX > 0) {
                    // Swiped left - next month
                    nextMonth();
                    showSwipeHint('→ Next Month');
                } else {
                    // Swiped right - previous month
                    previousMonth();
                    showSwipeHint('← Previous Month');
                }
            }
        }
        
        // Show swipe hint temporarily
        function showSwipeHint(text) {
            let hint = document.querySelector('.swipe-hint');
            if (!hint) {
                hint = document.createElement('div');
                hint.className = 'swipe-hint';
                document.body.appendChild(hint);
            }
            hint.textContent = text;
            hint.classList.add('show');
            
            setTimeout(() => {
                hint.classList.remove('show');
            }, 800);
        }
        
        // Add haptic feedback for interactions (if supported)
        if ('vibrate' in navigator) {
            // Wrap event handlers to add haptic feedback
            const originalEventClick = calendar.getOption('eventClick');
            calendar.setOption('eventClick', function(info) {
                navigator.vibrate(10);
                if (originalEventClick) originalEventClick(info);
            });
        }
    }
});

function previousMonth() {
    currentMonth--;
    if (currentMonth < 1) {
        currentMonth = 12;
        currentYear--;
    }
    updateCalendar();
}

function nextMonth() {
    currentMonth++;
    if (currentMonth > 12) {
        currentMonth = 1;
        currentYear++;
    }
    updateCalendar();
}

function goToToday() {
    const today = new Date();
    currentYear = today.getFullYear();
    currentMonth = today.getMonth() + 1;
    updateCalendar();
}

function updateCalendar() {
    const monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December'];
    
    document.getElementById('currentMonth').textContent = `${monthNames[currentMonth - 1]} ${currentYear}`;
    
    calendar.gotoDate(new Date(currentYear, currentMonth - 1, 1));
    calendar.refetchEvents();
    
    const url = new URL(window.location);
    url.searchParams.set('year', currentYear);
    url.searchParams.set('month', currentMonth);
    window.history.pushState({}, '', url);
}


</script>
</div>
@endsection
