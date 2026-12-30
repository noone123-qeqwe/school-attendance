@extends('layouts.pdf')

@section('title', 'My Students List Report')
@section('report-title', 'My Students List Report')
@section('footer-title', 'My Students Report')

@section('footer-details')
This document contains {{ $students->count() }} {{ $students->count() !== 1 ? 'students' : 'student' }} from {{ $teacherSubjects->count() }} {{ $teacherSubjects->count() !== 1 ? 'classes' : 'class' }} taught by {{ $teacher->name }}
@endsection

@section('additional-styles')
@include('partials.pdf-small-header')
@endsection

@section('content')
    @include('teacher.students._report', ['forPdf' => true])
@endsection
