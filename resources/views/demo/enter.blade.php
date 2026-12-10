@extends('demo.layout')

@section('title', __('demo.enter.title', ['name' => $name]))

@section('body')
    <span class="tag">{{ __('demo.tag') }}</span>
    <h1>{{ __('demo.enter.title', ['name' => $name]) }}</h1>
    <p>{{ __('demo.enter.text') }}</p>
    <ul>
        <li>{{ __('demo.enter.point_data') }}</li>
        <li>{{ __('demo.enter.point_read_only') }}</li>
    </ul>
    @if ($website)
        <a class="btn second" href="{{ $website }}">{{ __('demo.enter.website') }}</a>
    @endif
    <form method="post" action="{{ url('/demo/'.$demo->product.'/app') }}">
        @csrf
        <button type="submit">{{ __('demo.enter.button') }}</button>
    </form>
    @if ($others->isNotEmpty())
        <p class="others">{{ $whole ? __('demo.enter.inside') : __('demo.enter.others') }}
            @foreach ($others as $other)
                <a href="{{ url('/demo/'.$other->product) }}">{{ $other->organization->displayName() }}</a>
            @endforeach
        </p>
    @endif
    <a class="link" href="{{ url('/') }}">{{ __('demo.back') }}</a>
@endsection
