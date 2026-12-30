@extends('layouts.app')

@section('title', 'Audit log')

@section('content')
@php
    $text = fn (string $key) => is_string(request($key)) ? trim(request($key)) : '';
    $action = $text('action') === 'auth' ? 'login' : $text('action');
    $filters = ['search' => $text('search'), 'role' => $text('role'), 'date_preset' => $text('date_preset'), 'date' => $text('date'), 'log_name' => $text('log_name')];
    $isFiltered = array_filter($filters) !== [];
    $tabs = ['' => 'Everything', 'login' => 'Sign-ins', 'created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted'];
    $roles = ['admin' => 'Admins', 'teacher' => 'Teachers', 'student' => 'Students', 'parent' => 'Parents'];
    $words = new \App\Support\ActivityLabel($logs->getCollection());
    $presets = ['today' => 'Today', 'yesterday' => 'Yesterday', '7days' => 'Last 7 days', '30days' => 'Last 30 days'];
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg mb-1">Audit log</h1>
        <p class="saas-text-muted m-0">Who did what, and when. {{ number_format($totalLogsCount) }} entries, {{ number_format($todayLogsCount) }} today.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap directory-page-actions">
        <a href="{{ route('admin.activity.log.export', request()->query()) }}" download class="btn btn-secondary"><i class="bi bi-download" aria-hidden="true"></i> Download CSV</a>
    </div>
</div>

