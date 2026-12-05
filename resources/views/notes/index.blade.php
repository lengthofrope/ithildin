@extends('layouts.app')

@section('title', __('Notes').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Notes')" :lede="$realm ? __(':realm realm', ['realm' => $realm->name]) : null">
        @if ($notes === null)
            <x-empty>{{ __('Choose a realm to see its notes.') }}</x-empty>
        @elseif ($notes->isEmpty())
            <x-empty :title="__('No notes in :realm yet.', ['realm' => $realm->name])">{{ __('Notes you capture on Home appear here.') }}</x-empty>
        @else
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
    </x-page>
@endsection
