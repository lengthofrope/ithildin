@extends('layouts.app')

@section('title', $person['name'].' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ $person['name'] }}@if ($person['birth_year']) <span class="graph__meta">({{ $person['birth_year'] }})</span>@endif</h1>
    <p class="shell__lede"><a class="graph__link" href="{{ route('graph.people') }}">{{ __('People and facts') }}</a> · {{ __(':realm realm', ['realm' => $realm->name]) }}</p>
    @if ($person['aliases'] !== [])
        <p class="graph__meta">{{ __('Also known as :aliases', ['aliases' => implode(', ', $person['aliases'])]) }}</p>
    @endif

    @if (session('status'))
        <p class="capture__notice" role="status">{{ session('status') }}</p>
    @endif
    @error('fact')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

    <form class="graph__filter" method="GET" action="{{ route('graph.people.show', $person['id']) }}">
        <label class="capture__label" for="fact-on">{{ __('Valid on') }}</label>
        <input class="capture__text" id="fact-on" name="on" type="date" value="{{ $on }}" @error('on') aria-invalid="true" @enderror>
        <label class="capture__label" for="fact-from">{{ __('Period from') }}</label>
        <input class="capture__text" id="fact-from" name="from" type="date" value="{{ $from }}" @error('from') aria-invalid="true" @enderror>
        <label class="capture__label" for="fact-to">{{ __('Period to') }}</label>
        <input class="capture__text" id="fact-to" name="to" type="date" value="{{ $to }}" @error('to') aria-invalid="true" @enderror>
        @foreach (['on', 'from', 'to'] as $field)
            @error($field)<p class="capture__error" role="alert">{{ $message }}</p>@enderror
        @endforeach
        <button class="button button--primary" type="submit">{{ __('Show facts') }}</button>
        <a class="button" href="{{ route('graph.people.show', $person['id']) }}">{{ __('Now') }}</a>
    </form>

    @if ($facts === [])
        <p class="shell__lede">{{ __('No facts hold for this moment.') }}</p>
    @else
        <ul class="graph__facts">
            @foreach ($facts as $fact)
                @include('graph._fact', ['fact' => $fact, 'personName' => $person['name']])
            @endforeach
        </ul>
    @endif
@endsection
