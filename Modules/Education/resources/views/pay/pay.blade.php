@extends('education::pay.layout')
@section('title', $ui('title', ['number' => $number]))
@section('body')
    <h1>{{ $company }}</h1>
    <p class="muted">{{ $ui('application', ['number' => $number, 'name' => $name]) }}</p>

    @if ($outcome === 'paid')
        <p class="note ok" role="status">{{ $ui('paid') }}</p>
    @elseif ($outcome === 'checking')
        <p class="note warn" role="status">{{ $ui('checking') }}</p>
    @elseif ($outcome === 'failed')
        <p class="note bad" role="status">{{ $ui('failed') }}</p>
    @endif
    @if ($error)
        <p class="note bad" role="alert">{{ $error }}</p>
    @endif

    @if ($amount)
        <dl>
            <dt class="now">{{ $ui('fee') }}</dt><dd class="now">{{ $amount }}</dd>
        </dl>
        <form method="post" action="{{ $action }}">
            <button type="submit">{{ $ui('button', ['amount' => $amount]) }}</button>
        </form>
    @elseif ($outcome !== 'paid')
        <p class="muted">{{ $ui('nothing') }}</p>
    @endif
@endsection
