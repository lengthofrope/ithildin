<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#0d1216">
        <title>@yield('title', config('app.name'))</title>
        <link rel="manifest" href="{{ route('pwa.manifest') }}">
        <link rel="icon" href="{{ asset('icons/icon-192.png') }}" type="image/png">
        <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
        @vite(['resources/scss/app.scss', 'resources/ts/app.ts'])
    </head>
    <body class="shell">
        <header class="shell__header">
            <a class="shell__brand" href="{{ route('home') }}">
                <svg class="shell__moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"></path></svg>
                <span>{{ config('app.name') }}</span>
            </a>
            <div class="shell__realm" data-realm-switcher>
                @include('layouts.partials.realm-switcher')
            </div>
            @if (auth()->check() && ! request()->routeIs('offline'))
                <form class="shell__signout" method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="shell__signout-button" type="submit">{{ __('Sign out') }}</button>
                </form>
            @endif
        </header>

        @include('layouts.partials.navigation')
        @include('layouts.partials.tabbar')

        <main class="shell__content">
            @yield('content')
        </main>
    </body>
</html>
