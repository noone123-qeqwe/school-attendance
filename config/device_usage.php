<?php

return [
    'temporary_idle_minutes' => (int) env('TEMPORARY_DEVICE_IDLE_MINUTES', 15),
    'personal_idle_minutes' => (int) env('PERSONAL_DEVICE_IDLE_MINUTES', 120),
    'temporary_max_hours' => (int) env('TEMPORARY_DEVICE_MAX_HOURS', 8),
    'remember_days' => (int) env('PERSONAL_DEVICE_REMEMBER_DAYS', 30),
    'confirmation_minutes' => 5,
    'require_borrowed_device_mfa' => filter_var(env('REQUIRE_BORROWED_DEVICE_MFA', true), FILTER_VALIDATE_BOOLEAN),
    // Off since 2026-12-23 by the owner's decision: a passed live face check signs the student in on its own.
    // Set to true to ask for an SMS, email or recovery code after the face check again.
    'require_code_after_face' => filter_var(env('DEVICE_AUTH_REQUIRE_CODE', false), FILTER_VALIDATE_BOOLEAN),
    'otp_expire_minutes' => max(1, (int) env('DEVICE_AUTH_OTP_EXPIRE_MINUTES', 5)),
    'otp_cooldown_seconds' => max(10, (int) env('DEVICE_AUTH_OTP_COOLDOWN_SECONDS', 30)),
    'authorization_ttl_minutes' => max(5, (int) env('DEVICE_AUTH_TTL_MINUTES', 15)),
    'recovery_code_count' => max(5, min(12, (int) env('RECOVERY_CODE_COUNT', 8))),
];
