@extends('demo.layout')

@section('title', __('demo.busy.title'))

@section('body')
    <h1>{{ __('demo.busy.title') }}</h1>
    <p>{{ __('demo.busy.text') }}</p>
    <a class="btn" href="{{ url('/') }}">{{ __('demo.back') }}</a>
@endsection
