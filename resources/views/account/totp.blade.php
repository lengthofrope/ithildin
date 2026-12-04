<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('TOTP') }} · {{ config('app.name') }}</title>
    </head>
    <body>
        <main>
            <h1>{{ __('TOTP') }}</h1>
            @if ($confirmed)
                <p>{{ __('TOTP is set up. Resetting it needs a new confirmation.') }}</p>
            @endif
            @error('totp')
                <p>{{ $message }}</p>
            @enderror
            @include('account.partials.totp-setup', [
                'setUpAction' => route('account.totp.store'),
                'confirmAction' => route('account.totp.confirm'),
            ])
        </main>
    </body>
</html>
