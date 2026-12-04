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
            <form method="POST" action="{{ route('login.verify.recovery-code') }}">
                @csrf
                <label for="recovery_code">{{ __('Recovery code') }}</label>
                <input id="recovery_code" name="recovery_code" type="text" autocomplete="off" autocapitalize="none" spellcheck="false" required>
                <p>{{ trans_choice(':count recovery code left|:count recovery codes left', $remainingRecoveryCodes) }}</p>
                @error('recovery_code')
                    <p>{{ $message }}</p>
                @enderror
                <button type="submit">{{ __('Use recovery code') }}</button>
            </form>
        </main>
    </body>
</html>
