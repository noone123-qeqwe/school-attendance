{{-- Which classes are open for attendance now. The script keeps every attendance button in step with it. --}}
<script type="application/json" id="attendanceWindowData" data-url="{{ route('attendance.availability', [], false) }}">@json(app(\App\Services\AttendanceWindow::class)->payload(Auth::user()))</script>
<script @cspNonce src="{{ asset('js/attendance-window.js') }}?v={{ filemtime(public_path('js/attendance-window.js')) }}" defer></script>
