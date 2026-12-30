@extends('errors.layout', ['status' => 503])

@section('page-title', 'Service Unavailable')

@section('content')
    <h1 id="error-title">Service Unavailable</h1>
    <p>The Smart Classroom Attendance System is temporarily unavailable. Please check again in a few minutes.</p>
@endsection
