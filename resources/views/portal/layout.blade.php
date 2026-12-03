<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    @php
        $domainBusiness = app()->bound('portal.business') ? app('portal.business') : null;
        $theme = ($theme ?? null) ?: ($domainBusiness?->theme_color ?: '#117e88');
    @endphp
    <meta name="theme-color" content="{{ $theme }}">
    <title>@yield('title', 'Portal Pelanggan') · {{ $domainBusiness?->name ?? config('netbill.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root { --theme: {{ $theme }}; }
        body { font-family: 'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif; -webkit-tap-highlight-color: transparent; }
        [x-cloak] { display: none !important; }
        .bg-theme { background-color: var(--theme); }
        .text-theme { color: var(--theme); }
        .border-theme { border-color: var(--theme); }
        .bg-theme-soft { background-color: color-mix(in srgb, var(--theme) 10%, white); }
    </style>
    @include('partials.netbill_head')
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
    <main class="max-w-lg mx-auto px-4 py-6 min-h-screen">
        @if(session('success'))
            <div class="mb-4 p-3 rounded-xl bg-emerald-50 border border-emerald-100 text-emerald-800 text-sm">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="mb-4 p-3 rounded-xl bg-rose-50 border border-rose-100 text-rose-800 text-sm">{{ session('error') }}</div>
        @endif
        @yield('content')
        @include('partials.netbill_footer')
    </main>
</body>
</html>
