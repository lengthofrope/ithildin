@extends('layouts.app')

@section('title', __('Notes').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Notes') }}</h1>
    @if ($notes === null)
        <p class="shell__lede">{{ __('Choose a realm to see its notes.') }}</p>
    @elseif ($notes->isEmpty())
        <p class="shell__lede">{{ __('No notes in :realm yet.', ['realm' => $realm->name]) }}</p>
    @else
        <p class="shell__lede">{{ __(':realm realm', ['realm' => $realm->name]) }}</p>
        @include('notes._rows', ['notes' => $notes])
        <nav class="notes__pages" aria-label="{{ __('Pages') }}">
            @if ($notes->previousPageUrl())
                <a class="button" href="{{ $notes->previousPageUrl() }}" rel="prev">{{ __('Newer') }}</a>
            @endif
            @if ($notes->nextPageUrl())
                <a class="button" href="{{ $notes->nextPageUrl() }}" rel="next">{{ __('Older') }}</a>
            @endif
        </nav>
    @endif
@endsection
