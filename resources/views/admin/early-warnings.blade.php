@extends('layouts.app')

@section('page-title', 'Early warnings')

@section('content')
<div>
    <div class="admin-page-heading">
        <div>
            <h1 data-same-title class="saas-heading saas-heading-lg">Early warnings</h1>
            <p class="saas-text-muted" style="margin:0;">
                Students flagged with 3 or more unexcused absences/lates in the last 30 days.
            </p>
        </div>
        <div class="admin-page-actions">
            <a href="{{ route('admin.early-warnings.export') }}" download class="saas-btn saas-btn-secondary">
                <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Export Excel
            </a>
        </div>
    </div>

    <x-card title="Flagged students" icon="bi bi-exclamation-triangle-fill">
        <div class="ac-flush">
            <table class="adm-table ac-table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Subject</th>
                        <th>Warning Message</th>
                        <th>Date Flagged</th>
                        <th class="is-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($warnings as $warning)
                    <tr>
                        <td class="ac-lead"><div class="ac-person"><span class="af-avatar" style="width:38px;height:38px;font-size:0.75rem;">{{ mb_strtoupper(mb_substr($warning->user->name ?? '?', 0, 2)) }}</span>
                                <div>
                                    <div class="ac-title">{{ $warning->user->name ?? 'Unknown' }}</div>
                                    <div class="ac-sub ac-code">{{ $warning->user->student_number ?? '—' }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Subject">
                            <span class="ac-code">
                                {{ $warning->subject_code }}
                            </span>
                        </td>
                        <td data-label="Warning Message">
                            {{ $warning->message }}
                        </td>
                        <td data-label="Date Flagged">
                            <div>{{ $warning->created_at->format('M d, Y') }}<div class="ac-sub">{{ $warning->created_at->format('h:i A') }}</div></div>
                        </td>
                        <td class="ac-last"><div class="ac-actions"><a href="{{ route('admin.student', $warning->user_id) }}" class="ac-act">View profile</a></div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="5" class="p-0 border-0">
                            <x-empty-state 
                                icon="shield-check"
                                title="No early warnings"
                                message="No student has reached the limit in the last 30 days."
                            />
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        
        @if($warnings->hasPages())
        <div class="ac-foot">
            <span>{{ $warnings->total() }} warnings</span>
            {{ $warnings->links('pagination::bootstrap-5') }}
        </div>
        @endif
    </x-card>
</div>
@endsection
