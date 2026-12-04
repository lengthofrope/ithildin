@extends('layouts.app')

@section('title', __('Recovery codes').' · '.config('app.name'))

@section('content')
    <div class="account">
        <a class="back" href="{{ route('account.security.show') }}">{{ __('Back to Security') }}</a>
        <h1 class="account__title">{{ __('Recovery codes') }}</h1>
        @isset($codes)
            <p class="account__lede">{{ __('Store these codes somewhere safe. They are shown only now; each works once.') }}</p>
            <ul class="account__codes">
                @foreach ($codes as $code)
                    <li><code>{{ $code }}</code></li>
                @endforeach
            </ul>
        @else
            <p class="account__lede">{{ trans_choice(':count recovery code left|:count recovery codes left', $remaining) }}</p>
        @endisset
        <form class="form" method="POST" action="{{ route('account.recovery-codes.store') }}">
            @csrf
            <p class="form__hint">{{ __('Generating new codes invalidates all earlier codes.') }}</p>
            <button class="button" type="submit">{{ __('Generate new recovery codes') }}</button>
        </form>
    </div>
@endsection
