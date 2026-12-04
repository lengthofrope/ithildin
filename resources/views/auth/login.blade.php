<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('Sign in') }} · {{ config('app.name') }}</title>
    </head>
    <body>
        <main>
            <h1>{{ __('Sign in') }}</h1>

            <form method="POST" action="{{ route('login.store') }}">
                @csrf

                <label for="username">{{ __('Username') }}</label>
                <input id="username" type="text" name="username" value="{{ old('username') }}" autocomplete="username" required autofocus>
                @error('username')
                    <p role="alert">{{ $message }}</p>
                @enderror

                <label for="password">{{ __('Password') }}</label>
                <input id="password" type="password" name="password" autocomplete="current-password" required>
                @error('password')
                    <p role="alert">{{ $message }}</p>
                @enderror

                <button type="submit">{{ __('Sign in') }}</button>
            </form>
        </main>
    </body>
</html>
