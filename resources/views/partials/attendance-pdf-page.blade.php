{{-- The first records of an attendance PDF, laid out as in the PDF. Used by the admin and teacher previews. --}}
@php
    $total = $summary['total'];
    $inPdf = min($total, $pdfLimit);
    $filterLine = \App\Support\AttendanceFilterText::line($filters);
@endphp
<!-- The page as it looks in the PDF -->
<div style="background:white;padding:18px 20px 20px;color:#374151;">
    <div style="border-bottom:2px solid #800000;padding-bottom:10px;margin-bottom:12px;">
        <div style="display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:2px 16px;">
            <h2 style="font-size:1.05rem;font-weight:700;margin:0;color:#111827;">{{ $title }}</h2>
            <span style="font-size:0.8rem;color:#374151;">Generated on {{ now()->format('F d, Y \a\t g:i A') }}</span>
        </div>
        @isset($about)
        <p style="font-size:0.8rem;margin:4px 0 0;color:#374151;">{{ $about }}</p>
        @endisset
        @if($filterLine !== '')
        <p style="font-size:0.8rem;margin:4px 0 0;color:#374151;">{{ $filterLine }}</p>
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
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">{{ $classWord }}</th>
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Date</th>
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Status</th>
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Time In</th>
                    <th style="padding:8px;text-align:left;font-weight:700;color:#374151;">Excused</th>
                </tr>
            </thead>
            <tbody>
                @foreach($records as $i => $record)
                <tr style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:8px;color:#374151;">{{ $i + 1 }}</td>
                    <td style="padding:8px;font-weight:600;color:#1f2937;">
                        {{ $record->user?->name ?? '—' }}
                        @if($record->user?->student_number)
                        <br><span style="font-size:0.75rem;color:#374151;">{{ $record->user->student_number }}</span>
                        @endif
                    </td>
                    <td style="padding:8px;color:#374151;">{{ $record->subject->name ?? $record->subject_code }}</td>
                    <td style="padding:8px;color:#374151;">{{ \Carbon\Carbon::parse($record->date)->format('M d, Y') }}</td>
                    <td style="padding:8px;">
                        @if($record->excused || $record->status === 'Excused')
                        <span style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Excused</span>
                        @elseif($record->status === 'Present')
                        <span style="background:#f0fdf4;color:#16a34a;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Present</span>
                        @elseif($record->status === 'Late')
                        <span style="background:#fffbeb;color:#d97706;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Late</span>
                        @elseif($record->status === 'Escaped')
                        <span style="background:#fef2f2;color:#dc2626;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Escaped</span>
                        @else
                        <span style="background:#fef2f2;color:#dc2626;padding:2px 8px;border-radius:99px;font-size:0.75rem;font-weight:600;">Absent</span>
                        @endif
                    </td>
                    <td style="padding:8px;color:#374151;">{{ $record->time_in ? \Carbon\Carbon::parse($record->time_in)->format('h:i A') : '—' }}</td>
                    <td style="padding:8px;">
                        @if($record->excused || $record->status === 'Excused')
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

    @if($total > $records->count())
    <p style="font-size:0.8rem;margin:12px 0 0;color:#374151;">
        Showing the first {{ $records->count() }}. The PDF has {{ $inPdf < $total ? 'the newest ' . number_format($inPdf) . '. Choose dates to get the older ones.' : 'all ' . number_format($total) . '.' }}
    </p>
    @endif
</div>
