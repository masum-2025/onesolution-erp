<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>@yield('title')</title>
<style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    :root { --ink:#1b2333; --muted:#5b6475; --line:#d9dee8; --bg:#f4f6fa; --card:#fff; --blue:#2B4C9B; }
    @media (prefers-color-scheme: dark) { :root { --ink:#e8ebf2; --muted:#a3abbb; --line:#2c3445; --bg:#121722; --card:#1a2130; --blue:#7f9ce6; } }
    * { box-sizing: border-box; }
    body { margin: 0; min-block-size: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--ink); font: 16px/1.55 system-ui, "Hind Siliguri", sans-serif; }
    .card { inline-size: 100%; max-inline-size: 460px; background: var(--card); border: 1px solid var(--line); border-radius: 18px; padding: 28px; }
    h1 { margin: 0 0 8px; font-size: 1.4rem; }
    p { margin: 0 0 16px; color: var(--muted); }
    .tag { display: inline-block; margin-block-end: 12px; padding: 2px 10px; border-radius: 99px; background: color-mix(in srgb, var(--blue) 14%, transparent); color: var(--blue); font-size: .85rem; font-weight: 600; }
    button, .btn { display: block; inline-size: 100%; padding: 12px 16px; border: 0; border-radius: 12px; background: var(--blue); color: #fff; font: inherit; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; }
    .btn.second { margin-block-end: 12px; background: transparent; color: var(--blue); box-shadow: inset 0 0 0 1.5px var(--blue); }
    .link { display: block; margin-block-start: 12px; text-align: center; color: var(--blue); }
    .others { margin: 18px 0 0; display: flex; flex-wrap: wrap; gap: 4px 12px; justify-content: center; }
    .others a { color: var(--blue); }
    ul { margin: 0 0 18px; padding-inline-start: 20px; color: var(--muted); }
    .as { margin: 18px 0 8px; font-weight: 600; color: var(--ink); }
    .people { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 8px; }
    button.person { padding: 10px 12px; text-align: start; background: transparent; color: var(--ink); box-shadow: inset 0 0 0 1.5px var(--line); font-weight: 400; }
    button.person:hover, button.person:focus-visible { box-shadow: inset 0 0 0 1.5px var(--blue); }
    button.person strong { display: block; color: var(--blue); }
    button.person small { display: block; color: var(--muted); font-size: .8rem; line-height: 1.35; }
    .more { margin-block-start: 8px; }
    .more summary { cursor: pointer; color: var(--blue); padding: 6px 0; }
</style>
</head>
<body>
<main class="card">
@yield('body')
</main>
</body>
</html>
