{{-- One installer field: label, input, hint and error. $f comes from the page's $field(). --}}
@php($id = 'f-'.$f['name'])
<div>
    <label for="{{ $id }}">{{ __('install.fields.'.$f['name']) }}@if ($f['required'] ?? false) <span aria-hidden="true">*</span>@endif</label>
    @if ($f['type'] === 'select')
        <select id="{{ $id }}" name="{{ $f['name'] }}" @if ($f['error']) aria-invalid="true" aria-describedby="{{ $id }}-e" @endif>
            @foreach ($f['options'] as $key => $label)
                <option value="{{ $key }}" @selected((string) $f['value'] === (string) $key)>{{ $label }}</option>
            @endforeach
        </select>
    @else
        <input id="{{ $id }}" type="{{ $f['type'] }}" name="{{ $f['name'] }}"
            @unless (in_array($f['type'], ['password', 'file'], true)) value="{{ $f['type'] === 'color' ? ($f['value'] ?: '#2B4C9B') : $f['value'] }}" @endunless
            @isset($f['autocomplete']) autocomplete="{{ $f['autocomplete'] }}" @endisset
            @isset($f['accept']) accept="{{ $f['accept'] }}" @endisset
            @if ($f['required'] ?? false) required @endif
            @if ($f['error']) aria-invalid="true" aria-describedby="{{ $id }}-e" @endif>
    @endif
    @isset($f['hint'])<p class="hint">{{ $f['hint'] }}</p>@endisset
    @if ($f['error'])<p class="err" id="{{ $id }}-e">{{ $f['error'] }}</p>@endif
</div>
