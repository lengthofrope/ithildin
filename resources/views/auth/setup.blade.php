@extends('layouts.guest')

@section('title', __('Set up a second factor').' · '.config('app.name'))

@section('content')
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button class="back" type="submit">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
            <span>{{ __('Cancel sign-in') }}</span>
        </button>
    </form>

    <h1 class="guest__title">{{ __('Set up a second factor') }}</h1>
    <p class="guest__lede">{{ __('Administrators must protect their account with an authenticator app or a security key before using Ithildin.') }}</p>

    <section class="setup" aria-labelledby="setup-totp-title">
        <h2 class="setup__title" id="setup-totp-title">{{ __('Authenticator app') }}</h2>
        @include('account.partials.totp-setup', [
            'setUpAction' => route('login.setup.totp'),
            'confirmAction' => route('login.setup.totp.confirm'),
        ])
    </section>

    <section class="setup" aria-labelledby="setup-key-title" data-security-key-setup data-options-url="{{ route('login.setup.webauthn.options') }}" data-register-url="{{ route('login.setup.webauthn') }}" data-name-input="security-key-name" data-message-unsupported="{{ __('This browser cannot use security keys.') }}" data-message-waiting="{{ __('Waiting for your security key...') }}" data-message-failed="{{ __('The security key could not be registered.') }}" data-message-cancelled="{{ __('The security key was cancelled or timed out.') }}">
        <h2 class="setup__title" id="setup-key-title">{{ __('Security key') }}</h2>
        <div class="form">
            <div class="form__field">
                <label class="form__label" for="security-key-name">{{ __('Name') }}</label>
                <input class="form__input" id="security-key-name" type="text" maxlength="255" value="{{ __('Security key') }}" autocomplete="off">
            </div>
            <button class="button" type="button" data-security-key-register>{{ __('Register a security key') }}</button>
            <p class="form__hint" role="status" data-security-key-status></p>
        </div>
    </section>
@endsection
