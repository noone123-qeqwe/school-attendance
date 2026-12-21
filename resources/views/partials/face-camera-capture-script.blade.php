<link rel="stylesheet" href="{{ asset('css/face-sample-controls.css') }}?v={{ filemtime(public_path('css/face-sample-controls.css')) }}">
<script src="{{ asset('js/face-camera-capture.js') }}?v={{ filemtime(public_path('js/face-camera-capture.js')) }}" data-diagnostics="{{ config('face_match.diagnostics') ? 'on' : 'off' }}" @cspNonce></script>
<script src="{{ asset('js/face-liveness-sdk.js') }}?v={{ filemtime(public_path('js/face-liveness-sdk.js')) }}" @cspNonce></script>
