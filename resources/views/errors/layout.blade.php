<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex,nofollow">
    <meta name="theme-color" content="#130d0f">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="mobile-web-app-capable" content="yes">
    <title>@yield('page-title') ({{ $status }}) · {{ config('app.name') }}</title>
    <script @cspNonce src="{{ asset('js/viewport-lock.js') }}"></script>
    <style>
        * { box-sizing: border-box; }
        html { color-scheme: dark; background: #130d0f; }
        body {
            margin: 0;
            min-height: 100vh;
            min-height: var(--oc-lvh-fallback, 100svh);
            display: flex;
            flex-direction: column;
            color: #faf6f3;
            background: radial-gradient(ellipse at 50% 25%, #34191f, transparent 70%);
            font: 1rem/1.55 Inter, system-ui, sans-serif;
            overflow-wrap: anywhere;
            --left: max(16px, var(--oc-sal-static, env(safe-area-inset-left)));
            --right: max(16px, var(--oc-sar-static, env(safe-area-inset-right)));
        }
        header {
            padding: calc(12px + var(--oc-sat-static, env(safe-area-inset-top))) var(--right) 12px var(--left);
            background: rgba(30, 16, 20, 0.72);
            backdrop-filter: blur(20px) saturate(165%);
            -webkit-backdrop-filter: blur(20px) saturate(165%);
            border-bottom: 1px solid rgba(219, 207, 207, 0.12);
        }
        header > div, .brand, .action {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        header > div { max-width: 1120px; margin: auto; justify-content: space-between; }
        a { color: inherit; text-decoration: none; }
        a:focus-visible { outline: 3px solid #efc878; outline-offset: 4px; }
        .brand { font-weight: 700; line-height: 1.35; min-height: 44px; }
        .brand img { flex: none; width: 42px; height: 42px; object-fit: contain; }
        .brand small { display: block; font-size: .8rem; font-weight: 400; color: #cfbbc0; }
        main {
            flex: 1;
            display: grid;
            place-items: center;
            padding: 28px var(--right) calc(28px + var(--oc-sab-static, env(safe-area-inset-bottom))) var(--left);
        }
        section {
            width: min(100%, 30rem);
            min-width: 0;
            text-align: center;
            padding: clamp(24px, 5vw, 40px) clamp(18px, 5vw, 36px);
            border: 1px solid #52353a;
            border-radius: 22px;
            background: #24181b;
            box-shadow: 0 20px 60px #08020455;
        }
        .symbol {
            margin: 0 auto 14px;
            display: grid;
            place-items: center;
            width: 60px;
            height: 60px;
            border-radius: 50%;
            background: #422326;
            color: #ff928b;
        }
        .status { color: #ffaaa2; font-size: .78rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
        h1 { font-size: clamp(1.35rem, 5vw, 1.75rem); letter-spacing: -.03em; line-height: 1.2; margin: 8px 0 12px; }
        p { margin: 0 0 26px; color: #dac9c9; }
        .action {
            min-height: 46px;
            justify-content: center;
            padding: 10px 16px;
            border-radius: 11px;
            background: #faf6f3;
            color: #701b29;
            font-weight: 650;
            gap: 8px;
        }
        .action:hover { background: #f3dfd8; }
        .secondary { color: inherit; background: #321f24; border: 1px solid #624047; }
        .secondary:hover { background: #4c2b32; }
        section .secondary { margin-top: 10px; }
        header .action { flex: none; min-height: 44px; font-size: .92rem; }
        @media (max-width: 460px) {
            .brand small { display: none; }
            .brand { gap: 8px; font-size: .93rem; }
            .brand img { width: 36px; height: 36px; }
        }
    </style>
</head>
<body>
    <header>
        <div>
            <a class="brand" href="{{ url('/') }}">
                <img src="{{ asset('images/logo-288.webp') }}" width="42" height="42" alt="">
                <span>Osmeña Colleges<small>{{ config('app.name') }}</small></span>
            </a>
            @if($status === 500 && !auth()->hasUser())
                <a class="action secondary" href="{{ \Illuminate\Support\Facades\Route::has('login') ? route('login') : url('/login') }}">Sign in</a>
            @endif
        </div>
    </header>
    <main>
        <section aria-labelledby="error-title">
            <div class="symbol" aria-hidden="true">
                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M10.3 4a2 2 0 0 1 3.4 0l8 14a2 2 0 0 1-1.7 3H4a2 2 0 0 1-1.7-3Z"/>
                    <path d="M12 9v4m0 4h.01"/>
                </svg>
            </div>
            <div class="status">Error {{ $status }}</div>
            @yield('content')
            @php
                $appHomeUrl = \Illuminate\Support\Facades\Route::has('home') ? route('home') : url('/');
                $canRetrySameUrl = !app()->bound('request') || in_array(strtoupper(request()->getMethod()), ['GET', 'HEAD'], true);
            @endphp
            @if(in_array($status, [500, 503], true))
                @if($canRetrySameUrl)
                    <a class="action" href="">
                        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 12a9 9 0 1 1-3-6.7L21 8m0-6v6h-6"/>
                        </svg>
                        {{ $status === 500 ? 'Try Again' : 'Check Again' }}
                    </a>
                @else
                    <a class="action" href="{{ $appHomeUrl }}">Return to App</a>
                @endif
                @if($status === 500)
                    <a class="action secondary" href="{{ url('/') }}"><x-back-arrow /> Back to Homepage</a>
                @endif
            @elseif($status === 405)
                <a class="action" href="{{ $appHomeUrl }}">Return to App</a>
            @elseif($status === 419)
                <a class="action" href="{{ route('login') }}">Return to Sign In</a>
            @else
                @if(auth()->check())
                    @php
                        $user = auth()->user();
                        $destination = match (true) {
                            $user->isAdmin() => 'admin.dashboard',
                            $user->isTeacher() => 'teacher.dashboard',
                            $user->isParent() => 'parent.dashboard',
                            default => 'home',
                        };
                    @endphp
                    <a class="action" href="{{ route($destination) }}"><x-back-arrow /> {{ $user->isStudent() ? 'Back to Home' : 'Back to Dashboard' }}</a>
                @elseif(app()->bound('request') && !request()->hasSession())
                    {{-- An address with no page never loads the sign-in, so nobody can say "signed out" here. --}}
                    <a class="action" href="{{ $appHomeUrl }}">Return to App</a>
                @else
                    <a class="action" href="{{ route('login') }}">Sign In</a>
                @endif
            @endif
        </section>
    </main>
</body>
</html>
