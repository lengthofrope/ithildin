@extends('layouts.app')

@section('title', __('Graph').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Graph')" :lede="__(':realm realm', ['realm' => $realm->name])">
    @php
        $names = collect($nodes)->pluck('name', 'id');
    @endphp
    <section class="explore" data-graph-explorer
        data-neighbourhood-url="{{ route('explore.neighbourhood', '__ID__') }}"
        data-overview-url="{{ route('explore.overview') }}"
        data-search-url="{{ route('explore.search') }}"
        data-node-page-url="{{ route('graph.people.show', '__ID__') }}"
        data-explore-url="{{ route('explore.show', ['node' => '__ID__']) }}"
        data-note-url="{{ route('notes.show', '__ID__') }}"
        data-start-node="{{ $start['id'] ?? '' }}">
        <form class="explore__search" data-explore-search role="search">
            <label for="explore-search">{{ __('Search the graph') }}</label>
            <input class="capture__text" id="explore-search" type="search" autocomplete="off" data-explore-search-input>
            <ul class="explore__results" data-explore-search-results></ul>
        </form>
        <div class="explore__toolbar">
            <button class="button" type="button" data-explore-overview>{{ __('Whole graph') }}</button>
            <button class="button" type="button" data-explore-expand disabled>{{ __('Show neighbours') }}</button>
            <p class="explore__notice" role="status" data-explore-notice hidden></p>
        </div>
        <div class="explore__filters">
            <fieldset data-explore-labels><legend>{{ __('Kinds') }}</legend></fieldset>
            <fieldset data-explore-types><legend>{{ __('Relationships') }}</legend></fieldset>
        </div>
        <div class="explore__canvas" data-explore-canvas></div>
        <aside class="explore__details" data-explore-details hidden></aside>
        <details class="explore__list" data-explore-list open>
            <summary>{{ __('List view') }}</summary>
            @if ($start === null)
                <p class="graph__meta">{{ __('Search for a node to start.') }}</p>
            @endif
            @if ($cut)
                <p class="graph__meta">{{ __('Not every neighbour is shown.') }}</p>
            @endif
            <ul data-explore-list-nodes>
                @foreach ($nodes as $node)
                    <li data-node-id="{{ $node['id'] }}"><a class="graph__link" href="{{ $node['label'] === 'Person' ? route('graph.people.show', $node['id']) : route('explore.show', ['node' => $node['id']]) }}">{{ $node['name'] ?? $node['id'] }}</a> <span class="graph__meta">{{ $node['label'] }}</span></li>
                @endforeach
            </ul>
            <ul data-explore-list-edges>
                @foreach ($edges as $edge)
                    <li data-edge-id="{{ $edge['id'] }}">{{ $names[$edge['from']] ?? $edge['from'] }} {{ $edge['type'] }} {{ $names[$edge['to']] ?? $edge['to'] }}</li>
                @endforeach
            </ul>
        </details>
    </section>
    </x-page>
@endsection
