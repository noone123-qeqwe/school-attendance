@extends('errors.layout', ['status' => 404])

@section('page-title', 'Page Not Found')

@section('content')
    <h1 id="error-title">Page Not Found</h1>
    <p>We couldn’t find this page or record. Check the link and try again.</p>
@endsection
