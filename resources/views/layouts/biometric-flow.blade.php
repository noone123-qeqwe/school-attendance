<!doctype html>
<html lang="en" data-student-theme="dark" class="dark">
<head>
    <script @cspNonce>
        (function () {
            try { localStorage.removeItem('student_portal_theme'); } catch (e) {}
            document.documentElement.setAttribute('data-student-theme', 'dark');
            document.documentElement.classList.add('dark');
        })();
    </script>
    @include('partials.alert-banner-assets')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#0E0709">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') | {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/osmena-tokens.css') }}?v={{ filemtime(public_path('css/osmena-tokens.css')) }}">
    @include('partials.loading-rows-assets')
    <link rel="stylesheet" href="{{ asset('css/student-frontend.css') }}?v={{ filemtime(public_path('css/student-frontend.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/biometric-art.css') }}?v={{ filemtime(public_path('css/biometric-art.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/biometric-flow.css') }}?v={{ filemtime(public_path('css/biometric-flow.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/face-capture-feedback.css') }}?v={{ filemtime(public_path('css/face-capture-feedback.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/password-toggle.css') }}?v={{ filemtime(public_path('css/password-toggle.css')) }}">
    <script @cspNonce src="{{ asset('js/viewport-lock.js') }}?v={{ filemtime(public_path('js/viewport-lock.js')) }}"></script>
    @stack('styles')
    @include('partials.motion-assets')
</head>
<body class="sf-body biometric-flow-page @yield('pageClass')">
    <main class="biometric-flow" aria-label="Biometric Verification">
        <div class="biometric-flow-topbar">
            <a class="bio-back" href="{{ route('settings') }}#tab-biometrics" aria-label="Back to Biometrics">
                <x-back-arrow />
                <span>Biometrics</span>
            </a>
            @yield('biometricStatus')
        </div>
        @if(session('success'))
            <div class="sf-flash is-success" role="status">{{ session('success') }}</div>
        @endif
        @if(session('status'))
            <div class="sf-flash is-success" role="status">{{ session('status') }}</div>
        @endif
        @if(session('error'))
            <div class="sf-flash is-error" role="alert">{{ session('error') }}</div>
        @elseif($errors->any())
            <div class="sf-flash is-error" role="alert">{{ $errors->first() }}</div>
        @endif
        @yield('content')
    </main>
    <script @cspNonce>
        // Shared scripts report problems, such as no connection, through this.
        window.showToast = function (message, type) {
            const main = document.querySelector('.biometric-flow');
            main.querySelector('[data-page-message]')?.remove();
            const box = document.createElement('div');
            box.className = 'sf-flash is-' + (type === 'success' ? 'success' : type === 'error' ? 'error' : 'warning');
            box.dataset.pageMessage = '';
            box.setAttribute('role', type === 'error' ? 'alert' : 'status');
            box.textContent = message;
            main.querySelector('.biometric-flow-topbar').after(box);
            box.scrollIntoView({ block: 'nearest' });
        };
    </script>
    @include('partials.face-camera-capture-script')
    <script @cspNonce src="{{ asset('js/password-toggle.js') }}?v={{ filemtime(public_path('js/password-toggle.js')) }}" defer></script>
    @stack('scripts')
</body>
</html>
