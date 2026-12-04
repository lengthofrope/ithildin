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
