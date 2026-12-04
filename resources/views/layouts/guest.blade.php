<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#0d1216">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>@yield('title', config('app.name'))</title>
        <link rel="manifest" href="{{ route('pwa.manifest') }}">
        <link rel="icon" href="{{ asset('icons/icon-192.png') }}" type="image/png">
        <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
        @vite(['resources/scss/app.scss', 'resources/ts/app.ts'])
    </head>
    <body class="guest">
        <aside class="guest__brand">
            <div class="guest__logo">
                <svg class="guest__moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"></path></svg>
                <span class="guest__name">{{ config('app.name') }}</span>
            </div>
            <p class="guest__headline">{{ __('Hidden connections, revealed in the right light.') }}</p>
            <p class="guest__tagline">{{ __('Your notes, your realms, your machine.') }}</p>
            <p class="guest__note">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-8 9-4.5-1.5-8-4-8-9V5l8-3 8 3Z"/></svg>
                <span>{{ __('Self-hosted · reachable over your private network only') }}</span>
            </p>
        </aside>

        <main class="guest__panel">
            <div class="guest__card">
                @yield('content')
            </div>
        </main>
    </body>
</html>
