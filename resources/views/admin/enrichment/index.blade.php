@extends('layouts.app')

@section('title', __('Enrichment').' · '.config('app.name'))

@section('content')
    <x-page class="page--stack" :title="__('Enrichment')" :lede="__('What the external databases added to :realm, per entity. Removing an enrichment takes its facts off the graph; it is not queued again until you enrich it again.', ['realm' => $realm->name])">
        @php($notices = ['retried' => 'Queued again.', 'reenriched' => 'Queued again.', 'removed' => 'Enrichment removed.'])
        @if (isset($notices[session('status')]))
            <p class="account__notice" role="status">{{ __($notices[session('status')]) }}</p>
        @endif

        @error('enrichment')
            <p class="form__error" role="alert">{{ $message }}</p>
        @enderror

        @if ($enrichments->isEmpty())
            <x-empty :title="__('Nothing was enriched yet')">{{ __('Entities with an external id appear here once enrichment is switched on and has looked them up.') }}</x-empty>
        @else
            <ul class="admin-enrichment__counts">
                @foreach ($statuses as $status)
                    <li class="admin-enrichment__count">{{ __(ucfirst(str_replace('_', ' ', $status->value))) }} <strong>{{ $counts[$status->value] ?? 0 }}</strong></li>
                @endforeach
            </ul>

            <div class="admin-enrichment__scroll">
                <table class="admin-models__table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Entity') }}</th>
                            <th scope="col">{{ __('Source') }}</th>
                            <th scope="col">{{ __('External id') }}</th>
                            <th scope="col">{{ __('Status') }}</th>
                            <th scope="col">{{ __('Reason') }}</th>
                            <th scope="col">{{ __('When') }}</th>
                            <th scope="col">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($enrichments as $enrichment)
                            @php($name = $names[$enrichment->node_id] ?? $enrichment->node_id)
                            <tr>
                                <th scope="row">{{ $name }}</th>
                                <td>{{ $enrichment->source->label() }}</td>
                                <td>{{ $enrichment->external_id }}</td>
                                <td>
                                    @if ($enrichment->status === \App\Enrichment\EnrichmentStatus::Failed)
                                        <span class="admin-enrichment__failed">{{ __('Enrichment failed') }}</span>
                                    @else
                                        {{ __(ucfirst(str_replace('_', ' ', $enrichment->status->value))) }}
                                    @endif
                                </td>
                                <td>{{ $enrichment->reason }}</td>
                                <td><time datetime="{{ $enrichment->updated_at->toIso8601String() }}">{{ $enrichment->updated_at->format('Y-m-d H:i') }}</time></td>
                                <td class="admin-enrichment__actions">
                                    @if (in_array($enrichment->status, [\App\Enrichment\EnrichmentStatus::Failed, \App\Enrichment\EnrichmentStatus::Skipped, \App\Enrichment\EnrichmentStatus::NotFound], true))
                                        <form method="POST" action="{{ route('admin.enrichment.retry', $enrichment) }}">
                                            @csrf
                                            <button class="button" type="submit">{{ __('Retry') }}<span class="admin-users__sr"> {{ $name }}</span></button>
                                        </form>
                                    @endif
                                    @if ($enrichment->status === \App\Enrichment\EnrichmentStatus::Removed)
                                        <form method="POST" action="{{ route('admin.enrichment.reenrich', $enrichment) }}">
                                            @csrf
                                            <button class="button" type="submit">{{ __('Enrich again') }}<span class="admin-users__sr"> {{ $name }}</span></button>
                                        </form>
                                    @elseif ($enrichment->status !== \App\Enrichment\EnrichmentStatus::Running)
                                        <a class="button" href="{{ route('admin.enrichment.confirm-remove', $enrichment) }}">{{ __('Remove') }}<span class="admin-users__sr"> {{ $name }}</span></a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-page>
@endsection
