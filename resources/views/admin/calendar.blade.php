@extends('layouts.app')

@section('page-title', 'Calendar & Events')

@section('content')
<div id="holidayCalendarPage" class="af-stack">
<style>
    .af-cal-shell {
        display: flex;
        flex-direction: column;
        gap: 14px;
        width: 100%;
        max-width: 980px;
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
    }
    .af-cal-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .af-cal-board {
        background: var(--af-surface-card);
        border: 1px solid var(--af-border);
        border-radius: 16px;
        padding: 20px 22px;
        box-shadow: var(--af-shadow-card);
    }
    .af-cal-nav-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 16px;
    }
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
        font-size: 18px;
        font-weight: 700;
        letter-spacing: -0.02em;
        color: var(--af-text);
    }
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
        min-height: 76px;
        border-radius: 12px;
        border: 1px solid var(--af-border);
        background: var(--af-surface-2);
        padding: 8px;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        justify-content: space-between;
        position: relative;
        cursor: pointer;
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
    .af-cal-day-num {
        font-size: 13px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: var(--af-text);
        line-height: 1;
    }
    .af-cal-tile.sunday .af-cal-day-num { color: var(--af-danger); }
    .af-cal-tile.today {
        background: var(--af-brand-pill-bg);
        border: 1.5px solid var(--af-rose);
        box-shadow: 0 0 0 2px rgba(229, 152, 168, 0.14);
    }
    .af-cal-tile.today .af-cal-day-num {
        color: var(--af-rose-bright);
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

    @media (max-width: 767.98px) {
        .af-cal-board { padding: 14px 12px; }
        .af-cal-grid { gap: 5px; }
        .af-cal-tile {
            min-height: 54px;
            padding: 6px 4px;
            align-items: center;
            justify-content: center;
        }
        .af-cal-tile-pill { display: none; }
    }
</style>

@php
    $hcalStart = \Carbon\Carbon::create($calYear, $calMonth, 1);
    $hcalEnd = $hcalStart->copy()->endOfMonth();
    $hcalPrev = $hcalStart->copy()->subMonth();
    $hcalNext = $hcalStart->copy()->addMonth();
    $hcalStartDow = $hcalStart->dayOfWeek;
    $hcalIsCurrentMonth = (now()->year == $calYear && now()->month == $calMonth);
    $hcalToday = now()->day;
    $isAuditor = (auth()->user()?->admin_sub_role ?? '') === 'auditor';
@endphp

<div class="af-cal-shell">
    <div class="af-cal-topbar">
        <div>
            <h1 class="af-cal-heading">
                <i class="bi bi-calendar3" aria-hidden="true"></i>
                Holiday &amp; Events Calendar
            </h1>
            <p class="af-cal-sub">Manage academic holidays, declarations, campus events, and schedules.</p>
        </div>

        <div class="af-cal-actions">
            @unless($isAuditor)
                <form action="{{ route('admin.calendar.syncHolidays') }}" method="POST" data-af-confirm="Auto-populate official Philippine and school holidays into the calendar?" data-af-confirm-title="Sync holidays" data-af-confirm-label="Sync holidays" data-af-confirm-tone="primary" style="margin: 0;">
                    @csrf
                    <button type="submit" class="af-btn af-btn-ghost" title="Auto-populate official national and school holidays">
                        <i class="bi bi-magic" aria-hidden="true"></i> Auto-Populate Holidays
                    </button>
                </form>
            @endunless
            <a href="?hcal_year={{ now()->year }}&hcal_month={{ now()->month }}" class="af-btn af-btn-ghost">
                Today
            </a>
            @unless($isAuditor)
                <button type="button" class="af-btn af-btn-primary" onclick="openHcalModal()">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add Holiday / Event
                </button>
            @endunless
        </div>
    </div>

    <div class="af-cal-board">
        <div class="af-cal-nav-row">
            <a href="?hcal_year={{ $hcalPrev->year }}&hcal_month={{ $hcalPrev->month }}" class="af-cal-arrow" title="Previous Month" aria-label="Previous Month">
                <i class="bi bi-chevron-left"></i>
            </a>
            <div class="af-cal-month-title">{{ $hcalStart->format('F Y') }}</div>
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
                <div class="af-cal-tile{{ $cls }}" onclick="openHcalDateDetails('{{ $dateKey }}', '{{ $formattedDate }}')" title="{{ $hasEvents ? collect($dayEvents)->pluck('name')->join(', ') : 'Click to view or add events' }}">
                    <div class="af-cal-day-num">{{ $d }}</div>
                    @if($hasEvents)
                        <div class="af-cal-tile-pill">{{ $dayEvents[0]['name'] ?? 'Event' }}</div>
                        <div class="af-cal-dots">
                            @foreach(collect($dayEvents)->unique('type')->take(3) as $evt)
                                <span class="af-cal-dot t-{{ $evt['type'] ?? 'national' }}"></span>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endfor
        </div>

        <div class="af-cal-legend">
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-danger);"></span> National</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-amber);"></span> Local</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-rose);"></span> School</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:#818CF8;"></span> No Class</div>
            <div class="af-cal-legend-item"><span class="af-cal-legend-dot" style="background:var(--af-sky);"></span> Announcement</div>
        </div>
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
                national: '#F43F5E',
                local: '#F59E0B',
                school: '#E598A8',
                no_class: '#818CF8',
                announcement: '#38BDF8',
                event: '#34D399',
                school_event: '#34D399'
            };
            const borderColor = typeColorMap[evt.type] || '#E598A8';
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
