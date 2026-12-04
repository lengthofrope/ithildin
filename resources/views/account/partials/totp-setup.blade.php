@if ($secret !== null)
    <p>{{ __('Add this secret to your authenticator app, then enter the code it shows.') }}</p>
    <p><code>{{ $secret }}</code></p>
    <p><a href="{{ $provisioningUri }}">{{ $provisioningUri }}</a></p>
    <form method="POST" action="{{ $confirmAction }}">
        @csrf
        <label for="code">{{ __('Code') }}</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required>
        @error('code')
            <p>{{ $message }}</p>
        @enderror
        <button type="submit">{{ __('Confirm') }}</button>
    </form>
@endif
<form method="POST" action="{{ $setUpAction }}">
    @csrf
    <button type="submit">{{ $secret === null ? __('Set up TOTP') : __('Use a new secret') }}</button>
</form>
