@extends('layouts.app')

@section('title', __('Security').' · '.config('app.name'))

@section('content')
    <div class="account">
        <h1 class="account__title">{{ __('Security') }}</h1>
        <p class="account__lede">{{ __('Manage how you sign in to Ithildin.') }}</p>

        @if ($factorPromptSkipUrl)
            <p class="account__notice account__notice--prompt" role="status">
                {{ __('Add an authenticator app or a security key to protect your account.') }}
                <a class="account__skip" href="{{ $factorPromptSkipUrl }}">{{ __('Skip for now') }}</a>
            </p>
        @endif

        @if (session('status') === 'trusted-devices-revoked')
            <p class="account__notice" role="status">{{ __('Trusted devices were revoked.') }}</p>
        @endif

        <section class="account__section" aria-labelledby="keys-title" data-security-key-manager data-message-removing="{{ __('Removing...') }}" data-message-remove-failed="{{ __('The security key could not be removed.') }}">
            <h2 class="account__heading" id="keys-title">{{ __('Security keys') }}</h2>
            @if ($securityKeys->isEmpty())
                <p class="form__hint">{{ __('No security keys registered.') }}</p>
            @else
                <ul class="account__list">
                    @foreach ($securityKeys as $key)
                        <li class="account__item" data-security-key-item>
                            <div>
                                <strong>{{ $key->name }}</strong>
                                <p class="form__hint">
                                    {{ __('Added :date', ['date' => $key->created_at->toDateString()]) }}
                                    @if ($key->last_used_at)
                                        · {{ __('Last used :date', ['date' => $key->last_used_at->toDateString()]) }}
                                    @endif
                                </p>
                            </div>
                            <button class="button" type="button" data-security-key-remove data-remove-url="{{ route('account.webauthn.destroy', $key->id) }}" aria-label="{{ __('Remove :name', ['name' => $key->name]) }}">{{ __('Remove') }}</button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="form__hint" role="status" data-security-key-manager-status></p>
        </section>

        <section class="account__section" aria-labelledby="add-key-title" data-security-key-setup data-options-url="{{ route('account.webauthn.options') }}" data-register-url="{{ route('account.webauthn.store') }}" data-name-input="security-key-name" data-reload-on-success data-message-unsupported="{{ __('This browser cannot use security keys.') }}" data-message-waiting="{{ __('Waiting for your security key...') }}" data-message-failed="{{ __('The security key could not be registered.') }}" data-message-cancelled="{{ __('The security key was cancelled or timed out.') }}">
            <h2 class="account__heading" id="add-key-title">{{ __('Add a security key') }}</h2>
            <div class="form">
                <div class="form__field">
                    <label class="form__label" for="security-key-name">{{ __('Name') }}</label>
                    <input class="form__input" id="security-key-name" type="text" maxlength="255" value="{{ __('Security key') }}" autocomplete="off">
                </div>
                <button class="button" type="button" data-security-key-register>{{ __('Register a security key') }}</button>
                <p class="form__hint" role="status" data-security-key-status></p>
            </div>
        </section>

        <section class="account__section" aria-labelledby="totp-title">
            <h2 class="account__heading" id="totp-title">{{ __('Authenticator app') }}</h2>
            <p class="form__hint">{{ $totpConfirmed ? __('Set up') : __('Not set up') }}</p>
            <a class="button" href="{{ route('account.totp.show') }}">{{ $totpConfirmed ? __('Reset the authenticator app') : __('Set up an authenticator app') }}</a>
        </section>

        <section class="account__section" aria-labelledby="codes-title">
            <h2 class="account__heading" id="codes-title">{{ __('Recovery codes') }}</h2>
            <p class="form__hint">{{ trans_choice(':count recovery code left|:count recovery codes left', $remainingRecoveryCodes) }}</p>
            <a class="button" href="{{ route('account.recovery-codes.show') }}">{{ __('Manage recovery codes') }}</a>
        </section>

        <section class="account__section" aria-labelledby="devices-title">
            <h2 class="account__heading" id="devices-title">{{ __('Trusted devices') }}</h2>
            <p class="form__hint">{{ __('Revoking asks for the second step again on every device you trusted.') }}</p>
            <form method="POST" action="{{ route('account.trusted-devices.destroy') }}">
                @csrf
                @method('DELETE')
                <button class="button" type="submit">{{ __('Revoke trusted devices') }}</button>
            </form>
        </section>
    </div>
@endsection
