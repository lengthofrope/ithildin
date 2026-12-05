@extends('layouts.app')

@section('title', __('Unlink realms').' · '.config('app.name'))

@section('content')
    <div class="account admin-users">
        <h1 class="account__title">{{ __('Unlink :a and :b?', ['a' => $link->realmA->name, 'b' => $link->realmB->name]) }}</h1>

        <p>{{ trans_choice(':count approved SAME_AS link will be closed.|:count approved SAME_AS links will be closed.', $closing, ['count' => $closing]) }}</p>
        <p>{{ __('Relinking does not propose pairs that were already approved or rejected again.') }}</p>

        <form class="admin-users__form" method="POST" action="{{ route('admin.realm-links.destroy', $link) }}">
            @csrf
            @method('DELETE')
            <button class="button" type="submit">{{ __('Unlink') }}</button>
            <a href="{{ route('admin.realm-links.index') }}">{{ __('Cancel') }}</a>
        </form>
    </div>
@endsection
