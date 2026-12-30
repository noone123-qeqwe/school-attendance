@extends('layouts.app')

@section('portal-title', 'Excuses & Corrections')
@section('page-title', 'Excuses & Corrections')

@section('content')
@php
    $hasNoClasses = $teacherSubjects->isEmpty() && $totalSubmissions + $totalCorrectionsCount + $absentRecordsCount === 0;
@endphp
<div class="tc-workspace" id="requestsHubWorkspace" data-active-tab="{{ $activeTab }}">
    <header class="tc-header">
        <div class="tc-header-top">
            <div class="tc-header-copy">
                <h1 data-same-title class="tc-title" style="margin-top: 0;">Excuses &amp; Corrections</h1>
                <p style="margin: 6px 0 0; font-size: 0.9rem; color: var(--tf-text-secondary);">
                    Review excuses, correction requests and absences.
                </p>
            </div>
            <div class="tc-actions-bar">
                <a href="{{ route('teacher.excuses.create') }}" class="ent-btn ent-btn-ghost">
                    <i class="bi bi-plus-circle" aria-hidden="true"></i> Submit New Excuse
                </a>
            </div>
        </div>
    </header>

    <div class="tc-tab-nav" role="tablist" aria-label="Excuses and corrections sections">
        <button
            type="button"
            role="tab"
            id="tab-btn-excuses"
            class="tc-tab-btn {{ $activeTab === 'excuses' ? 'active' : '' }}"
            data-tab="excuses"
            data-url="{{ route('teacher.excuse.reviews') }}"
            aria-controls="excuses-tab"
            aria-selected="{{ $activeTab === 'excuses' ? 'true' : 'false' }}">
            <i class="bi bi-file-earmark-text-fill" aria-hidden="true"></i>
            <span>Excuse Reviews</span>
            @unless($hasNoClasses)<span class="tc-tab-count portal-mono">{{ $totalSubmissions }}</span>@endunless
            @if($pendingCount > 0)
                <span style="background: var(--tf-amber-bg); color: var(--tf-amber-text); padding: 1px 6px; border-radius: 999px; font-size: 0.75rem; font-weight: 700;">{{ $pendingCount }} pending</span>
            @endif
        </button>

        <button
            type="button"
            role="tab"
            id="tab-btn-corrections"
            class="tc-tab-btn {{ $activeTab === 'corrections' ? 'active' : '' }}"
            data-tab="corrections"
            data-url="{{ route('teacher.corrections') }}"
            aria-controls="corrections-tab"
            aria-selected="{{ $activeTab === 'corrections' ? 'true' : 'false' }}">
            <i class="bi bi-pencil-square" aria-hidden="true"></i>
            <span>Correction Requests</span>
            @unless($hasNoClasses)<span class="tc-tab-count portal-mono">{{ $totalCorrectionsCount }}</span>@endunless
            @if($pendingCorrectionsTotal > 0)
                <span style="background: var(--tf-amber-bg); color: var(--tf-amber-text); padding: 1px 6px; border-radius: 999px; font-size: 0.75rem; font-weight: 700;">{{ $pendingCorrectionsTotal }} pending</span>
            @endif
        </button>

        <button
            type="button"
            role="tab"
            id="tab-btn-absent"
            class="tc-tab-btn {{ $activeTab === 'absent' ? 'active' : '' }}"
            data-tab="absent"
            data-url="{{ route('teacher.absent') }}"
            aria-controls="absent-tab"
            aria-selected="{{ $activeTab === 'absent' ? 'true' : 'false' }}">
            <i class="bi bi-person-x-fill" aria-hidden="true"></i>
            <span>Absent Report</span>
            @unless($hasNoClasses)<span class="tc-tab-count portal-mono">{{ $absentRecordsCount }}</span>@endunless
            @if($absentUnexcusedCount > 0)
                <span style="background: var(--tf-danger-bg); color: var(--tf-danger); padding: 1px 6px; border-radius: 999px; font-size: 0.75rem; font-weight: 700;">{{ $absentUnexcusedCount }} unexcused</span>
            @endif
        </button>

        <button
            type="button"
            role="tab"
            id="tab-btn-my-excuses"
            class="tc-tab-btn {{ $activeTab === 'my-excuses' ? 'active' : '' }}"
            data-tab="my-excuses"
            data-url="{{ route('teacher.excuses') }}"
            aria-controls="my-excuses-tab"
            aria-selected="{{ $activeTab === 'my-excuses' ? 'true' : 'false' }}">
            <i class="bi bi-file-earmark-person-fill" aria-hidden="true"></i>
            <span>My Excuses</span>
            <span class="tc-tab-count portal-mono">{{ $myExcusesCount }}</span>
        </button>
    </div>

    <section
        id="excuses-tab"
        role="tabpanel"
        aria-labelledby="tab-btn-excuses"
        class="tc-tab-panel {{ $activeTab === 'excuses' ? 'active' : '' }}"
        @if($activeTab !== 'excuses') hidden @endif>
        @if($hasNoClasses)
            <x-no-classes text="Excuses from your students show here after you add a class." />
        @else
            @include('teacher.partials.excuse-reviews-tab')
        @endif
    </section>

    <section
        id="corrections-tab"
        role="tabpanel"
        aria-labelledby="tab-btn-corrections"
        class="tc-tab-panel {{ $activeTab === 'corrections' ? 'active' : '' }}"
        @if($activeTab !== 'corrections') hidden @endif>
        @if($hasNoClasses)
            <x-no-classes text="Correction requests from your students show here after you add a class." />
        @else
            @include('teacher.partials.correction-requests-tab')
        @endif
    </section>

    <section
        id="absent-tab"
        role="tabpanel"
        aria-labelledby="tab-btn-absent"
        class="tc-tab-panel {{ $activeTab === 'absent' ? 'active' : '' }}"
        @if($activeTab !== 'absent') hidden @endif>
        @if($hasNoClasses)
            <x-no-classes text="Absent students show here after you add a class and take attendance." />
        @else
            @include('teacher.partials.absent-report-tab')
        @endif
    </section>

    <section
        id="my-excuses-tab"
        role="tabpanel"
        aria-labelledby="tab-btn-my-excuses"
        class="tc-tab-panel {{ $activeTab === 'my-excuses' ? 'active' : '' }}"
        @if($activeTab !== 'my-excuses') hidden @endif>
        @include('teacher.partials.my-excuses-tab')
    </section>
