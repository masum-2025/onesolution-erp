@include('edu_website::blocks.title', ['eyebrow' => 'admission'])
<div class="admit">
    <div class="prose">{{ $text($data['body'] ?? null) }}</div>
    @if (! empty($data['deadline']))
        <div class="deadline">@include('edu_website::icon', ['name' => 'calendar']) {{ __('edu_website::public.deadline', [], $locale) }}: {{ $date($data['deadline']) }}</div>
    @endif
    @if (($extra['apply'] ?? false) || (! empty($data['button_url']) && $text($data['button_label'] ?? null) !== ''))
        <p class="more">
            {{-- EDU-3b: the site's own online admission form, while a round takes applications. --}}
            @if ($extra['apply'] ?? false)
                <a class="btn" href="{{ $base }}/apply?lang={{ $locale }}">{{ __('edu_website::public.apply_online', [], $locale) }} @include('edu_website::icon', ['name' => 'arrow'])</a>
            @endif
            @if (! empty($data['button_url']) && $text($data['button_label'] ?? null) !== '')
                <a class="btn" href="{{ $data['button_url'] }}">{{ $text($data['button_label'] ?? null) }} @include('edu_website::icon', ['name' => 'arrow'])</a>
            @endif
        </p>
    @endif
</div>
