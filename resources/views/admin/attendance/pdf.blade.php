@extends('layouts.pdf')

@section('title', 'Attendance Logs Report')
@section('report-title', 'Student Attendance Logs')
@section('footer-title', 'Attendance Logs Report')

@section('footer-details')
This document contains {{ $logs->count() }} attendance {{ Str::plural('record', $logs->count()) }}
@endsection

{{-- A small title line, so the table starts near the top of the page. --}}
@section('additional-styles')
        .pdf-header { padding: 12px 40px 10px; }
        .pdf-header-logo, .pdf-header .school-tagline { display: none; }
        .pdf-header .school-name { font-size: 11px; margin-bottom: 2px; }
        .pdf-header .report-title { font-size: 16px; }
        .pdf-content { padding: 14px 40px 30px; }
        .report-line { margin-bottom: 8px; font-size: 11px; color: #333; }
        .pdf-table th { padding: 8px; }
@endsection

@section('content')
    @if(array_filter($filters))
    <div class="report-line">@include('admin.attendance._filter-text')</div>
    @endif

    @if($logs->count() > 0)
    <!-- Statistics -->
    @php
        $totalRecords = $logs->count();
        $excusedCount = $logs->filter(fn ($l) => (bool) $l->excused || $l->status === 'Excused')->count();
        $presentCount = $logs->filter(fn ($l) => !(bool) $l->excused && $l->status === 'Present')->count();
        $lateCount = $logs->filter(fn ($l) => !(bool) $l->excused && $l->status === 'Late')->count();
        $absentCount = $logs->filter(fn ($l) => !(bool) $l->excused && in_array($l->status, ['Absent', 'Escaped'], true))->count();
    @endphp
    
    <div class="report-line">{{ $totalRecords }} {{ Str::plural('record', $totalRecords) }}: {{ $presentCount }} present, {{ $lateCount }} late, {{ $absentCount }} absent, {{ $excusedCount }} excused</div>

    <!-- Attendance Table -->
    <table class="pdf-table">
        <thead>
            <tr>
                <th style="width: 5%;">#</th>
                <th style="width: 25%;">Student Information</th>
                <th style="width: 20%;">Subject</th>
                <th style="width: 12%;">Date</th>
                <th style="width: 10%;">Status</th>
                <th style="width: 10%;">Time In</th>
                <th style="width: 18%;">Excused</th>
            </tr>
        </thead>
        <tbody>
            @foreach($logs as $i => $log)
            <tr>
                <td class="text-center text-muted">{{ $i + 1 }}</td>
                <td>
                    <div class="font-semibold text-maroon" style="font-size: 11px;">{{ $log->user->name ?? '-' }}</div>
                    <div class="text-muted" style="font-size: 9px; font-family: 'Courier New', monospace;">{{ $log->user->student_number ?? '' }}</div>
                </td>
                <td>
                    <div class="font-semibold" style="font-size: 10px;">{{ $log->subject->name ?? $log->subject_code }}</div>
                </td>
                <td>
                    <div style="font-size: 10px;">{{ \Carbon\Carbon::parse($log->date)->format('M d, Y') }}</div>
                    <div class="text-muted" style="font-size: 9px;">{{ \Carbon\Carbon::parse($log->date)->format('l') }}</div>
                </td>
                <td>
                    @if($log->excused || $log->status === 'Excused')
                        <span class="badge badge-excused" style="font-size: 8px;">Excused</span>
                    @elseif($log->status === 'Present')
                        <span class="badge badge-present">Present</span>
                    @elseif($log->status === 'Late')
                        <span class="badge badge-late">Late</span>
                    @elseif($log->status === 'Escaped')
                        <span class="badge badge-absent">Escaped</span>
                    @else
                        <span class="badge badge-absent">Absent</span>
                    @endif
                </td>
                <td class="text-center">
                    @if($log->time_in)
                        <div class="font-semibold" style="font-size: 10px;">{{ \Carbon\Carbon::parse($log->time_in)->format('h:i A') }}</div>
                    @else
                        <span class="text-muted">-</span>
                    @endif
                </td>
                <td>
                    @if($log->excused || $log->status === 'Excused')
                        <span class="badge badge-present" style="font-size: 8px;">Excused</span>
                        @if($log->excuse_note)
                            <div class="text-muted" style="font-size: 8px; margin-top: 2px;">{{ Str::limit($log->excuse_note, 30) }}</div>
                        @endif
                    @else
                        <span class="text-muted">-</span>
                    @endif
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <!-- Status Distribution -->
    <div class="info-section">
        <div class="info-title">Attendance Summary</div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 15px;">
            <div class="stat-card" style="padding: 15px;">
                <div class="stat-number" style="color: #16a34a;">{{ $presentCount }}</div>
                <div class="stat-label">Present Records</div>
                <div style="font-size: 8px; color: #6b7280; margin-top: 4px;">
                    {{ $totalRecords > 0 ? round(($presentCount / $totalRecords) * 100) : 0 }}% of total
                </div>
            </div>
            <div class="stat-card" style="padding: 15px;">
                <div class="stat-number" style="color: #d97706;">{{ $lateCount }}</div>
                <div class="stat-label">Late Records</div>
                <div style="font-size: 8px; color: #6b7280; margin-top: 4px;">
                    {{ $totalRecords > 0 ? round(($lateCount / $totalRecords) * 100) : 0 }}% of total
                </div>
            </div>
            <div class="stat-card" style="padding: 15px;">
                <div class="stat-number" style="color: #dc2626;">{{ $absentCount }}</div>
                <div class="stat-label">Absent Records</div>
                <div style="font-size: 8px; color: #6b7280; margin-top: 4px;">
                    {{ $totalRecords > 0 ? round(($absentCount / $totalRecords) * 100) : 0 }}% of total
                </div>
            </div>
            @if($excusedCount > 0)
            <div class="stat-card" style="padding: 15px;">
                <div class="stat-number" style="color: #059669;">{{ $excusedCount }}</div>
                <div class="stat-label">Excused Records</div>
                <div style="font-size: 8px; color: #6b7280; margin-top: 4px;">
                    {{ $totalRecords > 0 ? round(($excusedCount / $totalRecords) * 100) : 0 }}% of total
                </div>
            </div>
            @endif
        </div>
    </div>

    @else
    <!-- No Data -->
    <div class="no-data">
        <h3>No Attendance Records Found</h3>
        <p>No attendance records match the selected criteria. Please adjust your filters and try again.</p>
    </div>
    @endif
@endsection
