<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Device Authorized Successfully | {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/device-authorization.css') }}?v={{ filemtime(public_path('css/device-authorization.css')) }}">
</head>
<body class="device-auth-page">
<div class="da-shell">
    <header class="da-topbar">
        <a href="{{ $targetUrl }}" class="da-brand">
            <img src="{{ asset('images/logo-288.webp') }}" alt="School logo">
            <span>{{ config('app.name') }}</span>
        </a>
    </header>

    <main class="da-card">
        <ol class="da-stepper" aria-label="Device authorization complete">
            <li class="is-done"><span>✓</span>Notice</li>
            <li class="is-done"><span>✓</span>Face check</li>
            <li class="is-done"><span>✓</span>Verified</li>
        </ol>

        <div class="da-badge da-badge--ok">
            <i class="bi bi-shield-check" aria-hidden="true"></i> Temporary Session Active
        </div>

        <h1 class="da-title">Device Authorized Successfully</h1>
        <p class="da-desc">
            Your identity has been verified. You can now securely access your account using a temporary session.
        </p>

        <div class="da-alert da-alert--info" role="status">
            <strong>Temporary Session Active:</strong> This device is not registered under your account. Your access will end when you sign out or your temporary session expires (after {{ $idleMinutes }} minutes of inactivity or {{ $maxHours }} hours maximum).
        </div>

        <div class="da-actions">
            <a href="{{ $targetUrl }}" class="da-btn da-btn-primary">
                <span>Continue to Attendance System</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    </main>
</div>
</body>
</html>
