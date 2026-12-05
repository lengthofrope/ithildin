@extends('layouts.app')

@section('title', __('Models').' · '.config('app.name'))

@php
    use App\ModelProviders\EmbeddingSwitchStatus;
    use App\ModelProviders\ModelSettingsOverview;

    $scopeKey = ModelSettingsOverview::scopeKey($realm);
    $status = (string) session('status');
@endphp

@section('content')
    <x-page class="admin-models page--stack" :title="__('Models')" :lede="__('Which model serves each role, by default and per realm.')">
        <x-slot:actions>
            <a class="button" href="{{ route('admin.providers.index') }}">{{ __('Model providers') }}</a>
        </x-slot:actions>

        @if ($status === 'model-updated')
            <p class="account__notice" role="status">{{ __('Model settings saved.') }}</p>
        @elseif ($status === 'model-measured')
            <p class="account__notice" role="status">{{ __('Measurement recorded.') }}</p>
        @elseif ($status === 'switch-retried')
            <p class="account__notice" role="status">{{ __('Embedding switch queued again.') }}</p>
        @endif

        @foreach (['model', 'local_only', 'tokens_per_second'] as $field)
            @error($field)
                <p class="form__error" role="alert">{{ $message }}</p>
            @enderror
        @endforeach

        <nav class="admin-models__tabs" aria-label="{{ __('Settings scope') }}">
            <a class="admin-models__tab" href="{{ route('admin.models.show', ['scope' => 'defaults']) }}" @if ($realm === null) aria-current="page" @endif>{{ __('Defaults') }}</a>
            @foreach ($overview->realms as $tabRealm)
                <a class="admin-models__tab" href="{{ route('admin.models.show', ['scope' => $tabRealm->id]) }}" @if ($realm?->is($tabRealm)) aria-current="page" @endif>{{ $tabRealm->name }}</a>
            @endforeach
        </nav>

        @if ($realm !== null)
            <section class="admin-models__card">
                <h2 class="account__subtitle">{{ __('Local models only') }}</h2>
                <p class="form__hint">{{ $realm->local_models_only ? __('This realm only uses models that run on this machine.') : __('This realm may use external models.') }}</p>
                <form method="POST" action="{{ route('admin.models.local-only', $realm) }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="local_only" value="{{ $realm->local_models_only ? '0' : '1' }}">
                    <button class="button" type="submit">{{ $realm->local_models_only ? __('Allow external models') : __('Allow only local models') }}</button>
                </form>
            </section>
        @endif

        @foreach ($roles as $role)
            @php($entry = $overview->for($realm, $role))
            @php($switch = $entry['switch'])
            <section class="admin-models__card">
                <h2 class="account__subtitle">{{ __(ucfirst($role->value)) }}</h2>
                <p class="form__hint">
                    {{ __('Now') }}: {{ $entry['model'] ? $entry['model']->provider->name.' · '.$entry['model']->name : __('Not configured') }}@if ($entry['inherited']) ({{ __('default') }})@endif
                </p>

                <form class="admin-models__form" method="POST" action="{{ route('admin.models.update-role', $role->value) }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="scope" value="{{ $scopeKey }}">
                    <label class="form__label" for="model-{{ $role->value }}">{{ __('Model') }}</label>
                    <select class="form__input" id="model-{{ $role->value }}" name="model_id">
                        @if ($realm !== null)
                            <option value="" @selected($entry['inherited'])>{{ __('Use defaults') }}</option>
                        @endif
                        @foreach ($entry['selectable'] as $choice)
                            <option value="{{ $choice->id }}" @selected(! $entry['inherited'] && $entry['model']?->is($choice))>{{ $choice->provider->name }} · {{ $choice->name }}</option>
                        @endforeach
                    </select>
                    <button class="button button--primary" type="submit">{{ __('Save') }}</button>
                </form>

                <p class="admin-models__leaves"><strong>{{ __('Leaves this machine') }}:</strong> {{ __($entry['leaves']) }}</p>

                @if ($role->value === 'embeddings')
                    <p class="form__hint">{{ __('Switching the embeddings model re-embeds all notes of this realm; search keeps the old model until it is done.') }}</p>

                    @if ($switch !== null)
                        <div class="admin-models__switch">
                            <p>
                                {{ $switch->status === EmbeddingSwitchStatus::Failed ? __('Switch to :model failed', ['model' => $switch->toModel->name]) : __('Switching to :model', ['model' => $switch->toModel->name]) }}:
                                {{ $switch->embedded }} {{ __('of') }} {{ $switch->total }}
                            </p>
                            <progress max="{{ max($switch->total, 1) }}" value="{{ $switch->embedded }}"></progress>
                            @if ($switch->status === EmbeddingSwitchStatus::Failed)
                                @if ($switch->error)<p class="form__error">{{ $switch->error }}</p>@endif
                                <form method="POST" action="{{ route('admin.models.retry-switch', $switch) }}">
                                    @csrf
                                    <button class="button" type="submit">{{ __('Retry') }}</button>
                                </form>
                            @endif
                        </div>
                    @endif
                @endif
            </section>
        @endforeach

        @if ($realm === null && $ollama !== null)
            <section class="admin-models__card">
                <h2 class="account__subtitle">{{ $ollama->name }}</h2>
                <p class="form__hint">{{ __('Base URL') }}: {{ $ollama->base_url }}</p>
                <p class="form__hint">
                    @if ($measurement)
                        {{ __('Last measurement') }} ({{ $measurement->created_at->diffForHumans() }}): {{ $measurement->message }}
                    @else
                        {{ __('Not measured yet.') }}
                    @endif
                </p>
                <form method="POST" action="{{ route('admin.models.measure') }}">
                    @csrf
                    <button class="button" type="submit">{{ __('Measure tokens per second') }}</button>
                </form>
            </section>
        @endif

        <section class="admin-models__calls">
            <h2 class="account__subtitle">{{ __('Recent calls') }}</h2>
            @if ($calls->isEmpty())
                <x-empty :title="__('No model calls yet')">{{ __('Calls to models appear here once a note is embedded or a question is asked.') }}</x-empty>
            @else
                <table class="admin-models__table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('When') }}</th>
                            <th scope="col">{{ __('Realm') }}</th>
                            <th scope="col">{{ __('Role') }}</th>
                            <th scope="col">{{ __('Provider') }}</th>
                            <th scope="col">{{ __('Model') }}</th>
                            <th scope="col">{{ __('Duration (ms)') }}</th>
                            <th scope="col">{{ __('Result') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($calls as $call)
                            <tr data-call-row @class(['admin-models__failed' => ! $call->succeeded])>
                                <td>{{ $call->created_at->diffForHumans() }}</td>
                                <td>{{ $realmNames[$call->realm_id] ?? '' }}</td>
                                <td>{{ $call->role->value }}</td>
                                <td>{{ $call->provider->name }}</td>
                                <td>{{ $call->providerModel->name }}</td>
                                <td>{{ $call->duration_ms }}</td>
                                <td>{{ $call->succeeded ? __('OK') : __('Failed') }}@if ($call->error_class): {{ class_basename($call->error_class) }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </x-page>
@endsection
