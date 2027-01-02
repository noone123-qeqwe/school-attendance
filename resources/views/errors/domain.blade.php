<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#130d0f">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="robots" content="noindex,nofollow">
    <title>Request could not be completed · {{ config('app.name') }}</title>
    <style>
        * { box-sizing: border-box; }
        :root { color-scheme: dark; font-family: Inter, system-ui, sans-serif; color: #faf6f3; background: #130d0f; }
        body {
            min-height: 100%;
            min-height: 100lvh;
            margin: 0;
            display: grid;
            place-items: center;
            padding: 1.25rem;
            background: radial-gradient(ellipse at 50% 25%, #34191f, transparent 70%), #130d0f;
            overflow-wrap: anywhere;
        }
        main {
            width: min(100%, 32rem);
            padding: clamp(1.5rem, 4vw, 2.25rem);
            border: 1px solid #52353a;
            border-radius: 1.25rem;
            background: #24181b;
            box-shadow: 0 20px 60px rgba(8, 2, 4, 0.35);
        }
        h1 { margin: 0 0 .75rem; font-size: clamp(1.3rem, 4vw, 1.5rem); letter-spacing: -.02em; color: #faf6f3; }
        p { margin: 0 0 1rem; line-height: 1.6; color: #dac9c9; }
        code {
            display: inline-block;
            padding: .25rem .55rem;
            border-radius: .45rem;
            background: #180c10;
            border: 1px solid #52353a;
            font-size: .85rem;
            color: #d8bec4;
        }
        a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            margin-top: 1.15rem;
            padding: .625rem 1.125rem;
            border-radius: .7rem;
            background: #faf6f3;
            color: #701b29;
            font-weight: 650;
            text-decoration: none;
        }
        a:hover { background: #f3dfd8; }
        a:focus-visible { outline: 3px solid #efc878; outline-offset: 4px; }
    </style>
</head>
<body>
<main>
    <h1>We couldn’t complete that request</h1>
    <p>{{ $message }}</p>
    <code>Reference: {{ $errorCode }}</code>
    <br>
    <a href="{{ url('/') }}">Return to the home page</a>
</main>
</body>
</html>
