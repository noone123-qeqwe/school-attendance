<?php

return [
    // Short-lived password confirmation grants are stored in the authenticated
    // Laravel session and are scoped to a specific sensitive operation.
    'reauth_ttl_seconds' => (int) env('BIOMETRIC_REAUTH_TTL_SECONDS', 300),

    // Single-use cryptographic challenge TTL for native Android/iOS biometric auth.
    'native_challenge_ttl_seconds' => (int) env('NATIVE_BIOMETRIC_CHALLENGE_TTL_SECONDS', 60),

    // Active face liveness provider:
    // - 'facetec'         : FaceTec 3D Liveness SDK (primary recommended provider via Go backend)
    // - 'aws_rekognition' : Amazon Rekognition Face Liveness (alternative via Go backend + AWS SDK v2)
    // - 'local_live'      : Local live camera pipeline (development/fallback when Go service is not provisioned)
    // - 'auto'            : Uses Go backend (facetec) when GO_BIOMETRIC_SERVICE_URL is configured, else local_live
    'face_provider' => env('BIOMETRIC_FACE_PROVIDER', 'auto'),

    // Short-lived single-use biometric liveness session TTL (seconds).
    'face_session_ttl_seconds' => (int) env('BIOMETRIC_FACE_SESSION_TTL_SECONDS', 120),

    // Retention window for stored biometric references (days).
    'retention_days' => (int) env('BIOMETRIC_RETENTION_DAYS', 365),

    // Centralized Go biometric orchestration microservice settings.
    // Secrets and encryption keys stay server-side and are NEVER exposed to browsers or mobile apps.
    'go_service' => [
        'base_url' => env('GO_BIOMETRIC_SERVICE_URL', ''),
        'shared_secret' => env('GO_BIOMETRIC_SHARED_SECRET', ''),
        'timeout_seconds' => (int) env('GO_BIOMETRIC_TIMEOUT_SECONDS', 18),
        'verify_tls' => (bool) env('GO_BIOMETRIC_VERIFY_TLS', true),
    ],

    // Public client-side FaceTec Browser SDK initialization parameters ONLY.
    // Server keys (FACETEC_SERVER_API_KEY, encryption private keys) reside solely in services/biometric-go.
    'facetec' => [
        'device_key_identifier' => env('FACETEC_DEVICE_KEY_IDENTIFIER', ''),
        'public_face_scan_encryption_key' => env('FACETEC_PUBLIC_FACESCAN_ENCRYPTION_KEY', ''),
        'browser_sdk_url' => env('FACETEC_BROWSER_SDK_URL', ''),
        'production_mode' => (bool) env('FACETEC_PRODUCTION_MODE', false),
    ],

    // Public client-side Amazon Rekognition Face Liveness parameters ONLY.
    // AWS IAM credentials reside solely in services/biometric-go.
    'aws_rekognition' => [
        'region' => env('AWS_REKOGNITION_REGION', ''),
        'amplify_sdk_url' => env('AWS_AMPLIFY_LIVENESS_SDK_URL', ''),
    ],
];
