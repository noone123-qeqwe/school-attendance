@extends('layouts.pdf')

@section('title', 'Classes List Report')
@section('report-title', 'Classes Directory Report')
@section('footer-title', 'Classes Directory Report')

@section('footer-details')
This document contains {{ $subjects->count() }} {{ $subjects->count() !== 1 ? 'classes' : 'class' }}
@endsection

@section('additional-styles')
@include('partials.pdf-small-header')
@endsection

@section('content')
    @include('admin.subjects._report', ['forPdf' => true])
@endsection
