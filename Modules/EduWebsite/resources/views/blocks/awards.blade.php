{{-- The wall of fame (EDU-16): the newest awards Recognition put on the website, each agreed to by the person or guardian. --}}
@include('edu_website::blocks.title', ['eyebrow' => 'awards'])
@if (! count($extra['awards']))
    <p class="muted note">{{ __('edu_website::public.no_awards', [], $locale) }}</p>
@else
    <div class="cards people awards">
        @foreach ($extra['awards'] as $award)
            <div class="card">
                <span class="mono" aria-hidden="true">{{ mb_strtoupper(mb_substr($award['name'], 0, 1)) }}</span>
                <h3>{{ $award['name'] }}</h3>
                <div><b>{{ $text($award['title']) }}</b></div>
                @if ($award['type'] !== null && $text($award['type']) !== '')
                    <div class="muted">{{ $text($award['type']) }}</div>
                @endif
                <div class="muted">{{ $date($award['on']) }}</div>
            </div>
        @endforeach
    </div>
@endif
