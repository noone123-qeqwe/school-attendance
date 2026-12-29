<?php

return [
    'qr_token_ttl' => max(15, (int) env('QR_TOKEN_TTL', 15)),
    'max_manual_regenerations' => max(0, (int) env('QR_MAX_MANUAL_REGENERATIONS', 3)),
];
