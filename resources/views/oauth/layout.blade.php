<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', (string) config('app.locale', 'en')) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ trans('mcp::strings.oauth.title') }} - {{ config('app.name', 'Pelican') }}</title>
    <style>
        :root { color-scheme: light dark; --bg: #f4f4f5; --card: #fff; --text: #18181b; --muted: #71717a; --line: #e4e4e7; --accent: #2563eb; --warn: #b45309; }
        @media (prefers-color-scheme: dark) { :root { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --line: #27272a; --accent: #3b82f6; --warn: #f59e0b; } }
        body { margin: 0; font: 15px/1.5 system-ui, sans-serif; background: var(--bg); color: var(--text); }
        main { max-width: 34rem; margin: 3rem auto; padding: 1.5rem; background: var(--card); border: 1px solid var(--line); border-radius: .75rem; }
        h1 { font-size: 1.25rem; margin: 0 0 1rem; }
        .muted { color: var(--muted); font-size: .875rem; }
        .warn { color: var(--warn); font-size: .875rem; }
        code { word-break: break-all; }
        ul { list-style: none; padding: 0; margin: .5rem 0 1rem; }
        li { padding: .5rem 0; border-top: 1px solid var(--line); }
        label { display: flex; gap: .6rem; align-items: flex-start; cursor: pointer; }
        a { color: var(--accent); }
        .actions { display: flex; gap: .75rem; justify-content: flex-end; margin-top: 1.25rem; }
        button { font: inherit; padding: .5rem 1.1rem; border-radius: .5rem; border: 1px solid var(--line); background: transparent; color: var(--text); cursor: pointer; }
        button.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
    </style>
</head>
<body>
<main>
    @yield('content')
</main>
</body>
</html>
