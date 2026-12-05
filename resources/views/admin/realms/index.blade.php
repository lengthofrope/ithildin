@extends('layouts.app')

@section('title', __('Realms').' · '.config('app.name'))

@section('content')
    <x-page class="page--stack" :title="__('Realms')" :lede="__('Separate graphs, each with its own members. Isolated until an admin links them.')">
        @if (session('status') === 'realm-created')
            <p class="account__notice" role="status">{{ __('Realm created.') }}</p>
        @elseif (session('status') === 'realm-renamed')
            <p class="account__notice" role="status">{{ __('Realm renamed.') }}</p>
        @elseif (session('status') === 'default-realm-set')
            <p class="account__notice" role="status">{{ __('Default realm updated.') }}</p>
        @endif

        @if ($realms->isEmpty())
            <x-empty :title="__('No realms yet')">{{ __('Create the first one with the form beside this list; it then appears here.') }}</x-empty>
        @else
        <ul class="account__list admin-realms">
            @foreach ($realms as $realm)
                <li class="account__item admin-realms__item">
                    @php($renameErrors = $errors->getBag($renameErrorBagPrefix.$realm->id))
                    <form class="admin-realms__rename" method="POST" action="{{ route('admin.realms.update', $realm) }}">
                        @csrf
                        @method('PATCH')
                        <div class="field">
                            <label for="realm-name-{{ $realm->id }}">{{ __('Name') }}</label>
                            <input class="form__input" id="realm-name-{{ $realm->id }}" name="name" type="text" maxlength="255" value="{{ $renameErrors->any() ? old('name') : $realm->name }}" required @if ($renameErrors->has('name')) aria-invalid="true" aria-describedby="realm-error-{{ $realm->id }}"@endif>
                            @if ($renameErrors->has('name'))
                                <p class="form__error" id="realm-error-{{ $realm->id }}" role="alert">{{ $renameErrors->first('name') }}</p>
                            @endif
                        </div>
                        <button class="button" type="submit">{{ __('Rename') }}</button>
                    </form>
                    @if ($realm->id === $defaultRealmId)
                        <span class="admin-realms__badge">{{ __('Default realm') }}</span>
                    @elseif (in_array($realm->id, $memberRealmIds, true))
                        <form method="POST" action="{{ route('realm.default') }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="realm_id" value="{{ $realm->id }}">
                            <button class="button" type="submit">{{ __('Make default') }}</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
        @endif

        <x-slot:aside>
            <section aria-labelledby="new-realm-title">
                <h2 class="account__heading" id="new-realm-title">{{ __('Create a realm') }}</h2>
                <form class="form" method="POST" action="{{ route('admin.realms.store') }}">
                    @csrf
                    <div class="form__field">
                        <label class="form__label" for="new-realm-name">{{ __('Name') }}</label>
                        <input class="form__input" id="new-realm-name" name="name" type="text" maxlength="255" value="{{ $errors->getBag($createErrorBag)->any() ? old('name') : '' }}" required @error('name', $createErrorBag) aria-invalid="true" aria-describedby="new-realm-error"@enderror>
                        @error('name', $createErrorBag)
                            <p class="form__error" id="new-realm-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <button class="button button--primary" type="submit">{{ __('Create realm') }}</button>
                </form>
            </section>
        </x-slot:aside>
    </x-page>
@endsection
