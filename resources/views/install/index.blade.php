@php
    $base = rtrim(request()->getBasePath(), '/');
    $error = fn (string $field) => $errors[$field][0] ?? null;
    $field = function (string $name, string $type = 'text', array $extra = []) use ($error, $values) {
        return ['name' => $name, 'type' => $type, 'value' => in_array($type, ['password', 'file'], true) ? '' : ($values[$name] ?? ''), 'error' => $error($name)] + $extra;
    };
    // Errors with no field on the page (e.g. an unknown field) are listed at the top.
    $loose = collect(array_diff_key($errors, \App\Platform\Install\InstallSettings::rules() + ['token' => 1, 'install' => 1]))->flatten()->all();
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ __('install.title') }}</title>
<style>
    :root { --ink:#1b2333; --muted:#5b6475; --line:#d9dee8; --bg:#f4f6fa; --card:#fff; --blue:#2B4C9B; --red:#DD5144; --green:#23A562; --warn:#9a6700; }
    @media (prefers-color-scheme: dark) { :root { --ink:#e8ebf2; --muted:#a3abbb; --line:#2c3445; --bg:#121722; --card:#1a2130; --blue:#7f9ce6; --red:#f08074; --green:#4cc585; --warn:#e3b341; } }
    * { box-sizing: border-box; }
    body { margin:0; background:var(--bg); color:var(--ink); font:16px/1.55 'Hind Siliguri', system-ui, -apple-system, 'Segoe UI', sans-serif; }
    .wrap { max-inline-size: 760px; margin-inline: auto; padding: 24px 16px 64px; }
    .band { display:flex; block-size:6px; } .band i { flex:1; } .band i:nth-child(1){background:#2B4C9B} .band i:nth-child(2){background:#DD5144} .band i:nth-child(3){background:#23A562}
    header { text-align:center; padding-block: 8px 20px; }
    header img { inline-size: 168px; max-inline-size: 60%; block-size:auto; background:#fff; border-radius:16px; padding:10px 14px; }
    h1 { font-size:1.5rem; margin: 14px 0 4px; } .sub { color:var(--muted); margin:0; }
    .lang { margin-block-start: 10px; font-size:.9rem; } .lang a { color:var(--blue); margin-inline: 6px; }
    section { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:18px 16px; margin-block-end:16px; }
    h2 { font-size:1.1rem; margin:0 0 12px; display:flex; gap:10px; align-items:center; }
    h2 b { inline-size:28px; block-size:28px; border-radius:50%; background:var(--blue); color:#fff; display:inline-grid; place-items:center; font-size:.9rem; flex:none; }
    .grid { display:grid; gap:12px; } @media (min-width: 620px) { .grid.two { grid-template-columns: 1fr 1fr; } }
    label { display:block; font-weight:600; font-size:.95rem; margin-block-end:4px; }
    input[type=text], input[type=url], input[type=email], input[type=password], input[type=number], select { inline-size:100%; padding:10px 12px; border:1px solid var(--line); border-radius:10px; background:var(--bg); color:var(--ink); font:inherit; }
    input[type=color] { inline-size:64px; block-size:40px; border:1px solid var(--line); border-radius:10px; background:var(--bg); padding:2px; }
    input:focus, select:focus { outline: 3px solid color-mix(in srgb, var(--blue) 35%, transparent); border-color: var(--blue); }
    .hint { color:var(--muted); font-size:.85rem; margin:4px 0 0; } .err { color:var(--red); font-size:.9rem; margin:4px 0 0; font-weight:600; }
    .checks { list-style:none; padding:0; margin:0; display:grid; gap:6px; } @media (min-width:620px){ .checks { grid-template-columns:1fr 1fr; } }
    .checks li { display:flex; gap:8px; align-items:baseline; } .ok { color:var(--green); font-weight:700; } .bad { color:var(--red); font-weight:700; } .soft { color:var(--warn); font-weight:700; }
    .box { border-radius:12px; padding:12px 14px; margin-block-end:16px; border:1px solid; }
    .box.error { border-color:var(--red); background: color-mix(in srgb, var(--red) 10%, transparent); }
    .box.good { border-color:var(--green); background: color-mix(in srgb, var(--green) 10%, transparent); }
    code { background:var(--bg); border:1px solid var(--line); border-radius:6px; padding:1px 6px; font-size:.9em; overflow-wrap:anywhere; }
    .actions { display:flex; flex-wrap:wrap; gap:10px; }
    button, .btn { border:0; border-radius:10px; padding:12px 18px; font:inherit; font-weight:700; cursor:pointer; text-decoration:none; display:inline-block; }
    .primary { background:var(--blue); color:#fff; } .secondary { background:transparent; color:var(--blue); border:2px solid var(--blue); }
    details summary { cursor:pointer; font-weight:700; } .check-row { display:flex; gap:8px; align-items:flex-start; } .check-row input { margin-block-start:5px; }
    pre { white-space:pre-wrap; overflow-wrap:anywhere; background:var(--bg); border:1px solid var(--line); border-radius:10px; padding:10px; font-size:.85rem; }
</style>
</head>
<body>
<div class="band" aria-hidden="true"><i></i><i></i><i></i></div>
<div class="wrap">
    <header>
        <img src="{{ $base }}/brand/house/logo.png" alt="One Solutions" width="168" height="105">
        <h1>{{ __('install.title') }}</h1>
        <p class="sub">{{ __('install.subtitle') }}</p>
        @unless ($done)
            <p class="lang"><a href="{{ $base }}/install?lang=bn" lang="bn">বাংলা</a>|<a href="{{ $base }}/install?lang=en" lang="en">English</a></p>
        @endunless
    </header>

@if ($done)
    <div class="box good" role="status">
        <h2>{{ __('install.done.title') }}</h2>
        <p>{{ __('install.done.login', ['email' => $done['email'], 'url' => $done['url']]) }}</p>
        <p><a class="btn primary" href="{{ $done['url'] }}/login">{{ __('install.done.open') }}</a></p>
    </div>
    <section>
        <h2>{{ __('install.done.next') }}</h2>
        <p>{{ __('install.done.cron') }}</p>
        <pre>* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</pre>
        <p>{{ __('install.done.queue') }}</p>
        <pre>* * * * * cd {{ base_path() }} &amp;&amp; php artisan queue:work --stop-when-empty --max-time=55 &gt;&gt; /dev/null 2&gt;&amp;1</pre>
        <p class="hint">{{ __('install.done.locked') }}</p>
    </section>
@else
    @if ($errors['install'] ?? null)
        <div class="box error" role="alert">{{ $errors['install'][0] }}</div>
    @elseif ($errors !== [])
        <div class="box error" role="alert">{{ __('install.errors.fix_below') }}
            @foreach ($loose as $message)<br>{{ $message }}@endforeach
        </div>
    @endif
    @if ($notice)
        <div class="box good" role="status">{{ $notice }}</div>
    @endif

    <section>
        <h2><b>1</b>{{ __('install.sections.server') }}</h2>
        <ul class="checks">
            @foreach ($checks as $check)
                <li>
                    <span class="{{ $check['ok'] ? 'ok' : ($check['required'] ? 'bad' : 'soft') }}" aria-hidden="true">{{ $check['ok'] ? '✓' : ($check['required'] ? '✗' : '!') }}</span>
                    <span>{{ __('install.checks.'.$check['key']) }}: <code>{{ $check['label'] }}</code>
                        @unless ($check['ok'])<br><small class="hint">{{ __('install.fix.'.$check['key']) }}</small>@endunless
                    </span>
                </li>
            @endforeach
        </ul>
        @unless ($ready)<p class="err">{{ __('install.errors.requirements') }}</p>@endunless
    </section>

    <form method="post" action="{{ $base }}/install" enctype="multipart/form-data" novalidate>
        <section>
            <h2><b>2</b>{{ __('install.sections.token') }}</h2>
            <p class="hint">{{ __('install.hints.token') }} <code>{{ $tokenFile }}</code></p>
            @include('install.field', ['f' => $field('token', 'password', ['autocomplete' => 'off', 'required' => true])])
        </section>

        <section>
            <h2><b>3</b>{{ __('install.sections.site') }}</h2>
            <div class="grid two">
                @include('install.field', ['f' => $field('app_url', 'url', ['required' => true, 'hint' => __('install.hints.app_url')])])
                @include('install.field', ['f' => $field('locale', 'select', ['options' => ['bn' => 'বাংলা', 'en' => 'English']])])
                @include('install.field', ['f' => $field('app_env', 'select', ['options' => ['production' => __('install.options.production'), 'local' => __('install.options.local')], 'hint' => __('install.hints.app_env')])])
            </div>
        </section>

        <section>
            <h2><b>4</b>{{ __('install.sections.database') }}</h2>
            <p class="hint">{{ __('install.hints.database') }}</p>
            <div class="grid two">
                @include('install.field', ['f' => $field('db_driver', 'select', ['options' => ['mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL']])])
                @include('install.field', ['f' => $field('db_host', 'text', ['required' => true])])
                @include('install.field', ['f' => $field('db_port', 'number', ['hint' => __('install.hints.db_port')])])
                @include('install.field', ['f' => $field('db_database', 'text', ['required' => true])])
                @include('install.field', ['f' => $field('db_username', 'text', ['required' => true, 'autocomplete' => 'off'])])
                @include('install.field', ['f' => $field('db_password', 'password', ['autocomplete' => 'new-password'])])
            </div>
        </section>

        <section>
            <h2><b>5</b>{{ __('install.sections.services') }}</h2>
            @include('install.field', ['f' => $field('services', 'select', ['options' => ['basic' => __('install.options.basic'), 'redis' => __('install.options.redis')], 'hint' => __('install.hints.services')])])
            <details @if (($values['services'] ?? '') === 'redis' || $error('redis_host')) open @endif>
                <summary>{{ __('install.sections.redis') }}</summary>
                <div class="grid two">
                    @include('install.field', ['f' => $field('redis_host')])
                    @include('install.field', ['f' => $field('redis_port', 'number')])
                    @include('install.field', ['f' => $field('redis_password', 'password', ['autocomplete' => 'new-password'])])
                </div>
            </details>
            <div class="actions" style="margin-block-start:14px">
                <button class="secondary" type="submit" name="action" value="check">{{ __('install.actions.check') }}</button>
            </div>
        </section>

        <section>
            <h2><b>6</b>{{ __('install.sections.mail') }}</h2>
            <details @if (($values['mail_host'] ?? '') !== '' || $error('mail_from')) open @endif>
                <summary>{{ __('install.hints.mail') }}</summary>
                <div class="grid two">
                    @include('install.field', ['f' => $field('mail_host')])
                    @include('install.field', ['f' => $field('mail_port', 'number')])
                    @include('install.field', ['f' => $field('mail_username', 'text', ['autocomplete' => 'off'])])
                    @include('install.field', ['f' => $field('mail_password', 'password', ['autocomplete' => 'new-password'])])
                    @include('install.field', ['f' => $field('mail_from', 'email')])
                </div>
            </details>
        </section>

        <section>
            <h2><b>7</b>{{ __('install.sections.brand') }}</h2>
            <p class="hint">{{ __('install.hints.brand') }}</p>
            <div class="grid two">
                @include('install.field', ['f' => $field('brand_name', 'text', ['required' => true])])
                @include('install.field', ['f' => $field('support_email', 'email')])
                @include('install.field', ['f' => $field('brand_color', 'color')])
                @include('install.field', ['f' => $field('logo', 'file', ['accept' => 'image/png,image/jpeg,image/webp', 'hint' => __('install.hints.logo')])])
            </div>
        </section>

        <section>
            <h2><b>8</b>{{ __('install.sections.owner') }}</h2>
            <p class="hint">{{ __('install.hints.owner') }}</p>
            <div class="grid two">
                @include('install.field', ['f' => $field('owner_name', 'text', ['required' => true, 'autocomplete' => 'name'])])
                @include('install.field', ['f' => $field('owner_email', 'email', ['required' => true, 'autocomplete' => 'email'])])
                @include('install.field', ['f' => $field('owner_password', 'password', ['required' => true, 'autocomplete' => 'new-password', 'hint' => __('install.hints.owner_password')])])
                @include('install.field', ['f' => $field('owner_password_confirmation', 'password', ['required' => true, 'autocomplete' => 'new-password'])])
            </div>
            <div class="check-row" style="margin-block-start:12px">
                <input type="hidden" name="website_first" value="0">
                <input type="checkbox" id="website_first" name="website_first" value="1" @checked($values['website_first'] ?? true)>
                <label for="website_first">{{ __('install.fields.website_first') }}<br><small class="hint">{{ __('install.hints.website_first') }}</small></label>
            </div>
            <fieldset style="margin-block-start:12px;border:0;padding:0">
                <legend>{{ __('install.fields.website_sectors') }}</legend>
                <small class="hint">{{ __('install.hints.website_sectors') }}</small>
                @php($catalog = \App\Platform\Packaging\SectorCatalog::fromDataFile())
                @foreach ($catalog->groups() as $group => $categories)
                    <div class="check-row" style="margin-block-start:8px">
                        <input type="checkbox" id="sector_{{ $group }}" name="website_sectors[]" value="{{ $group }}" @checked(in_array($group, (array) ($values['website_sectors'] ?? null) ?: array_keys($catalog->groups()), true))>
                        <label for="sector_{{ $group }}">{{ $catalog->groupLabel($group) }}<br><small class="hint">{{ implode(', ', array_map(fn ($key) => $catalog->get($key)->label(), $categories)) }}</small></label>
                    </div>
                @endforeach
            </fieldset>
            <div class="check-row" style="margin-block-start:12px">
                <input type="checkbox" id="demo" name="demo" value="1" @checked($values['demo'] ?? false)>
                <label for="demo">{{ __('install.fields.demo') }}<br><small class="hint">{{ __('install.hints.demo') }}</small></label>
            </div>
        </section>

        <div class="actions">
            <button class="primary" type="submit" name="action" value="install" @disabled(! $ready)>{{ __('install.actions.install') }}</button>
        </div>
        <p class="hint">{{ __('install.hints.wait') }}</p>
    </form>
@endif
</div>
</body>
</html>