</div>

<script @cspNonce>
(function () {
    const workspace = document.getElementById('requestsHubWorkspace');
    if (!workspace) return;

    const tabButtons = Array.from(workspace.querySelectorAll('.tc-tab-btn[data-tab]'));
    const tabPanels = Array.from(workspace.querySelectorAll('.tc-tab-panel[role="tabpanel"]'));

    function syncBulkBarForTab(tabName) {
        const bulkBar = document.getElementById('bulkActionBar');
        if (!bulkBar) return;
        if (tabName !== 'excuses') {
            bulkBar.classList.add('d-none');
        } else if (typeof window.updateBulkActionBar === 'function') {
            window.updateBulkActionBar();
        }
    }

    function activateTab(tabName, options = {}) {
        const targetBtn = tabButtons.find((btn) => btn.dataset.tab === tabName);
        if (!targetBtn) return;

        tabButtons.forEach((btn) => {
            const selected = btn.dataset.tab === tabName;
            btn.classList.toggle('active', selected);
            btn.setAttribute('aria-selected', selected ? 'true' : 'false');
        });

        tabPanels.forEach((panel) => {
            const isTarget = panel.id === tabName + '-tab';
            panel.classList.toggle('active', isTarget);
            panel.hidden = !isTarget;
        });

        workspace.dataset.activeTab = tabName;
        syncBulkBarForTab(tabName);

        if (options.updateHistory !== false && targetBtn.dataset.url) {
            try {
                const nextUrl = new URL(targetBtn.dataset.url, window.location.origin);
                window.history.pushState({ tab: tabName }, '', nextUrl.toString());
            } catch (e) {
                window.history.pushState({ tab: tabName }, '', targetBtn.dataset.url);
            }
        }
    }

    tabButtons.forEach((btn, idx) => {
        btn.addEventListener('click', () => activateTab(btn.dataset.tab));
        btn.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            e.preventDefault();
            const step = e.key === 'ArrowRight' ? 1 : -1;
            const next = tabButtons[(idx + step + tabButtons.length) % tabButtons.length];
            next.focus();
            activateTab(next.dataset.tab);
        });
    });

    window.addEventListener('popstate', (event) => {
        const params = new URLSearchParams(window.location.search);
        const queryTab = params.get('tab');
        if (queryTab) {
            activateTab(queryTab, { updateHistory: false });
            return;
        }
        if (event.state && event.state.tab) {
            activateTab(event.state.tab, { updateHistory: false });
            return;
        }
        const path = window.location.pathname;
        if (path.endsWith('/corrections')) {
            activateTab('corrections', { updateHistory: false });
        } else if (path.endsWith('/absent')) {
            activateTab('absent', { updateHistory: false });
        } else if (path.endsWith('/excuses')) {
            activateTab('my-excuses', { updateHistory: false });
        } else {
            activateTab('excuses', { updateHistory: false });
        }
    });
})();
</script>
@endsection
