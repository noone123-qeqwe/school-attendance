@once
@if(!empty($pushAssets))
@push('styles')
<link rel="stylesheet" href="{{ asset('css/camera-lighting.css') }}?v={{ filemtime(public_path('css/camera-lighting.css')) }}">
@endpush
@push('scripts')
<script src="{{ asset('js/camera-lighting.js') }}?v={{ filemtime(public_path('js/camera-lighting.js')) }}" @cspNonce defer></script>
@endpush
@else
<link rel="stylesheet" href="{{ asset('css/camera-lighting.css') }}?v={{ filemtime(public_path('css/camera-lighting.css')) }}">
<script src="{{ asset('js/camera-lighting.js') }}?v={{ filemtime(public_path('js/camera-lighting.js')) }}" @cspNonce></script>
@endif
@endonce
<span id="{{ $cameraLightId }}" class="camera-light-anchor" data-camera-lighting hidden aria-hidden="true"></span>
