@extends('layouts.app')

@section('portal-title', 'Admin Panel')
@section('profile-role', 'Admin')
@section('profile-detail', Auth::user()->email)

@section('scripts')
    @include('partials.scripts.admin')
@endsection
