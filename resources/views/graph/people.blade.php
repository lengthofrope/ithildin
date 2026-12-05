@extends('layouts.app')

@section('title', __('People and facts').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('People and facts') }}</h1>

    @if ($realm === null)
        <p class="shell__lede">{{ __('Choose a realm to see its people.') }}</p>
    @else
        <p class="shell__lede">{{ __(':realm realm', ['realm' => $realm->name]) }}</p>

        @if (session('status'))
            <p class="capture__notice" role="status">{{ session('status') }}</p>
        @endif

        @if ($mayWrite)
            @include('graph._forms')
        @endif

        @if ($people === [])
            <p class="shell__lede">{{ __('No people in :realm yet.', ['realm' => $realm->name]) }}</p>
        @else
            <ul class="graph__people">
                @foreach ($people as $person)
                    <li class="graph__person">
                        <h2 class="graph__name"><a class="graph__link" href="{{ route('graph.people.show', $person['id']) }}">{{ $person['name'] }}</a>@if ($person['birth_year']) <span class="graph__meta">({{ $person['birth_year'] }})</span>@endif @if (isset($memberNames[$person['id']]))<span class="graph__meta graph__member">{{ __('Member: :name', ['name' => $memberNames[$person['id']]]) }}</span>@endif</h2>
                        @if ($person['aliases'] !== [])
                            <p class="graph__meta">{{ __('Also known as :aliases', ['aliases' => implode(', ', $person['aliases'])]) }}</p>
                        @endif
                        @if ($person['relations'] !== [])
                            <ul class="graph__relations">
                                @foreach ($person['relations'] as $relation)
                                    <li>{{ __($relation['label']) }} {{ $relation['name'] }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
@endsection
