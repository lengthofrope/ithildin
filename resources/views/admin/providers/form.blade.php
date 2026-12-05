@extends('layouts.app')

@php($exists = $provider->exists)
@section('title', ($exists ? __('Edit provider') : __('Add provider')).' · '.config('app.name'))

@section('content')
    <x-page class="admin-providers page--stack" :title="$exists ? $provider->name : __('Add provider')" :lede="__('Drivers are code; the provider record says where to reach one and how far the data travels.')">
        <x-slot:actions>
            <a class="button" href="{{ route('admin.providers.index') }}">{{ __('Back to providers') }}</a>
        </x-slot:actions>

        <form class="form" method="POST" action="{{ $exists ? route('admin.providers.update', $provider) : route('admin.providers.store') }}">
            @csrf
            @if ($exists)
                @method('PATCH')
            @endif
            <div class="form__field">
                <label class="form__label" for="provider-name">{{ __('Name') }}</label>
                <input class="form__input" id="provider-name" name="name" type="text" maxlength="255" value="{{ old('name', $provider->name) }}" required @error('name') aria-invalid="true" aria-describedby="provider-name-error"@enderror>
                @error('name')<p class="form__error" id="provider-name-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form__field">
                <label class="form__label" for="provider-driver">{{ __('Driver') }}</label>
                <select class="capture__text" id="provider-driver" name="driver" required @error('driver') aria-invalid="true" aria-describedby="provider-driver-error"@enderror>
                    @foreach ($drivers as $driver)
                        <option value="{{ $driver }}" @selected(old('driver', $provider->driver) === $driver)>{{ $driver }}</option>
                    @endforeach
                </select>
                @error('driver')<p class="form__error" id="provider-driver-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form__field">
                <label class="form__label" for="provider-url">{{ __('Base URL') }}</label>
                <input class="form__input" id="provider-url" name="base_url" type="url" maxlength="255" value="{{ old('base_url', $provider->base_url) }}" required @error('base_url') aria-invalid="true" aria-describedby="provider-url-error"@enderror>
                @error('base_url')<p class="form__error" id="provider-url-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form__field">
                <label class="form__label" for="provider-location">{{ __('Data location') }}</label>
                <select class="capture__text" id="provider-location" name="data_location" required>
                    @foreach ($locations as $location)
                        <option value="{{ $location->value }}" @selected(old('data_location', $provider->data_location?->value) === $location->value)>{{ $location->value }}</option>
                    @endforeach
                </select>
                @error('data_location')<p class="form__error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form__field">
                <input type="hidden" name="forwards_upstream" value="0">
                <label><input type="checkbox" name="forwards_upstream" value="1" @checked(old('forwards_upstream', $provider->forwards_upstream))> {{ __('Forwards to an upstream provider') }}</label>
            </div>
            <div class="form__field">
                <label class="form__label" for="provider-key">{{ __('API key') }}</label>
                <input class="form__input" id="provider-key" name="api_key" type="password" maxlength="2000" value="" autocomplete="off" @if ($provider->maskedKey()) aria-describedby="provider-key-hint" @endif>
                @if ($provider->maskedKey())
                    <p class="form__hint" id="provider-key-hint">{{ __('Key saved, ends in :key', ['key' => $provider->maskedKey()]) }}. {{ __('Leave empty to keep it.') }}</p>
                    <label><input type="checkbox" name="remove_key" value="1"> {{ __('Remove the saved key') }}</label>
                @endif
                @error('api_key')<p class="form__error" role="alert">{{ $message }}</p>@enderror
            </div>
            <button class="button button--primary" type="submit">{{ $exists ? __('Save provider') : __('Create provider') }}</button>
        </form>

        @if ($exists)
            <section aria-labelledby="models-title">
                <h2 class="account__heading" id="models-title">{{ __('Models') }}</h2>
                @error('model')<p class="form__error" role="alert">{{ $message }}</p>@enderror
                <ul class="account__list">
                    @foreach ($provider->models as $model)
                        <li class="account__item account__item--stack">
                            <form class="form" method="POST" action="{{ route('admin.providers.models.update', [$provider, $model]) }}">
                                @csrf
                                @method('PATCH')
                                @include('admin.providers._model-fields', ['model' => $model, 'suffix' => $model->id])
                                <button class="button" type="submit">{{ __('Save model') }}</button>
                            </form>
                            <form method="POST" action="{{ route('admin.providers.models.destroy', [$provider, $model]) }}">
                                @csrf
                                @method('DELETE')
                                <button class="button" type="submit">{{ __('Delete model') }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>

                <h3 class="account__subtitle">{{ __('Add a model') }}</h3>
                <form class="form" method="POST" action="{{ route('admin.providers.models.store', $provider) }}">
                    @csrf
                    @include('admin.providers._model-fields', ['model' => new \App\Models\ProviderModel(), 'suffix' => 'new'])
                    <button class="button button--primary" type="submit">{{ __('Add model') }}</button>
                </form>
            </section>
        @endif
    </x-page>
@endsection