<nav class="admin-view-tabs directory-status-tabs" aria-label="Kind of activity">
    @foreach($tabs as $key => $label)
        <a href="{{ route('admin.activity.log', array_filter($filters + ['action' => $key])) }}" @if($action === (string) $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>

<div class="saas-card">
    <div class="saas-card-header">
        <form method="GET" action="{{ route('admin.activity.log') }}" class="ac-filters" data-compact-filters role="search">
            @if($action !== '')<input type="hidden" name="action" value="{{ $action }}">@endif
            @if($filters['log_name'] !== '')<input type="hidden" name="log_name" value="{{ $filters['log_name'] }}">@endif
            <div class="is-search">
                <label class="saas-label" for="auditSearch">Search</label>
                <input type="search" id="auditSearch" name="search" class="saas-input" maxlength="100" placeholder="Person, email or activity" value="{{ $filters['search'] }}">
            </div>
            <div class="is-pick">
                <label class="saas-label" for="auditRole">Done by</label>
                <select id="auditRole" name="role" class="saas-input saas-select">
                    <option value="">Anyone</option>
                    @foreach($roles as $value => $label)<option value="{{ $value }}" @selected(rtrim($filters['role'], 's') === $value)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="is-pick">
                <label class="saas-label" for="auditPreset">When</label>
                <select id="auditPreset" name="date_preset" class="saas-input saas-select">
                    <option value="">Any time</option>
                    @foreach($presets as $value => $label)<option value="{{ $value }}" @selected($filters['date_preset'] === $value && $filters['date'] === '')>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="is-pick">
                <label class="saas-label" for="auditDate">Or one day</label>
                <input type="date" id="auditDate" name="date" class="saas-input" value="{{ $filters['date'] }}">
            </div>
            <button type="submit" class="saas-btn saas-btn-primary">Filter</button>
            @if($isFiltered)<a href="{{ route('admin.activity.log', array_filter(['action' => $action])) }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
    </div>

    @if($logs->isEmpty())
        <div class="ac-empty">
            <i class="bi bi-journal-text" aria-hidden="true"></i>
            <strong>No entries found</strong>
            <p>Try another word, person or date.</p>
            <a href="{{ route('admin.activity.log') }}" class="saas-btn saas-btn-secondary">Show everything</a>
        </div>
    @else
    <div class="saas-table-container ac-flush">
        <table class="saas-table ac-table pg-log">
            <thead><tr><th>Activity</th><th>Done by</th><th>Time</th><th class="is-actions">Details</th></tr></thead>
            @foreach($logs->getCollection()->groupBy(fn ($log) => $log->created_at->format('Y-m-d')) as $entries)
            @php $day = $entries->first()->created_at; @endphp
            <tbody>
                <tr class="pg-day"><th colspan="4" scope="rowgroup">{{ $day->isToday() ? 'Today, ' : ($day->isYesterday() ? 'Yesterday, ' : $day->format('l, ')) }}{{ $day->format('F j, Y') }}</th></tr>
                @foreach($entries as $log)
                @php
                    $label = $words->for($log);
                    $word = strtolower($log->description . ' ' . $label . ' ' . $log->event);
                    [$icon, $tone] = match (true) {
                        (bool) preg_match('/delet|remov|discard|revok|reject|deactivat/', $word) => ['bi-trash3', 'is-danger'],
                        (bool) preg_match('/login|logged|sign|auth|password|face/', $word) => ['bi-shield-lock', 'is-sky'],
                        (bool) preg_match('/updat|edit|chang|sav/', $word) => ['bi-pencil', 'is-amber'],
                        (bool) preg_match('/creat|regist|add|upload|publish|approv|import/', $word) => ['bi-plus-lg', 'is-emerald'],
                        default => ['bi-activity', ''],
                    };
                    $ip = $log->properties['ip'] ?? null;
                    $ip = is_string($ip) && $ip !== '' ? $ip : null;
                    $who = $log->causer?->name ?? 'System';
                    $thing = $words->about($log);
                    $classDay = $words::classDay($log);
                    $stored = $log->properties->toArray() + ($log->subject_type ? ['record' => class_basename($log->subject_type) . ' #' . $log->subject_id] : []);
                @endphp
                <tr class="row-compact">
                    <td class="ac-lead">
                        <div class="ac-person">
                            <span class="pg-log-icon {{ $tone }}"><i class="bi {{ $icon }}" aria-hidden="true"></i></span>
                            <div><div class="ac-title">{{ $label }}</div>@if($classDay)<div class="ac-sub row-more">Class on {{ $classDay }}</div>@endif<div class="ac-sub row-brief">{{ $who }} · {{ $log->created_at->format('g:i A') }}</div></div>
                            <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $label }}, {{ $log->created_at->format('g:i:s A') }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                        </div>
                    </td>
                    <td data-label="Done by"><div><div>{{ $who }}</div><div class="ac-sub">{{ $log->causer ? ucfirst((string) $log->causer->role) : 'Automatic' }}</div></div></td>
                    <td data-label="Time"><time datetime="{{ $log->created_at->toIso8601String() }}" title="{{ $log->created_at->diffForHumans() }}">{{ $log->created_at->format('g:i:s A') }}</time></td>
                    <td class="ac-last"><div class="ac-actions">
                        @if($log->properties->isNotEmpty())
                        <button type="button" class="ac-act" data-audit-details
                                data-title="{{ $label }}" data-who="{{ $who }}{{ $log->causer?->email ? ' (' . $log->causer->email . ')' : '' }}"
                                data-time="{{ $log->created_at->format('M j, Y g:i:s A') }}" data-ip="{{ $ip ?? 'Not recorded' }}" data-thing="{{ $thing ?? 'None' }}"
                                data-shown="{{ json_encode($words->readable($log->properties->toArray())) }}"
                                data-properties="{{ json_encode($stored) }}">View<span class="visually-hidden"> details of {{ $label }}</span></button>
                        @else
                        <span class="ac-none">None</span>
                        @endif
                    </div></td>
                </tr>
                @endforeach
            </tbody>
            @endforeach
        </table>
    </div>
    @if($logs->hasPages())
        <div class="ac-foot"><span>Showing {{ $logs->firstItem() }}–{{ $logs->lastItem() }} of {{ number_format($logs->total()) }}</span>{{ $logs->links('pagination::bootstrap-5') }}</div>
    @endif
    @endif
</div>

<dialog class="pg-dialog is-wide" id="auditDetails" aria-labelledby="auditDetailsTitle">
    <header><h2 id="auditDetailsTitle"></h2><button type="button" class="ac-act" data-close-dialog aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button></header>
    <div class="pg-dialog-body">
        <dl class="pg-facts">
            <div><dt>Done by</dt><dd data-fill="who"></dd></div>
            <div><dt>When</dt><dd data-fill="time"></dd></div>
            <div><dt>About</dt><dd data-fill="thing"></dd></div>
            <div><dt>IP address</dt><dd data-fill="ip"></dd></div>
            <div id="auditReason" hidden><dt>Reason</dt><dd></dd></div>
        </dl>
        <div class="pg-changes" id="auditChanges"></div>
        <details class="pg-raw"><summary>Technical data</summary><pre id="auditRaw"></pre></details>
    </div>
    <footer><button type="button" class="saas-btn saas-btn-secondary" id="auditCopy">Copy technical data</button><button type="button" class="saas-btn saas-btn-primary" data-close-dialog>Close</button></footer>
</dialog>
@endsection

@push('scripts')
@include('partials.admin-dialogs')
<script @cspNonce>
    (() => {
        const dialog = document.getElementById('auditDetails');
        const raw = document.getElementById('auditRaw');
        const changes = document.getElementById('auditChanges');
        const copy = document.getElementById('auditCopy');
        const show = (value) => value === undefined || value === null || value === '' ? '—' : (typeof value === 'object' ? JSON.stringify(value) : String(value));
        const plain = (key) => { const words = key.replace(/_/g, ' '); return words.charAt(0).toUpperCase() + words.slice(1); };
        const line = (cell, values) => {
            const row = document.createElement('tr');
            values.forEach((value) => { const node = document.createElement(cell); node.textContent = value; row.append(node); });
            return row;
        };

        document.addEventListener('click', (event) => {
            const button = event.target.closest('[data-audit-details]');
            if (!button) return;
            const { old = null, attributes = null, ...rest } = JSON.parse(button.dataset.shown || '{}');
            document.getElementById('auditDetailsTitle').textContent = button.dataset.title;
            dialog.querySelectorAll('[data-fill]').forEach((node) => { node.textContent = button.dataset[node.dataset.fill]; });

            const reason = document.getElementById('auditReason');
            reason.hidden = !(old && rest.reason) || button.dataset.title.includes(rest.reason);
            reason.lastElementChild.textContent = show(rest.reason);

            const table = document.createElement('table');
            const keys = [...new Set([...Object.keys(attributes || {}), ...Object.keys(old || {})])];
            if (keys.length && old) {
                table.append(line('th', ['Field', 'Before', 'After']), ...keys.map((key) => line('td', [plain(key), show(old[key]), show((attributes || {})[key])])));
            } else {
                const values = keys.length ? attributes : rest;
                table.append(line('th', ['Field', 'Value']), ...Object.keys(values).filter((key) => key !== 'ip').map((key) => line('td', [plain(key), show(values[key])])));
            }
            changes.replaceChildren(...(table.rows.length > 1 ? [table] : []));
            raw.textContent = JSON.stringify(JSON.parse(button.dataset.properties || '{}'), null, 2);
            dialog.showModal();
        });

        copy.addEventListener('click', () => window.Motion.copy(raw.textContent, copy, { done: '' }));

        // One day and a period cannot apply together: the last one chosen wins.
        const preset = document.getElementById('auditPreset');
        const day = document.getElementById('auditDate');
        preset.addEventListener('change', () => { if (preset.value) day.value = ''; });
        day.addEventListener('change', () => { if (day.value) preset.value = ''; });
    })();
</script>
@endpush
