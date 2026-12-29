{{-- Keeps attendance on this device while there is no internet and sends it later. Must come before the page's own scripts, which hand their forms to it. --}}
@if(app(\App\Services\FeatureFlagService::class)->enabled('feature.offline_attendance'))
    <script @cspNonce src="{{ asset('js/offline-attendance.js') }}?v={{ filemtime(public_path('js/offline-attendance.js')) }}"></script>
    <script @cspNonce>
        window.OfflineAttendance?.init({
            csrfToken: document.querySelector('meta[name="csrf-token"]')?.content || '',
            teacherId: {{ Auth::id() }},
        });
    </script>
@endif
