@extends('errors.layout', ['status' => 419])

@section('page-title', 'Session Expired')

@section('content')
    <h1 id="error-title">Session Expired</h1>
    <p>Your session has expired. Please sign in again to continue.</p>
@endsection
