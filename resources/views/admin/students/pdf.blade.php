@extends('layouts.pdf')

@section('title', 'Students List Report')
@section('report-title', 'Students Directory Report')
@section('footer-title', 'Students Directory Report')

@section('footer-details', 'This document contains ' . $students->count() . ' student record' . ($students->count() !== 1 ? 's' : ''))

@section('additional-styles')
@include('partials.pdf-small-header')
@endsection

@section('content')
    @include('admin.students._report', ['forPdf' => true])
@endsection
