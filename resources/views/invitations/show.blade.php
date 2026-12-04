@extends('layouts.guest')

@section('title', __('Join :realm', ['realm' => $invitation->realm->name]).' · '.config('app.name'))

@section('content')
    <h1 class="guest__title">{{ __('Join :realm', ['realm' => $invitation->realm->name]) }}</h1>
    @auth
        <p class="guest__lede">{{ __('This invitation is for :name. Join with the account you are signed in with.', ['name' => $invitation->name]) }}</p>

        <form class="form" method="POST" action="{{ route('invitations.store', $token) }}">
            @csrf

            @error('invitation')
                <p class="form__error" role="alert">{{ $message }}</p>
            @enderror

            <button class="button button--primary" type="submit">{{ __('Join :realm', ['realm' => $invitation->realm->name]) }}</button>
        </form>
    @else
        <p class="guest__lede">{{ __('Choose a username and password to accept the invitation for :name.', ['name' => $invitation->name]) }}</p>

        <form class="form" method="POST" action="{{ route('invitations.store', $token) }}">
            @csrf

            <div class="form__field">
                <label class="form__label" for="username">{{ __('Username') }}</label>
                <input class="form__input" id="username" type="text" name="username" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" required autofocus>
                @error('username')
                    <p class="form__error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="form__field">
                <label class="form__label" for="password">{{ __('Password') }}</label>
                <input class="form__input" id="password" type="password" name="password" autocomplete="new-password" minlength="12" required>
                @error('password')
                    <p class="form__error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="form__field">
                <label class="form__label" for="password_confirmation">{{ __('Confirm password') }}</label>
                <input class="form__input" id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="12" required>
            </div>

            <button class="button button--primary" type="submit">{{ __('Accept invitation') }}</button>
        </form>
    @endauth
@endsection
