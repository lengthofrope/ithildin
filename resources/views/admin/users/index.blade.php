@extends('layouts.app')

@section('title', __('Users and roles').' · '.config('app.name'))

@section('content')
    <x-page class="page--stack" :title="__('Users and roles')" :lede="$realm->name">
        <x-slot:actions>
            <a class="button button--primary" href="#invite-title">{{ __('Invite member') }}</a>
        </x-slot:actions>

        @if (session('status') === 'role-changed')
            <p class="account__notice" role="status">{{ __('Role changed.') }}</p>
        @elseif (session('status') === 'person-linked')
            <p class="account__notice" role="status">{{ __('Person link saved.') }}</p>
        @elseif (session('status') === 'member-removed')
            <p class="account__notice" role="status">{{ __('Member removed.') }}</p>
        @elseif (session('status') === 'person-added')
            <p class="account__notice" role="status">{{ __('Person added.') }}</p>
        @elseif (session('status') === 'invitation-revoked')
            <p class="account__notice" role="status">{{ __('Invitation revoked.') }}</p>
        @endif

        <h2 class="admin-users__heading">{{ __('Members') }}</h2>
        <div class="admin-users__scroll">
            <table class="admin-users__table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Member') }}</th>
                        <th scope="col">{{ __('Role') }}</th>
                        <th scope="col">{{ __('Person') }}</th>
                        <th scope="col">{{ __('Sign-in') }}</th>
                        <th scope="col">{{ __('Last active') }}</th>
                        <th scope="col"><span class="admin-users__sr">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($members as $member)
                        <tr>
                            <th scope="row" data-label="{{ __('Member') }}">
                                <span class="admin-users__name">{{ $member->name }}</span>
                                @if ($member->relation)
                                    <span class="admin-users__relation">{{ $member->relation }}</span>
                                @endif
                            </th>
                            <td data-label="{{ __('Role') }}">
                                @if ($member->changeable)
                                    <form class="admin-users__form" method="POST" action="{{ route('admin.users.members.update', $member->id) }}">
                                        @csrf
                                        @method('PATCH')
                                        <label class="admin-users__sr" for="role-{{ $member->id }}">{{ __('Role for :name', ['name' => $member->name]) }}</label>
                                        <select class="form__input" id="role-{{ $member->id }}" name="role">
                                            @foreach ($roles as $role)
                                                <option value="{{ $role->value }}" @selected($role === $member->role)>{{ $role->label() }}</option>
                                            @endforeach
                                        </select>
                                        <button class="button" type="submit">{{ __('Change role') }}<span class="admin-users__sr"> {{ $member->name }}</span></button>
                                    </form>
                                @else
                                    {{ $member->role->label() }}
                                @endif
                            </td>
                            <td data-label="{{ __('Person') }}">
                                @if ($member->changeable)
                                    @php($personErrors = $errors->getBag('person-'.$member->id))
                                    <form class="admin-users__form" method="POST" action="{{ route('admin.users.members.update', $member->id) }}">
                                        @csrf
                                        @method('PATCH')
                                        <label class="admin-users__sr" for="person-{{ $member->id }}">{{ __('Person for :name', ['name' => $member->name]) }}</label>
                                        <select class="form__input" id="person-{{ $member->id }}" name="person" @if ($personErrors->has('person')) aria-invalid="true" aria-describedby="person-error-{{ $member->id }}" @endif>
                                            <option value="" @selected($member->personNodeId === null)>{{ __('None') }}</option>
                                            <option value="new">{{ __('New person with this name') }}</option>
                                            @foreach ($people as $person)
                                                <option value="{{ $person['id'] }}" @selected($person['id'] === $member->personNodeId)>{{ $person['name'] }}</option>
                                            @endforeach
                                        </select>
                                        <button class="button" type="submit">{{ __('Save person') }}<span class="admin-users__sr"> {{ $member->name }}</span></button>
                                    </form>
                                    @if ($personErrors->has('person'))
                                        <p class="form__error" id="person-error-{{ $member->id }}" role="alert">{{ $personErrors->first('person') }}</p>
                                    @endif
                                @else
                                    {{ $member->personName ?? __('None') }}
                                @endif
                            </td>
                            <td data-label="{{ __('Sign-in') }}">{{ $member->signIn }}</td>
                            <td data-label="{{ __('Last active') }}">{{ $member->lastActiveAt?->diffForHumans() ?? __('Never') }}</td>
                            <td class="admin-users__actions">
                                @if ($member->changeable)
                                    @if ($member->canBeInvited)
                                        <form class="admin-users__form" method="POST" action="{{ route('admin.users.members.invite', $member->id) }}">
                                            @csrf
                                            <button class="button" type="submit">{{ __('Invite to sign in') }}<span class="admin-users__sr"> {{ $member->name }}</span></button>
                                        </form>
                                    @endif
                                    <a class="button" href="{{ route('admin.users.members.confirm-removal', $member->id) }}">{{ __('Remove') }}<span class="admin-users__sr"> {{ $member->name }}</span></a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="admin-users__forms">
        <section>
        <h2 class="admin-users__heading">{{ __('Add a person without a login') }}</h2>
        <form class="form form-grid" method="POST" action="{{ route('admin.users.members.store') }}">
            @csrf
            <div class="form__field">
                <label class="form__label" for="subject-name">{{ __('Name') }}</label>
                <input class="form__input" id="subject-name" name="name" type="text" value="{{ $errors->addPerson->any() ? old('name') : '' }}" required @error('name', 'addPerson') aria-invalid="true" aria-describedby="subject-name-error" @enderror>
                @error('name', 'addPerson')
                    <p class="form__error" id="subject-name-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <div class="form__field">
                <label class="form__label" for="subject-relation">{{ __('Relation') }}</label>
                <input class="form__input" id="subject-relation" name="relation" type="text" value="{{ $errors->addPerson->any() ? old('relation') : '' }}" @error('relation', 'addPerson') aria-invalid="true" aria-describedby="subject-relation-error" @enderror>
                @error('relation', 'addPerson')
                    <p class="form__error" id="subject-relation-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <button class="button" type="submit">{{ __('Add person') }}</button>
        </form>

        </section>

        <section>
        <h2 class="admin-users__heading" id="invite-title">{{ __('Invite someone') }}</h2>
        @if (session('invitationLink'))
            <div class="admin-users__link" role="status">
                <p>{{ __('Share this link with the invitee. It is shown only once.') }}</p>
                <input type="text" readonly value="{{ session('invitationLink') }}" aria-label="{{ __('Invitation link') }}">
            </div>
        @endif
        <form class="form form-grid" method="POST" action="{{ route('admin.users.invitations.store') }}">
            @csrf
            <div class="form__field">
                <label class="form__label" for="invite-name">{{ __('Name') }}</label>
                <input class="form__input" id="invite-name" name="name" type="text" value="{{ $errors->invite->any() ? old('name') : '' }}" required @error('name', 'invite') aria-invalid="true" aria-describedby="invite-name-error" @enderror>
                @error('name', 'invite')
                    <p class="form__error" id="invite-name-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <div class="form__field">
                <label class="form__label" for="invite-relation">{{ __('Relation') }}</label>
                <input class="form__input" id="invite-relation" name="relation" type="text" value="{{ $errors->invite->any() ? old('relation') : '' }}" @error('relation', 'invite') aria-invalid="true" aria-describedby="invite-relation-error" @enderror>
                @error('relation', 'invite')
                    <p class="form__error" id="invite-relation-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <div class="form__field">
                <label class="form__label" for="invite-role">{{ __('Role') }}</label>
                <select class="form__input" id="invite-role" name="role" @error('role', 'invite') aria-invalid="true" aria-describedby="invite-role-error" @enderror>
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected($errors->invite->any() && old('role') === $role->value)>{{ $role->label() }}</option>
                    @endforeach
                </select>
                @error('role', 'invite')
                    <p class="form__error" id="invite-role-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <button class="button" type="submit">{{ __('Create invitation') }}</button>
        </form>
        </section>
        </div>

        <h2 class="admin-users__heading">{{ __('Pending invitations') }}</h2>
        @forelse ($invitations as $invitation)
            <div class="admin-users__form">
                <span>{{ $invitation->name }}</span>
                <span>{{ $invitation->role->label() }}</span>
                <span>{{ __('Expires :date', ['date' => $invitation->expires_at->toDateString()]) }}</span>
                <form method="POST" action="{{ route('admin.users.invitations.destroy', $invitation->id) }}">
                    @csrf
                    @method('DELETE')
                    <button class="button" type="submit">{{ __('Revoke') }}<span class="admin-users__sr"> {{ $invitation->name }}</span></button>
                </form>
            </div>
        @empty
            <p>{{ __('No pending invitations.') }}</p>
        @endforelse

        <h2 class="admin-users__heading">{{ __('Recent membership events') }}</h2>
        @if ($events->isEmpty())
            <p>{{ __('No membership events yet.') }}</p>
        @else
            <div class="admin-users__scroll">
                <table class="admin-users__table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Actor') }}</th>
                            <th scope="col">{{ __('Action') }}</th>
                            <th scope="col">{{ __('Member') }}</th>
                            <th scope="col">{{ __('Time') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($events as $event)
                            <tr>
                                <td>{{ $event->actor?->name ?? __('Unknown') }}</td>
                                <td>{{ $event->action->label() }}</td>
                                <td>{{ $event->subject?->name ?? $event->invitation?->name ?? __('Unknown') }}</td>
                                <td>{{ $event->created_at->diffForHumans() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <x-slot:aside>
            <div class="admin-users__roles-card">
            <h2 class="admin-users__aside-heading">{{ __('What each role allows') }}</h2>
            <dl class="admin-users__roles">
                @foreach ($roles as $role)
                    <dt>{{ $role->label() }}</dt>
                    <dd>{{ $role->description() }}</dd>
                @endforeach
                <dt>{{ __('Admin (global)') }}</dt>
                <dd>{{ __('All realms. Creates and links realms, manages users, settings and model providers.') }}</dd>
            </dl>
            </div>
        </x-slot:aside>
    </x-page>
@endsection
