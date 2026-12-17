@extends('errors.layout', ['status' => 405])

@section('page-title', 'Method Not Allowed')

@section('content')
    <h1 id="error-title">Method Not Allowed</h1>
    <p>This page can’t be opened directly or refreshed that way. Return to the app and try the action again.</p>
@endsection
