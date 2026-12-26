{{-- Keep last in <head>: it sets how menus, dialogs, buttons and messages move for every role. --}}
<link rel="stylesheet" href="{{ asset('css/motion.css') }}?v={{ filemtime(public_path('css/motion.css')) }}">
<script @cspNonce defer src="{{ asset('js/motion.js') }}?v={{ filemtime(public_path('js/motion.js')) }}"></script>
