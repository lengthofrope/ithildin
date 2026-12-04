@extends('layouts.app')

@section('title', __('Users and roles').' · '.config('app.name'))

@section('content')
    <div class="account admin-users">
        <h1 class="account__title">{{ __('Users and roles') }}</h1>
        <p class="account__lede">{{ $realm->name }}</p>

        <h2 class="admin-users__heading">{{ __('Members') }}</h2>
        <div class="admin-users__scroll">
            <table class="admin-users__table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Name') }}</th>
                        <th scope="col">{{ __('Relation') }}</th>
                        <th scope="col">{{ __('Role') }}</th>
                        <th scope="col">{{ __('Sign-in') }}</th>
                        <th scope="col">{{ __('Shared notes') }}</th>
                        <th scope="col">{{ __('Private notes') }}</th>
                        <th scope="col">{{ __('Last active') }}</th>
                        <th scope="col"><span class="admin-users__sr">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($members as $member)
                        <tr>
                            <th scope="row">{{ $member->name }}</th>
                            <td>{{ $member->relation }}</td>
                            <td>{{ $member->role->label() }}</td>
                            <td>{{ $member->signIn }}</td>
                            <td>{{ $member->sharedNotes }}</td>
                            <td>{{ $member->privateNotes }}</td>
                            <td>{{ $member->lastActiveAt?->diffForHumans() ?? __('Never') }}</td>
                            <td>
                                @if ($member->canBeInvited)
                                    <span class="admin-users__action">{{ __('Invite to sign in') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
