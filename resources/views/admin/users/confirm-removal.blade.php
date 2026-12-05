@extends('layouts.app')

@section('title', __('Remove member').' · '.config('app.name'))

@section('content')
    <div class="account admin-users">
        <h1 class="account__title">{{ __('Remove :name?', ['name' => $member->name]) }}</h1>
        <p class="account__lede">{{ $realm->name }}</p>

        <p>{{ __(':name loses access to this realm. Their notes stay.', ['name' => $member->name]) }}</p>

        <form class="admin-users__form" method="POST" action="{{ route('admin.users.members.destroy', $member->id) }}">
            @csrf
            @method('DELETE')
            <button class="button" type="submit">{{ __('Remove') }}</button>
            <a href="{{ route('admin.users.index') }}">{{ __('Cancel') }}</a>
        </form>
    </div>
@endsection
