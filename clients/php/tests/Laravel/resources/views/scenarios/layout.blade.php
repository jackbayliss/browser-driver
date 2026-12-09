<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>@yield('title') · browser-bench</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; margin: 2rem; }
        .dialog { position: fixed; inset: 30% 30% auto; padding: 1.5rem; background: #fff; border: 1px solid #999; opacity: 0; transition: opacity 200ms ease; }
        .dialog.is-visible { opacity: 1; }
        .error { color: #b00; margin: 0; }
        table { border-collapse: collapse; }
        td { padding: 2px 8px; border-bottom: 1px solid #eee; }
    </style>
</head>
<body>
    @yield('content')
    @stack('scripts')
</body>
</html>
