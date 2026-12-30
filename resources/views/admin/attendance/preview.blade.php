@extends('layouts.app')
@section('page-title', 'Attendance PDF Preview')

@section('content')
@php
    $total = $summary['total'];
    $inPdf = min($total, $pdfLimit);
@endphp
<x-back-link :href="route('admin.attendance', request()->query())" label="Back to Attendance Logs" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card">
    <div class="adm-card-head" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;">
        <div class="adm-card-title">
            <div class="adm-card-icon" style="background:#eff6ff;color:#2563eb;"><i class="bi bi-file-earmark-pdf-fill" aria-hidden="true"></i></div>
            PDF Preview: Attendance Logs
        </div>
        <div style="display:flex;gap:8px;">
            <a href="{{ route('admin.attendance.pdf', request()->query()) }}" class="af-btn af-btn-primary">
                <i class="bi bi-download" aria-hidden="true"></i> Download PDF
            </a>
        </div>
    </div>

    <!-- The page as it looks in the PDF -->
    <div style="background:white;padding:18px 20px 20px;color:#374151;">
        <div style="border-bottom:2px solid #800000;padding-bottom:10px;margin-bottom:12px;">
            <div style="display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:2px 16px;">
                <h2 style="font-size:1.05rem;font-weight:700;margin:0;color:#111827;">Student Attendance Logs</h2>
                <span style="font-size:0.8rem;color:#374151;">Generated on {{ now()->format('F d, Y \a\t g:i A') }}</span>
            </div>
            @if(array_filter($filters))
            <p style="font-size:0.8rem;margin:4px 0 0;color:#374151;">@include('admin.attendance._filter-text')</p>
            @endif
            @if($total > 0)
            <p style="font-size:0.8rem;margin:4px 0 0;color:#374151;">{{ number_format($total) }} {{ Str::plural('record', $total) }}: {{ number_format($summary['present']) }} present, {{ number_format($summary['late']) }} late, {{ number_format($summary['absent']) }} absent, {{ number_format($summary['excused']) }} excused</p>
            @endif
        </div>

        @if($total === 0)
        <p style="margin:0;padding:12px 0;text-align:center;">No attendance records match these filters.</p>
        @else
        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;font-size:.8rem;">
                <thead>
                    <tr style="background:#f1f5f9;border-bottom:2px solid #e2e8f0;">
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">#</th>
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Student</th>
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Subject</th>
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Date</th>
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Status</th>
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Time In</th>
                        <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Excused</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($logs as $i => $log)
                    <tr style="border-bottom:1px solid #f1f5f9;">
                        <td style="padding:8px;color:#374151;">{{ $i + 1 }}</td>
                        <td style="padding:8px;font-weight:600;color:#1f2937;">
                            {{ $log->user?->name ?? '—' }}
                            @if($log->user?->student_number)
                            <br><span style="font-size:0.75rem;color:#374151;">{{ $log->user->student_number }}</span>
                            @endif
                        </td>
                        <td style="padding:8px;color:#374151;">{{ $log->subject->name ?? $log->subject_code }}</td>
                        <td style="padding:8px;color:#374151;">{{ \Carbon\Carbon::parse($log->date)->format('M d, Y') }}</td>
                        <td style="padding:8px;">
                            @if($log->excused || $log->status === 'Excused')
                            <span style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Excused</span>
                            @elseif($log->status === 'Present')
                            <span style="background:#f0fdf4;color:#16a34a;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Present</span>
                            @elseif($log->status === 'Late')
                            <span style="background:#fffbeb;color:#d97706;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Late</span>
                            @elseif($log->status === 'Escaped')
                            <span style="background:#fef2f2;color:#dc2626;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Escaped</span>
                            @else
                            <span style="background:#fef2f2;color:#dc2626;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Absent</span>
                            @endif
                        </td>
                        <td style="padding:8px;color:#374151;">{{ $log->time_in ? \Carbon\Carbon::parse($log->time_in)->format('h:i A') : '—' }}</td>
                        <td style="padding:8px;">
                            @if($log->excused || $log->status === 'Excused')
                            <span style="background:#f0fdf4;color:#16a34a;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">✓ Yes</span>
                            @else
                            <span style="color:#374151;">—</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif

        @if($total > $logs->count())
        <p style="font-size:0.8rem;margin:12px 0 0;color:#374151;">
            Showing the first {{ $logs->count() }}. The PDF has {{ $inPdf < $total ? 'the newest ' . number_format($inPdf) . '. Choose dates to get the older ones.' : 'all ' . number_format($total) . '.' }}
        </p>
        @endif
    </div>
</div>
@endsection
