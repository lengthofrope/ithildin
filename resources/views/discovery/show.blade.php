@extends('layouts.app')

@section('content')
    <x-page :title="__('Discovery')" :lede="__('Connections nobody wrote down, found by comparing what the realm knows.')">
        @if (! $realm || ($discovery['suggestions'] === [] && $discovery['clusters'] === []))
            <x-empty :title="__('Nothing found yet.')">{{ __('Nothing found yet. Suggestions and clusters appear after the nightly run, once enough shared interests are on record.') }}</x-empty>
        @else
            @if ($discovery['computedAt'])
                <p class="discovery__computed">{{ __('Computed :date', ['date' => $discovery['computedAt']->format('Y-m-d H:i')]) }}</p>
            @endif

            @if ($discovery['clusters'] !== [])
                <section class="discovery" aria-labelledby="discovery-clusters">
                    <h2 class="capture__title" id="discovery-clusters">{{ __('Interest clusters') }}</h2>
                    <ul class="discovery__list">
                        @foreach ($discovery['clusters'] as $cluster)
                            <li class="discovery__item">
                                <p class="discovery__text">{{ trans_choice('A cluster of :count person|A cluster of :count people', count($cluster->members)) }}</p>
                                <ul class="discovery__chips">
                                    @foreach ($cluster->members as $member)
                                        <li><a href="{{ route('graph.people.show', $member['id']) }}">{{ $member['name'] }}</a></li>
                                    @endforeach
                                </ul>
                                <p class="discovery__interests">{{ __('Shared: :interests', ['interests' => collect($cluster->interests)->pluck('name')->implode(', ')]) }}</p>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($discovery['suggestions'] !== [])
                <section class="discovery" aria-labelledby="discovery-suggestions">
                    <h2 class="capture__title" id="discovery-suggestions">{{ __('You might both like') }}</h2>
                    <ul class="discovery__list">
                        @foreach ($discovery['suggestions'] as $suggestion)
                            @include('discovery._suggestion', ['suggestion' => $suggestion])
                        @endforeach
                    </ul>
                </section>
            @endif
        @endif
    </x-page>
@endsection
