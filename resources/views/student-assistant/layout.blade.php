@extends('layouts.app')
@section('page-title', 'Student Assistant')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/student-assistant.css') }}?v={{ filemtime(public_path('css/student-assistant.css')) }}">
@endpush

@section('content')
<div class="assistant-workspace">
    @yield('assistant-content')
</div>
@endsection
