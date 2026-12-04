@inject('qrCode', 'App\Security\QrCodeSvg')

@if ($secret !== null)
    <p>{{ __('Scan the code with your authenticator app, then enter the code it shows.') }}</p>
    <div class="qr" role="img" aria-label="{{ __('QR code for your authenticator app') }}">{!! $qrCode->render($provisioningUri) !!}</div>
    <p class="form__hint">{{ __('Cannot scan? Enter this secret instead:') }}</p>
    <p><code class="secret">{{ $secret }}</code></p>
    <p><a href="{{ $provisioningUri }}">{{ __('Open in an authenticator app on this device') }}</a></p>
    <form class="form" method="POST" action="{{ $confirmAction }}">
        @csrf
        <div class="form__field">
            <label class="form__label" for="code">{{ __('Code') }}</label>
            <input class="form__input form__input--code" id="code" name="code" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required>
            @error('code')
                <p class="form__error" role="alert">{{ $message }}</p>
            @enderror
        </div>
        <button class="button button--primary" type="submit">{{ __('Confirm') }}</button>
    </form>
@endif
<form class="form" method="POST" action="{{ $setUpAction }}">
    @csrf
    <button class="button" type="submit">{{ $secret === null ? __('Set up an authenticator app') : __('Use a new secret') }}</button>
</form>
