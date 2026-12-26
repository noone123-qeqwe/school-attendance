{{-- Keep last in <head>: it sets how menus, dialogs, buttons and messages move for every role. --}}
<link rel="stylesheet" href="{{ asset('css/motion.css') }}?v={{ filemtime(public_path('css/motion.css')) }}">
<script @cspNonce defer src="{{ asset('js/motion.js') }}?v={{ filemtime(public_path('js/motion.js')) }}"></script>
@auth
{{-- The compact layout, three-dot menus and tooltips every signed-in page shares. --}}
<link rel="stylesheet" href="{{ asset('css/compact-ui.css') }}?v={{ filemtime(public_path('css/compact-ui.css')) }}">
<script @cspNonce defer src="{{ asset('js/compact-ui.js') }}?v={{ filemtime(public_path('js/compact-ui.js')) }}"></script>
@endauth
