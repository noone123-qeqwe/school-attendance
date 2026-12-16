@extends('errors.layout', ['status' => 500])

@section('page-title', 'Server Error')

@section('content')
    <h1 id="error-title">Something Went Wrong</h1>
    <p>We couldn’t complete your request. Please try again in a moment.</p>
@endsection
