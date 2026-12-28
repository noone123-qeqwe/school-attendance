<?php

return [
    // Mobile bearer tokens should require re-authentication periodically.
    'api_token_lifetime_days' => (int) env('API_TOKEN_LIFETIME_DAYS', 30),

    // Admin web 2FA verification lifetime (seconds, default 8 hours).
    'admin_2fa_ttl_seconds' => (int) env('ADMIN_2FA_TTL_SECONDS', 28800),

    // Public auth form bot protection (honeypot always active unless disabled; Turnstile active when keys are configured).
    'honeypot_enabled' => filter_var(env('BOT_HONEYPOT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'turnstile_site_key' => trim((string) env('TURNSTILE_SITE_KEY', '')),
    'turnstile_secret_key' => trim((string) env('TURNSTILE_SECRET_KEY', '')),

    // Shared-NAT-safe per-IP login attempt limit per minute (per-account 5/min and lockout remain strict).
    'login_ip_rate_limit' => max(10, min(300, (int) env('LOGIN_IP_RATE_LIMIT', 60))),

    // Optional external webhook / Slack channel for critical security & backup alerts.
    'alert_slack_webhook' => trim((string) env('LOG_SLACK_WEBHOOK_URL', '')),

    // Student numbers, employee numbers or emails that are not locked after wrong passwords while testing.
    // Works only until the end time, which may be at most 24 hours away.
    'lockout_test_accounts' => env('LOCKOUT_TEST_ACCOUNTS'),
    'lockout_test_until' => env('LOCKOUT_TEST_UNTIL'),
];
