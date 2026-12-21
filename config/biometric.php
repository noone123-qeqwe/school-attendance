<?php

return [
    // Short-lived password confirmation grants are stored in the authenticated
    // Laravel session and are scoped to a specific sensitive operation.
    'reauth_ttl_seconds' => (int) env('BIOMETRIC_REAUTH_TTL_SECONDS', 300),
];
