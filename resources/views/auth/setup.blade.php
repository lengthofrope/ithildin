<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('Set up a second factor') }} · {{ config('app.name') }}</title>
    </head>
    <body>
        <main>
            <h1>{{ __('Set up a second factor') }}</h1>
            @include('account.partials.totp-setup', [
                'setUpAction' => route('login.setup.totp'),
                'confirmAction' => route('login.setup.totp.confirm'),
            ])
        </main>
    </body>
</html>
