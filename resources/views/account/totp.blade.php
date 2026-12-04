@extends('layouts.app')

@section('title', __('Authenticator app').' · '.config('app.name'))

@section('content')
    <div class="account">
        <a class="back" href="{{ route('account.security.show') }}">{{ __('Back to Security') }}</a>
        <h1 class="account__title">{{ __('Authenticator app') }}</h1>
        @if ($confirmed)
            <p class="account__lede">{{ __('TOTP is set up. Resetting it needs a new confirmation.') }}</p>
        @endif
        @error('totp')
            <p class="form__error" role="alert">{{ $message }}</p>
        @enderror
        @include('account.partials.totp-setup', [
            'setUpAction' => route('account.totp.store'),
            'confirmAction' => route('account.totp.confirm'),
        ])
    </div>
@endsection
