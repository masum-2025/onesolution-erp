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
        <button type="submit">{{ $people->isEmpty() ? __('demo.enter.button') : __('demo.enter.as_owner') }}</button>
    </form>
    @if ($people->isNotEmpty())
        {{-- SHOW-5h: one button per role; the first few at once, the rest under "More". --}}
        <p class="as">{{ __('demo.enter.as') }}</p>
        <div class="people">
            @foreach ($people->take($atOnce) as $person)
                @include('demo.person', ['person' => $person])
            @endforeach
        </div>
        @if ($people->count() > $atOnce)
            <details class="more">
                <summary>{{ __('demo.enter.more') }}</summary>
                <div class="people">
                    @foreach ($people->slice($atOnce) as $person)
                        @include('demo.person', ['person' => $person])
                    @endforeach
                </div>
            </details>
        @endif
    @endif
    @if ($others->isNotEmpty())
        <p class="others">{{ $whole ? __('demo.enter.inside') : __('demo.enter.others') }}
            @foreach ($others as $other)
                <a href="{{ url('/demo/'.$other->product) }}">{{ $other->organization->displayName() }}</a>
            @endforeach
        </p>
    @endif
    <a class="link" href="{{ url('/') }}">{{ __('demo.back') }}</a>
@endsection
