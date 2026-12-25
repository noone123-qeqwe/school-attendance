{{-- 2. Compact 4-Card Operational Telemetry Strip --}}
@if($subjects->isNotEmpty() || request()->filled('search'))
    <section class="tf-mc-kpi-strip" aria-label="Classes summary metrics">
        <button type="button" class="tf-mc-kpi is-interactive" data-mc-kpi-scope="all" title="Show all assigned classes">
            <span class="tf-mc-kpi-top">
                <span class="tf-mc-kpi-label">Assigned Classes</span>
                <span class="tf-mc-kpi-ico">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
                </span>
            </span>
            <span class="tf-mc-kpi-val tf-mono">{{ $summary['total_classes'] }}</span>
            <span class="tf-mc-kpi-sub">{{ $yearRangeLabel }} &middot; {{ $semCountLabel }}</span>
        </button>

        <button type="button" class="tf-mc-kpi is-interactive" data-mc-kpi-scope="today" title="Filter classes scheduled today">
            <span class="tf-mc-kpi-top">
                <span class="tf-mc-kpi-label">Scheduled Today</span>
                <span class="tf-mc-kpi-ico is-rose">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/></svg>
                </span>
            </span>
            <span class="tf-mc-kpi-val tf-mono">{{ $summary['today_classes'] }}</span>
            <span class="tf-mc-kpi-sub">{{ $summary['today_name'] }} schedule</span>
        </button>

        <div class="tf-mc-kpi">
            <span class="tf-mc-kpi-top">
                <span class="tf-mc-kpi-label">Enrolled Students</span>
                <span class="tf-mc-kpi-ico">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </span>
            </span>
            <span class="tf-mc-kpi-val tf-mono">{{ $summary['unique_students'] }}</span>
            <span class="tf-mc-kpi-sub">Across active student lists</span>
        </div>

        @if(($summary['live_sessions'] ?? 0) > 0)
            <button type="button" class="tf-mc-kpi is-interactive is-live-kpi" data-mc-kpi-scope="live" title="Filter classes with an active live QR session">
                <span class="tf-mc-kpi-top">
                    <span class="tf-mc-kpi-label">Live QR Sessions</span>
                    <span class="tf-mc-kpi-ico is-emerald">
                        <span class="tf-mc-live-dot" aria-hidden="true"></span>
                    </span>
                </span>
                <span class="tf-mc-kpi-val tf-mono is-emerald">{{ $summary['live_sessions'] }}</span>
                <span class="tf-mc-kpi-sub is-emerald">Active right now</span>
            </button>
        @else
            <div class="tf-mc-kpi">
                <span class="tf-mc-kpi-top">
                    <span class="tf-mc-kpi-label">Overall Attendance</span>
                    <span class="tf-mc-kpi-ico {{ $summary['overall_rate'] !== null ? ($summary['overall_rate'] >= 85 ? 'is-emerald' : ($summary['overall_rate'] >= 75 ? 'is-amber' : 'is-danger')) : '' }}">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                    </span>
                </span>
                <span class="tf-mc-kpi-val tf-mono {{ $summary['overall_rate'] !== null ? ($summary['overall_rate'] >= 85 ? 'is-emerald' : ($summary['overall_rate'] >= 75 ? 'is-amber' : 'is-danger')) : '' }}">
                    {{ $summary['overall_rate'] !== null ? $summary['overall_rate'] . '%' : '—' }}
                </span>
                <span class="tf-mc-kpi-sub">
                    {{ $summary['overall_rate'] !== null ? 'Across logged classes' : 'No attendance logged yet' }}
                </span>
            </div>
        @endif
    </section>
@endif
