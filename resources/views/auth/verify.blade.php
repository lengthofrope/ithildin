@extends('layouts.guest')

@section('title', __('Two-step verification').' · '.config('app.name'))

@section('content')
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button class="back" type="submit">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
            <span>{{ $username }}</span>
        </button>
    </form>

    <h1 class="guest__title">{{ __('Two-step verification') }}</h1>
    <p class="guest__lede">{{ __('Enter the 6-digit code from your authenticator app.') }}</p>

    <form class="form" method="POST" action="{{ route('login.verify.totp') }}">
        @csrf

        <div class="form__field">
            <label class="form__label" for="code">{{ __('Code') }}</label>
            <input class="form__input form__input--code" id="code" name="code" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
            <p class="form__hint">{{ __('A new code every 30 seconds') }}</p>
            @error('code')
                <p class="form__error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <label class="form__check">
            <input id="trust-device" type="checkbox" name="trust_device" value="1">
            <span>{{ __('Trust this device for 30 days') }}</span>
        </label>

        <button class="button button--primary" type="submit">{{ __('Verify') }}</button>
    </form>

    <section class="alternatives" aria-labelledby="alternatives-title">
        <h2 class="alternatives__title" id="alternatives-title">{{ __('Other ways to verify') }}</h2>

        @if ($securityKeys->isNotEmpty())
            <div class="alternatives__item" data-security-key-sign-in data-options-url="{{ route('login.verify.webauthn.options') }}" data-verify-url="{{ route('login.verify.webauthn') }}" data-trust-input="trust-device" data-message-unsupported="{{ __('This browser cannot use security keys.') }}" data-message-waiting="{{ __('Waiting for your security key...') }}" data-message-failed="{{ __('The security key was not accepted.') }}" data-message-cancelled="{{ __('The security key was cancelled or timed out.') }}">
                <button class="alternatives__button" type="button" data-security-key>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
                    <span class="alternatives__text">
                        <span class="alternatives__label">{{ __('Use a security key') }}</span>
                        <span class="alternatives__meta">{{ $securityKeys->pluck('name')->join(', ') }}</span>
                    </span>
                </button>
                <p class="form__hint" role="status" data-security-key-status></p>
            </div>
        @endif

        <details class="alternatives__item" @if ($errors->has('recovery_code')) open @endif>
            <summary class="alternatives__button">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <span class="alternatives__text">
                    <span class="alternatives__label">{{ __('Use a recovery code') }}</span>
                    <span class="alternatives__meta">{{ trans_choice(':count recovery code left|:count recovery codes left', $remainingRecoveryCodes) }}</span>
                </span>
            </summary>

            <form class="form" method="POST" action="{{ route('login.verify.recovery-code') }}">
                @csrf

                <div class="form__field">
                    <label class="form__label" for="recovery_code">{{ __('Recovery code') }}</label>
                    <input class="form__input" id="recovery_code" name="recovery_code" type="text" autocomplete="off" autocapitalize="none" spellcheck="false" required>
                    @error('recovery_code')
                        <p class="form__error" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <label class="form__check">
                    <input type="checkbox" name="trust_device" value="1">
                    <span>{{ __('Trust this device for 30 days') }}</span>
                </label>

                <button class="button" type="submit">{{ __('Use recovery code') }}</button>
            </form>
        </details>
    </section>
@endsection
