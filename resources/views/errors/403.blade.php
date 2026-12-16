@extends('errors.layout', ['status' => 403])

@section('page-title', 'Access Restricted')

@section('content')
    <h1 id="error-title">You don't have access to this page</h1>
    <p>{{ $exception->getMessage() ?: 'You do not have permission to view this page, or your security link has expired.' }}</p>
@endsection
