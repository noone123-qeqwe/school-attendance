@once
<script src="{{ asset('js/biometric-reauth.js') }}?v={{ filemtime(public_path('js/biometric-reauth.js')) }}" data-verify-url="{{ route('biometrics.verify-password') }}" data-csrf="{{ csrf_token() }}" @cspNonce></script>
@endonce
