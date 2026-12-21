@once
<script src="{{ asset('js/biometric-reauth.js') }}?v={{ filemtime(public_path('js/biometric-reauth.js')) }}" data-verify-url="{{ route('biometrics.verify-password') }}" data-revoke-url="{{ route('biometrics.revoke-authorization') }}" data-csrf="{{ csrf_token() }}" @cspNonce></script>
@endonce
