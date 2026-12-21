<?php

return [
    // Short-lived password confirmation grants are stored in the authenticated
    // Laravel session and are scoped to a specific sensitive operation.
    'reauth_ttl_seconds' => (int) env('BIOMETRIC_REAUTH_TTL_SECONDS', 300),

    // Single-use cryptographic challenge TTL for native Android/iOS biometric auth.
    'native_challenge_ttl_seconds' => (int) env('NATIVE_BIOMETRIC_CHALLENGE_TTL_SECONDS', 60),
];
