@php
    $ui = fn (string $key, array $replace = []) => __("edu_website::public.{$key}", $replace, $locale);
    $step = $apply['step'];
    $errors = $apply['errors'] ?? [];
    $old = $apply['old'] ?? [];
    $value = fn (string $field) => is_string($old[$field] ?? null) ? $old[$field] : '';
    $error = fn (string $field) => $errors[$field][0] ?? null;
    $home = $base === '' ? '' : $base;
    $lang = '?lang='.$locale;
@endphp
@extends('edu_website::layout', ['pageTitle' => $ui('apply_title')])

@section('content')
    <section class="block">
        <div class="wrap">
            <div class="head">
                <span class="eyebrow">{{ $ui('eyebrow_admission') }}</span>
                <h1 class="title">{{ $step === 'status' ? $ui('apply_status_title') : $ui('apply_title') }}</h1>
                <span class="line" aria-hidden="true"></span>
            </div>

            <div class="enquiry apply">
                @if (! empty($apply['alert']))
                    <p class="enquiry-alert" role="alert">{{ $apply['alert'] }}</p>
                @endif

                {{-- The rounds taking applications now. --}}
                @if ($step === 'rounds')
                    @forelse ($apply['rounds'] as $round)
                        <article class="enquiry-form apply-round">
                            <h2>{{ $text($round['name']) }}</h2>
                            <p class="muted">{{ $text($round['level']) }} · {{ $text($round['session']) }}</p>
                            <p>{{ $ui('apply_dates', ['from' => $date($round['opens_on']), 'to' => $date($round['closes_on'])]) }}</p>
                            @if ($round['full'])
                                <p class="muted">{{ $ui('apply_full') }}</p>
                            @endif
                            <a class="btn" href="{{ $home }}/apply?round={{ $round['id'] }}&lang={{ $locale }}">{{ $ui('apply_start') }} @include('edu_website::icon', ['name' => 'arrow'])</a>
                        </article>
                    @empty
                        <div class="enquiry-done" role="status">
                            <h3>{{ $ui('apply_none') }}</h3>
                            <p>{{ $ui('apply_none_text') }}</p>
                        </div>
                    @endforelse
                    <p class="apply-link"><a href="{{ $home }}/apply/status{{ $lang }}">{{ $ui('apply_check_status') }}</a></p>
                @endif

                {{-- The form of one round. --}}
                @if ($step === 'form')
                    @php $round = $apply['round']; @endphp
                    <div class="apply-about">
                        <h2>{{ $text($round['name']) }}</h2>
                        <p class="muted">{{ $text($round['level']) }} · {{ $text($round['session']) }} · {{ $ui('apply_dates', ['from' => $date($round['opens_on']), 'to' => $date($round['closes_on'])]) }}</p>
                        @if ($round['test_on'])<p>{{ $ui('apply_test_on', ['date' => $date($round['test_on'])]) }}</p>@endif
                        @if ($apply['fee'])<p>{{ $ui('apply_fee', ['amount' => $apply['fee']]) }}</p>@endif
                        @if ($round['full'])<p class="muted">{{ $ui('apply_full') }}</p>@endif
                        @if ($text($round['instructions']) !== '')<p class="prose">{{ $text($round['instructions']) }}</p>@endif
                    </div>
                    <form class="enquiry-form" method="post" action="{{ $home }}/apply" enctype="multipart/form-data" novalidate>
                        @if (! empty($errors['form']))
                            <p class="enquiry-alert" role="alert">{{ $errors['form'][0] }}</p>
                        @elseif ($errors !== [])
                            <p class="enquiry-alert" role="alert">{{ $ui('apply_fix') }}</p>
                        @endif
                        <input type="hidden" name="t" value="{{ $apply['token'] }}">
                        <input type="hidden" name="round_id" value="{{ $round['id'] }}">
                        <input type="hidden" name="lang" value="{{ $locale }}">
                        <div class="hp" aria-hidden="true">
                            <label for="apply-website">Website</label>
                            <input id="apply-website" type="text" name="website" tabindex="-1" autocomplete="off">
                        </div>

                        <h3>{{ $ui('apply_child') }}</h3>
                        <div class="fields">
                            <label class="field">
                                <span>{{ $ui('apply_name') }}</span>
                                <input name="name" value="{{ $value('name') }}" maxlength="150" required autocomplete="off" @if ($error('name')) aria-invalid="true" @endif>
                                @if ($error('name'))<small class="err">{{ $error('name') }}</small>@endif
                            </label>
                            <label class="field">
                                <span>{{ $ui('apply_name_local') }} <em>{{ $ui('optional') }}</em></span>
                                <input name="name_local" value="{{ $value('name_local') }}" maxlength="150" autocomplete="off">
                                @if ($error('name_local'))<small class="err">{{ $error('name_local') }}</small>@endif
                            </label>
                            @if (count($apply['form']['genders']))
                                <label class="field">
                                    <span>{{ $ui('apply_gender') }} <em>{{ $ui('optional') }}</em></span>
                                    <select name="gender" @if ($error('gender')) aria-invalid="true" @endif>
                                        <option value=""></option>
                                        @foreach ($apply['form']['genders'] as $item)
                                            <option value="{{ $item['key'] }}" @selected($value('gender') === $item['key'])>{{ $text($item['name']) }}</option>
                                        @endforeach
                                    </select>
                                    @if ($error('gender'))<small class="err">{{ $error('gender') }}</small>@endif
                                </label>
                            @endif
                            <label class="field">
                                <span>{{ $ui('apply_birth') }} <em>{{ $ui('optional') }}</em></span>
                                <input type="date" name="date_of_birth" value="{{ $value('date_of_birth') }}" max="{{ $today }}" @if ($error('date_of_birth')) aria-invalid="true" @endif>
                                @if ($error('date_of_birth'))<small class="err">{{ $error('date_of_birth') }}</small>@endif
                            </label>
                            <label class="field wide">
                                <span>{{ $ui('apply_previous') }} <em>{{ $ui('optional') }}</em></span>
                                <input name="previous_school" value="{{ $value('previous_school') }}" maxlength="150">
                                @if ($error('previous_school'))<small class="err">{{ $error('previous_school') }}</small>@endif
                            </label>
                        </div>

                        <h3>{{ $ui('apply_guardian') }}</h3>
                        <div class="fields">
                            <label class="field">
                                <span>{{ $ui('enquiry_guardian') }}</span>
                                <input name="guardian_name" value="{{ $value('guardian_name') }}" maxlength="150" required autocomplete="name" @if ($error('guardian_name')) aria-invalid="true" @endif>
                                @if ($error('guardian_name'))<small class="err">{{ $error('guardian_name') }}</small>@endif
                            </label>
                            <label class="field">
                                <span>{{ $ui('apply_relation') }}</span>
                                <select name="relation" required @if ($error('relation')) aria-invalid="true" @endif>
                                    @foreach ($apply['form']['relations'] as $item)
                                        <option value="{{ $item['key'] }}" @selected($value('relation') === $item['key'])>{{ $text($item['name']) }}</option>
                                    @endforeach
                                </select>
                                @if ($error('relation'))<small class="err">{{ $error('relation') }}</small>@endif
                            </label>
                            <label class="field">
                                <span>{{ $ui('enquiry_phone') }}</span>
                                <input name="phone" value="{{ $value('phone') }}" maxlength="30" required inputmode="tel" autocomplete="tel" dir="ltr" placeholder="01XXXXXXXXX" @if ($error('phone')) aria-invalid="true" @endif>
                                @if ($error('phone'))<small class="err">{{ $error('phone') }}</small>@endif
                            </label>
                            <label class="field">
                                <span>{{ $ui('apply_email') }} <em>{{ $ui('optional') }}</em></span>
                                <input type="email" name="email" value="{{ $value('email') }}" maxlength="190" autocomplete="email" dir="ltr" @if ($error('email')) aria-invalid="true" @endif>
                                @if ($error('email'))<small class="err">{{ $error('email') }}</small>@endif
                            </label>
                        </div>

                        {{-- The school's own questions. --}}
                        @if (count($apply['form']['fields']))
                            <h3>{{ $ui('apply_more') }}</h3>
                            <div class="fields">
                                @foreach ($apply['form']['fields'] as $field)
                                    @php
                                        $name = 'extra['.$field['key'].']';
                                        $given = $old['extra'][$field['key']] ?? null;
                                        $fieldError = $error('extra.'.$field['key']) ?? $error('applicant.extra.'.$field['key']);
                                    @endphp
                                    <label class="field @if (in_array($field['type'], ['long_text', 'multi_choice'], true)) wide @endif">
                                        <span>{{ $text($field['label']) }} @unless ($field['is_required'])<em>{{ $ui('optional') }}</em>@endunless</span>
                                        @switch($field['type'])
                                            @case('long_text')
                                                <textarea name="{{ $name }}" rows="3" maxlength="2000">{{ is_string($given) ? $given : '' }}</textarea>
                                                @break
                                            @case('number')
                                                <input name="{{ $name }}" value="{{ is_string($given) ? $given : '' }}" inputmode="decimal" dir="ltr">
                                                @break
                                            @case('date')
                                                <input type="date" name="{{ $name }}" value="{{ is_string($given) ? $given : '' }}">
                                                @break
                                            @case('choice')
                                                <select name="{{ $name }}">
                                                    <option value=""></option>
                                                    @foreach ($field['options'] ?? [] as $option)
                                                        <option value="{{ $option['value'] }}" @selected($given === $option['value'])>{{ $text($option['label'] ?? null) ?: $option['value'] }}</option>
                                                    @endforeach
                                                </select>
                                                @break
                                            @case('multi_choice')
                                                <span class="apply-choices">
                                                    @foreach ($field['options'] ?? [] as $option)
                                                        <label><input type="checkbox" name="{{ $name }}[]" value="{{ $option['value'] }}" @checked(is_array($given) && in_array($option['value'], $given, true))> {{ $text($option['label'] ?? null) ?: $option['value'] }}</label>
                                                    @endforeach
                                                </span>
                                                @break
                                            @case('yes_no')
                                                <select name="{{ $name }}">
                                                    <option value=""></option>
                                                    <option value="1" @selected($given === '1')>{{ $ui('yes') }}</option>
                                                    <option value="0" @selected($given === '0')>{{ $ui('no') }}</option>
                                                </select>
                                                @break
                                            @default
                                                <input name="{{ $name }}" value="{{ is_string($given) ? $given : '' }}" maxlength="250">
                                        @endswitch
                                        @if ($fieldError)<small class="err">{{ $fieldError }}</small>@endif
                                    </label>
                                @endforeach
                            </div>
                        @endif

                        {{-- Photo and papers (sent again if the form comes back). --}}
                        @if ($round['photo_required'] || count($round['documents']))
                            <h3>{{ $ui('apply_papers') }}</h3>
                            <p class="muted">{{ $ui('apply_papers_hint', ['kb' => intdiv(\Modules\Education\Services\AdmissionIntake::PAPER_KB, 1024)]) }}</p>
                            <div class="fields">
                                @if ($round['photo_required'])
                                    <label class="field">
                                        <span>{{ $ui('apply_photo') }}</span>
                                        <input type="file" name="files[photo]" accept="image/jpeg,image/png" required @if ($error('files.photo')) aria-invalid="true" @endif>
                                        @if ($error('files.photo'))<small class="err">{{ $error('files.photo') }}</small>@endif
                                    </label>
                                @endif
                                @foreach ($round['documents'] as $paper)
                                    <label class="field">
                                        <span>{{ $text($paper['name']) }} @unless ($paper['required'])<em>{{ $ui('optional') }}</em>@endunless</span>
                                        <input type="file" name="files[{{ $paper['key'] }}]" accept="image/jpeg,image/png,application/pdf" @if ($paper['required']) required @endif @if ($error('files.'.$paper['key'])) aria-invalid="true" @endif>
                                        @if ($error('files.'.$paper['key']))<small class="err">{{ $error('files.'.$paper['key']) }}</small>@endif
                                    </label>
                                @endforeach
                            </div>
                        @endif

                        <div class="enquiry-actions">
                            <button class="btn" type="submit">{{ $ui('apply_send') }} @include('edu_website::icon', ['name' => 'arrow'])</button>
                            <small class="muted">{{ $ui('apply_privacy') }}</small>
                        </div>
                    </form>
                @endif

                {{-- The SMS code. --}}
                @if ($step === 'code')
                    <form class="enquiry-form" method="post" action="{{ $home }}/apply/confirm" novalidate>
                        <p>{{ $ui('apply_code_text', ['number' => $apply['number']]) }}</p>
                        <input type="hidden" name="number" value="{{ $apply['number'] }}">
                        <input type="hidden" name="lang" value="{{ $locale }}">
                        <div class="fields">
                            <label class="field">
                                <span>{{ $ui('apply_code') }}</span>
                                <input name="code" maxlength="12" required inputmode="numeric" autocomplete="one-time-code" dir="ltr" @if ($error('code')) aria-invalid="true" @endif>
                                @if ($error('code'))<small class="err">{{ $error('code') }}</small>@endif
                            </label>
                        </div>
                        <div class="enquiry-actions">
                            <button class="btn" type="submit">{{ $ui('apply_confirm') }}</button>
                        </div>
                    </form>
                @endif

                {{-- Sent. --}}
                @if ($step === 'done')
                    <div class="enquiry-done" role="status">
                        <span class="tile">@include('edu_website::icon', ['name' => 'check'])</span>
                        <h3>{{ $ui('apply_done') }}</h3>
                        @if ($apply['number'])
                            <p>{{ $ui('apply_number', ['number' => $apply['number']]) }}</p>
                            @if ($apply['waiting'] ?? false)<p>{{ $ui('apply_waiting') }}</p>@endif
                            @if ($apply['fee'] ?? null)<p>{{ $ui('apply_fee_next', ['amount' => $apply['fee']]) }}</p>@endif
                        @else
                            <p>{{ $ui('enquiry_thanks') }}</p>
                        @endif
                        <p><a href="{{ $home }}/apply/status{{ $lang }}">{{ $ui('apply_check_status') }}</a></p>
                    </div>
                @endif

                {{-- The applicant's own application. --}}
                @if ($step === 'status')
                    @if ($apply['found'] ?? null)
                        @php $found = $apply['found']; @endphp
                        <div class="enquiry-form apply-status" role="status">
                            <h2>{{ $found['name'] }}</h2>
                            <dl>
                                <dt>{{ $ui('apply_number_label') }}</dt><dd dir="ltr">{{ $found['number'] }}</dd>
                                <dt>{{ $ui('apply_round') }}</dt><dd>{{ $found['round'] }} · {{ $found['level'] }}</dd>
                                <dt>{{ $ui('apply_state') }}</dt><dd><strong>{{ __('education::education.admission_status.'.$found['status'], [], $locale) }}</strong></dd>
                                @if ($found['test_on'])<dt>{{ $ui('apply_test') }}</dt><dd>{{ $date($found['test_on']) }}</dd>@endif
                                @if ($found['fee_due'])<dt>{{ $ui('apply_fee_due') }}</dt><dd>{{ $found['fee_due'] }}</dd>@endif
                            </dl>
                            @if ($found['pay_url'])
                                <a class="btn" href="{{ $found['pay_url'] }}" rel="nofollow">{{ $ui('apply_pay', ['amount' => $found['fee_due']]) }}</a>
                            @elseif ($found['fee_due'])
                                <p class="muted">{{ $ui('apply_pay_office') }}</p>
                            @endif
                        </div>
                    @endif
                    <form class="enquiry-form" method="post" action="{{ $home }}/apply/status" novalidate>
                        @if ($apply['missing'] ?? false)
                            <p class="enquiry-alert" role="alert">{{ $ui('apply_status_missing') }}</p>
                        @endif
                        <input type="hidden" name="lang" value="{{ $locale }}">
                        <div class="fields">
                            <label class="field">
                                <span>{{ $ui('apply_number_label') }}</span>
                                <input name="number" value="{{ $value('number') }}" maxlength="40" required dir="ltr" autocomplete="off">
                            </label>
                            <label class="field">
                                <span>{{ $ui('enquiry_phone') }}</span>
                                <input name="phone" value="{{ $value('phone') }}" maxlength="30" required inputmode="tel" dir="ltr" placeholder="01XXXXXXXXX">
                            </label>
                        </div>
                        <div class="enquiry-actions">
                            <button class="btn" type="submit">{{ $ui('apply_check') }}</button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </section>
@endsection
