@extends('layouts.app')

@section('title', __('Data').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Data')" :lede="__('The notes you wrote, per realm.')">
        @forelse ($sections as $section)
            <section class="account-data__realm" aria-labelledby="data-realm-{{ $section['realm']->id }}">
                <h2 id="data-realm-{{ $section['realm']->id }}" class="account-data__heading">{{ $section['realm']->name }}</h2>
                @if ($section['notes']->isEmpty())
                    <x-empty>{{ __('No notes of yours in :realm yet.', ['realm' => $section['realm']->name]) }}</x-empty>
                @else
                    @include('notes._rows', ['notes' => $section['notes'], 'switchRealm' => true, 'activeRealmId' => $activeRealmId])
                @endif
            </section>
        @empty
            <x-empty>{{ __('You are not a member of any realm yet.') }}</x-empty>
        @endforelse
    </x-page>
@endsection
