Hello,

@if(($purpose ?? '') === 'device_auth_email')
Use this one-time security code to authorize temporary access on an unrecognized device:
@else
Your verification code is:
@endif

{{ $otp }}

This code will expire in {{ $expireMinutes ?? 10 }} {{ ($expireMinutes ?? 10) === 1 ? 'minute' : 'minutes' }}.

If you did not request this code, you can safely ignore this email.
