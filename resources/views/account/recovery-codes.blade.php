<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('Recovery codes') }} · {{ config('app.name') }}</title>
    </head>
    <body>
        <main>
            <h1>{{ __('Recovery codes') }}</h1>
            @isset($codes)
                <p>{{ __('Store these codes somewhere safe. They are shown only now; each works once.') }}</p>
                <ul>
                    @foreach ($codes as $code)
                        <li><code>{{ $code }}</code></li>
                    @endforeach
                </ul>
            @else
                <p>{{ trans_choice(':count recovery code left|:count recovery codes left', $remaining) }}</p>
            @endisset
            <form method="POST" action="{{ route('account.recovery-codes.store') }}">
                @csrf
                <p>{{ __('Generating new codes invalidates all earlier codes.') }}</p>
                <button type="submit">{{ __('Generate new recovery codes') }}</button>
            </form>
        </main>
    </body>
</html>
