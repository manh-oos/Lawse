<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ isset($dir) ? $dir : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Lawse') — Lawse</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Noto+Naskh+Urdu:wght@400;500;700&display=swap" rel="stylesheet">

    <link href="{{ asset('css/lawse.css') }}" rel="stylesheet">
    @stack('head')
</head>
<body class="lawse-body">
    @include('layouts._nav')

    <main class="lawse-main" style="min-height: calc(100vh - 64px);">
        @yield('content')
    </main>

    <footer class="lawse-footer">
        <div class="lawse-container">
            <div class="lawse-footer__inner">
                <div class="lawse-footer__brand">Lawse</div>
                <div class="lawse-footer__tag">Evidence before answers.</div>
                <div class="lawse-footer__meta">For legal research support in Pakistan. Not a substitute for professional legal advice.</div>
            </div>
        </div>
    </footer>

    @stack('scripts')
</body>
</html>
