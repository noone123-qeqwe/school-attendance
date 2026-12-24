@extends(auth()->check() ? 'layouts.app' : 'legal.guest')

@section('portal-title', $heading)
@section('page-title', $heading)

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/legal.css') }}?v={{ filemtime(public_path('css/legal.css')) }}">
    <script @cspNonce defer src="{{ asset('js/legal-document.js') }}?v={{ filemtime(public_path('js/legal-document.js')) }}"></script>
@endpush

@section('content')
<div class="legal-wrapper">
    <x-back-link :href="auth()->check() ? route('home') : route('login')" :label="auth()->check() ? 'Back' : 'Back to sign in'" variant="plain" :hideOnMobile="auth()->user()?->isAdmin() ?? false" class="legal-back" data-back-previous />
    <nav class="legal-tabs" aria-label="Legal documents">
        <a href="{{ route('privacy') }}" @if(request()->routeIs('privacy')) aria-current="page" @endif>Privacy Policy</a>
        <a href="{{ route('terms') }}" @if(request()->routeIs('terms')) aria-current="page" @endif>Terms &amp; Conditions</a>
    </nav>
    <div class="legal-intro">
        <h1>{{ $heading }}</h1>
        <p>@yield('summary')</p>
        <dl>
            <div><dt>Version</dt><dd>{{ $document['version'] }}</dd></div>
            <div><dt>Effective date</dt><dd>{{ $document['effective_date'] }}</dd></div>
            <div><dt>Last updated</dt><dd>{{ $document['updated_at'] }}</dd></div>
        </dl>
    </div>
    <div class="legal-grid">
        <details class="legal-toc" hidden>
            <summary>Table of contents</summary>
            <nav aria-label="Document sections"></nav>
        </details>
        <article class="legal-content-card" aria-label="{{ $document['title'] }}">
            {!! $document['content'] !!}
        </article>
    </div>
    <nav class="legal-actions" aria-label="Document actions">
        <a class="legal-button" href="{{ auth()->check() ? route('home') : route('login') }}">{{ auth()->check() ? 'Return to portal' : 'Return to sign in' }}</a>
    </nav>
</div>
@endsection
