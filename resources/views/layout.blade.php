<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="color-scheme" content="light dark">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <style>
        :root {
            --page: #eef1f4; --sheet: #fff; --ink: #16202c; --muted: #566372; --rule: #d5dce3; --field: #7d8a98;
            --accent: #1d4ea8; --accent-ink: #fff; --danger: #a6281f; --ok: #1c6b45; --wait: #7a5200; --well: #f6f8fa;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --page: #0f151c; --sheet: #18212b; --ink: #e6ebf0; --muted: #9dabb9; --rule: #2d3945; --field: #6f7f8f;
                --accent: #8db4ff; --accent-ink: #0c1a33; --danger: #ff9a90; --ok: #7ed3a7; --wait: #e8bd6a; --well: #121a22;
            }
        }
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; background: var(--page); color: var(--ink); font: 1rem/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        a { color: var(--accent); }
        :focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
        h1, h2, p, dl, dd, ol, ul, pre { margin: 0; }
        h1 { font-size: 1.6rem; line-height: 1.25; letter-spacing: -.015em; text-wrap: balance; overflow-wrap: anywhere; }
        h2 { font-size: 1.05rem; line-height: 1.3; }
        ul, ol { padding: 0; list-style: none; }
        .wrap { max-width: 52rem; margin: 0 auto; padding: 1.5rem 1rem 4rem; }
        .bar { display: flex; flex-wrap: wrap; gap: .25rem 1.5rem; align-items: baseline; margin-bottom: 1.5rem; }
        .bar strong { margin-right: auto; }
        .bar a { color: var(--muted); text-decoration: none; padding: .25rem 0; }
        .bar a:hover { color: var(--ink); }
        .bar a[aria-current] { color: var(--ink); box-shadow: 0 2px 0 var(--accent); }
        .sheet { background: var(--sheet); border: 1px solid var(--rule); border-radius: 6px; }
        .part { padding: 1.5rem; }
        .part + .part { border-top: 1px solid var(--rule); }
        .part > h2 { margin-bottom: 1rem; }
        .muted { color: var(--muted); }
        .small { font-size: .875rem; }
        .status { font-weight: 600; font-size: .9375rem; }
        .status-pending, .status-approved, .status-executing { color: var(--wait); }
        .status-executed { color: var(--ok); }
        .status-rejected, .status-failed { color: var(--danger); }
        .status-expired, .status-cancelled { color: var(--muted); }
        .notice { padding: .75rem 1rem; margin-bottom: 1rem; border: 1px solid currentColor; border-radius: 6px; background: var(--sheet); }
        .notice.ok { color: var(--ok); } .notice.bad { color: var(--danger); }
        .list a { display: grid; grid-template-columns: 1fr auto; gap: .25rem 1.5rem; padding: 1rem 1.5rem; color: inherit; text-decoration: none; }
        .list li + li a { border-top: 1px solid var(--rule); }
        .list a:hover { background: var(--well); }
        .list .title { font-weight: 600; overflow-wrap: anywhere; }
        .list .side { text-align: right; }
        .facts { display: grid; grid-template-columns: minmax(7rem, max-content) 1fr; gap: .5rem 1.5rem; }
        .facts dt { color: var(--muted); }
        .facts dd { overflow-wrap: anywhere; }
        .args dt { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .875rem; overflow-wrap: anywhere; }
        .args dd { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .9375rem; white-space: pre-wrap; tab-size: 2; }
        .args .hidden { font-family: inherit; color: var(--muted); font-style: italic; }
        .stage + .stage { margin-top: 1.75rem; }
        .stage p { margin-bottom: .25rem; }
        .lines { display: grid; grid-template-columns: repeat(auto-fill, minmax(14rem, 1fr)); gap: 1.25rem 2rem; }
        .line { border-bottom: 1.5px solid var(--ink); padding: 1.25rem 0 .25rem; min-height: 4.25rem; display: flex; flex-direction: column; justify-content: flex-end; }
        .line.open { border-bottom-style: dashed; border-color: var(--field); color: var(--muted); }
        .line b { font-size: 1.125rem; font-weight: 600; overflow-wrap: anywhere; }
        .under { padding-top: .35rem; }
        label { display: block; font-weight: 600; margin-bottom: .35rem; }
        textarea { width: 100%; min-height: 5rem; padding: .6rem .7rem; border: 1px solid var(--field); border-radius: 4px; background: var(--sheet); color: inherit; font: inherit; resize: vertical; }
        .forms { display: grid; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: 2rem; }
        button { margin-top: .75rem; min-height: 2.75rem; padding: .5rem 1.1rem; border-radius: 4px; border: 1px solid transparent; font: inherit; font-weight: 600; cursor: pointer; }
        .primary { background: var(--accent); color: var(--accent-ink); }
        .primary:hover { filter: brightness(1.1); }
        .danger, .plain { background: transparent; border-color: currentColor; color: var(--danger); }
        .plain { color: var(--ink); }
        .danger:hover, .plain:hover { background: var(--well); }
        .error { color: var(--danger); margin-top: .35rem; }
        .log li { display: grid; grid-template-columns: 11.5rem 1fr; gap: .1rem 1.5rem; padding: .45rem 0; }
        .log time { color: var(--muted); font-variant-numeric: tabular-nums; }
        .log q { display: block; quotes: none; color: var(--muted); overflow-wrap: anywhere; }
        .empty { padding: 3.5rem 1.5rem; text-align: center; }
        .pages { margin-top: 1rem; display: flex; gap: 1.5rem; }
        @media (max-width: 36rem) {
            .part { padding: 1.25rem 1rem; }
            .list a { grid-template-columns: 1fr; padding: 1rem; }
            .list .side { text-align: left; }
            .facts, .log li { grid-template-columns: 1fr; gap: 0; }
            .facts dd + dt { margin-top: .75rem; }
        }
    </style>
</head>
<body>
<div class="wrap">
    <nav class="bar" aria-label="Approvals">
        <strong>{{ config('app.name') }} approvals</strong>
        <a href="{{ route('countersign.index') }}" @if (request()->routeIs('countersign.index')) aria-current="page" @endif>Waiting for you</a>
        @if ($canAudit)
            <a href="{{ route('countersign.history') }}" @if (request()->routeIs('countersign.history')) aria-current="page" @endif>History</a>
        @endif
    </nav>

    <main>
        @if (session('countersign.status'))
            <p class="notice ok" role="status">{{ session('countersign.status') }}</p>
        @endif
        @error('review')
            <p class="notice bad" role="alert">{{ $message }}</p>
        @enderror

        @yield('content')
    </main>
</div>
</body>
</html>
