@extends('layouts.guest')

@section('title', __('Sign in').' · '.config('app.name'))

@section('content')
    <h1 class="guest__title">{{ __('Sign in') }}</h1>
    <p class="guest__lede">{{ __('Use your password, then a second step.') }}</p>

    <form class="form" method="POST" action="{{ route('login.store') }}">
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
            <input class="form__input" id="password" type="password" name="password" autocomplete="current-password" required>
            @error('password')
                <p class="form__error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <button class="button button--primary" type="submit">{{ __('Continue') }}</button>
    </form>

    <p class="guest__footnote">{{ __('No account? Ask an admin for an invite.') }}</p>
@endsection
