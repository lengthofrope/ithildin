@extends('layouts.app')

@section('title', __('Search').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Search')" :lede="$realm ? __(':realm realm', ['realm' => $realm->name]) : null">
        @if ($realm === null)
            <x-empty>{{ __('Choose a realm to search.') }}</x-empty>
        @else
            <form class="ask__form" method="GET" action="{{ route('search') }}" role="search">
                <label class="capture__label" for="search-q">{{ __('Search') }}</label>
                <input class="capture__text" id="search-q" type="search" name="q" value="{{ $query }}" maxlength="{{ \App\Http\Controllers\SearchController::MAX_QUERY_LENGTH }}" required>
                @error('q')
                    <p class="capture__error" role="alert">{{ $message }}</p>
                @enderror
                <button class="button button--primary" type="submit">{{ __('Search') }}</button>
            </form>

            @if ($results !== null)
                @if ($results['entities'] === [] && $results['notes'] === [])
                    <x-empty class="ask__state" role="status">{{ __('Nothing found') }}</x-empty>
                @else
                    @if ($results['entities'] !== [])
                        <h2 class="ask__sources-title">{{ __('Entities') }}</h2>
                        <ul class="ask__source-list">
                            @foreach ($results['entities'] as $entity)
                                <li class="ask__source">
                                    @if ($entity['label'] === 'Person')
                                        <a href="{{ route('graph.people.show', $entity['id']) }}"><span class="ask__kind">{{ $entity['label'] }}</span> <span>{{ $entity['name'] }}</span></a>
                                    @else
                                        <span><span class="ask__kind">{{ $entity['label'] }}</span> <span>{{ $entity['name'] }}</span></span>
                                    @endif
                                    @if ($entity['origin'] === 'enrichment')
                                        <span class="ask__enrichment">{{ __('Added by enrichment') }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($results['notes'] !== [])
                        <h2 class="ask__sources-title">{{ __('Notes') }}</h2>
                        <ul class="ask__source-list">
                            @foreach ($results['notes'] as $note)
                                <li class="ask__source">
                                    <a href="{{ route('notes.show', $note['id']) }}">
                                        <time datetime="{{ $note['created_at'] }}">{{ \Illuminate\Support\Carbon::parse($note['created_at'])->format('j M Y') }}</time>
                                        <span>{{ \Illuminate\Support\Str::limit($note['excerpt'], 140) }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            @endif
        @endif
    </x-page>
@endsection
