<form method="post" action="{{ url('/demo/'.$demo->product.'/app') }}">
    @csrf
    <input type="hidden" name="person" value="{{ $person->id }}">
    <button type="submit" class="person">
        <strong>{{ $person->label() }}</strong>
        @if (filled($hint = $person->hint()))<small>{{ $hint }}</small>@endif
    </button>
</form>
