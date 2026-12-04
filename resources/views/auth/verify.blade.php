<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('Second step') }} · {{ config('app.name') }}</title>
    </head>
    <body>
        <main>
            <h1>{{ __('Second step') }}</h1>
            <form method="POST" action="{{ route('login.verify.totp') }}">
                @csrf
                <label for="code">{{ __('Code') }}</label>
                <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required autofocus>
                @error('code')
                    <p>{{ $message }}</p>
                @enderror
                <button type="submit">{{ __('Verify') }}</button>
            </form>
        </main>
    </body>
</html>
