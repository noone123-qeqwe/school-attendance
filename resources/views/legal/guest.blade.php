<!doctype html>
<html lang="en" class="oc-scroll-page">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>@yield('portal-title') | {{ config('app.name') }}</title>
    @include('partials.pwa-tags')
    @stack('styles')
</head>
<body class="legal-guest">
    <a class="legal-skip" href="#mainContent">Skip to document</a>
    <header class="legal-masthead">
        <div>
            <a href="{{ route('login') }}" class="legal-brand">
                <img src="{{ asset('images/logo-288.webp') }}" width="42" height="42" alt="">
                <span>Osmeña Colleges<small>Smart Classroom Attendance System</small></span>
            </a>
            <a href="{{ route('login') }}" class="legal-button">Sign in</a>
        </div>
    </header>
    <main id="mainContent" tabindex="-1">
        @yield('content')
    </main>
    @include('partials.navigation-controls')
    @include('partials.pwa-body')
</body>
</html>
