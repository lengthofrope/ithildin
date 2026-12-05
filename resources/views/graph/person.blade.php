@extends('layouts.app')

@section('title', $person['name'].' · '.config('app.name'))

@section('content')
    <x-page :title="$person['name'].($person['birth_year'] ? ' ('.$person['birth_year'].')' : '')" :lede="__(':realm realm', ['realm' => $realm->name])">
    <p class="graph__meta"><a class="graph__link" href="{{ route('graph.people') }}">{{ __('People and facts') }}</a></p>
    @if ($person['aliases'] !== [])
        <p class="graph__meta">{{ __('Also known as :aliases', ['aliases' => implode(', ', $person['aliases'])]) }}</p>
    @endif

    @if (session('status'))
        <p class="capture__notice" role="status">{{ session('status') }}</p>
    @endif
    @error('fact')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

    <form class="graph__filter form-grid" method="GET" action="{{ route('graph.people.show', $person['id']) }}">
        <div class="field">
            <label for="fact-on">{{ __('Valid on') }}</label>
            <input class="capture__text" id="fact-on" name="on" type="date" value="{{ $on }}" @error('on') aria-invalid="true" @enderror>
        </div>
        <div class="field">
            <label for="fact-from">{{ __('Period from') }}</label>
            <input class="capture__text" id="fact-from" name="from" type="date" value="{{ $from }}" @error('from') aria-invalid="true" @enderror>
        </div>
        <div class="field">
            <label for="fact-to">{{ __('Period to') }}</label>
            <input class="capture__text" id="fact-to" name="to" type="date" value="{{ $to }}" @error('to') aria-invalid="true" @enderror>
        </div>
        @foreach (['on', 'from', 'to'] as $field)
            @error($field)<p class="capture__error" role="alert">{{ $message }}</p>@enderror
        @endforeach
        <div class="graph__filter-actions">
            <button class="button button--primary" type="submit">{{ __('Show facts') }}</button>
            <a class="button" href="{{ route('graph.people.show', $person['id']) }}">{{ __('Now') }}</a>
        </div>
    </form>

    @if ($facts === [])
        <x-empty>{{ __('No facts hold for this moment.') }}</x-empty>
    @else
        <ul class="graph__facts">
            @foreach ($facts as $fact)
                @include('graph._fact', ['fact' => $fact, 'personName' => $person['name']])
            @endforeach
        </ul>
    @endif
    </x-page>
@endsection
