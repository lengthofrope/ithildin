@extends('layouts.app')

@section('title', __('Model providers').' · '.config('app.name'))

@section('content')
    <x-page class="admin-providers page--stack" :title="__('Model providers')" :lede="__('Where model calls go. A provider is off until you enable it; its key is stored encrypted.')">
        <x-slot:actions>
            <a class="button button--primary" href="{{ route('admin.providers.create') }}">{{ __('Add provider') }}</a>
        </x-slot:actions>

        @php($status = (string) session('status'))
        @if ($status !== '' && str_starts_with($status, 'provider-'))
            <p class="account__notice" role="status">{{ match (true) {
                str_starts_with($status, 'provider-created') => __('Provider created. Enable it to use its models.'),
                $status === 'provider-updated' => __('Provider updated.'),
                $status === 'provider-deleted' => __('Provider deleted.'),
                $status === 'provider-enabled' => __('Provider enabled.'),
                $status === 'provider-disabled' => __('Provider disabled.'),
                default => __('Provider tested; see the last check below.'),
            } }}</p>
        @endif

        @error('provider')
            <p class="form__error" role="alert">{{ $message }}</p>
        @enderror

        @if ($providers->isEmpty())
            <x-empty :title="__('No providers yet')">{{ __('Add a provider to give the models a place to run.') }}</x-empty>
        @else
            <ul class="account__list">
                @foreach ($providers as $provider)
                    @php($check = $checks[$provider->id])
                    <li class="account__item account__item--stack admin-providers__item">
                        <h2 class="account__subtitle">{{ $provider->name }}
                            <span class="admin-providers__badge">{{ $provider->enabled ? __('Enabled') : __('Disabled') }}</span>
                        </h2>
                        <p class="form__hint">{{ $provider->driver }} · {{ $provider->data_location->value }}</p>

                        @if ($provider->models->isEmpty())
                            <p class="form__hint">{{ __('No models yet.') }}</p>
                        @else
                            <ul class="admin-providers__models">
                                @foreach ($provider->models as $model)
                                    <li>{{ $model->name }}
                                        @if ($model->embeddings)<span class="admin-providers__badge">{{ __('Embeddings') }}</span>@endif
                                        @if ($model->structured_output)<span class="admin-providers__badge">{{ __('Structured output') }}</span>@endif
                                        @if ($model->tool_calling)<span class="admin-providers__badge">{{ __('Tool calling') }}</span>@endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        <p class="form__hint">
                            @if ($check)
                                {{ __('Last check') }} ({{ $check->created_at->diffForHumans() }}): {{ $check->message }}
                            @else
                                {{ __('Never checked.') }}
                            @endif
                        </p>

                        <div class="admin-providers__actions">
                            <a class="button" href="{{ route('admin.providers.edit', $provider) }}">{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route('admin.providers.test', $provider) }}">
                                @csrf
                                <button class="button" type="submit">{{ __('Test') }}</button>
                            </form>
                            <form method="POST" action="{{ route('admin.providers.'.($provider->enabled ? 'disable' : 'enable'), $provider) }}">
                                @csrf
                                <button class="button" type="submit">{{ $provider->enabled ? __('Disable') : __('Enable') }}</button>
                            </form>
                            <form method="POST" action="{{ route('admin.providers.destroy', $provider) }}">
                                @csrf
                                @method('DELETE')
                                <button class="button" type="submit">{{ __('Delete') }}</button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-page>
@endsection
