@extends('demo.layout')

@section('title', __('demo.missing.title'))

@section('body')
    <h1>{{ __('demo.missing.title') }}</h1>
    <p>{{ __('demo.missing.text') }}</p>
    <a class="btn" href="{{ url('/') }}">{{ __('demo.back') }}</a>
@endsection
