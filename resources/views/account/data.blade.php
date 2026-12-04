@extends('layouts.app')

@section('title', __('Data').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Data') }}</h1>
    <p class="shell__lede">{{ __('The notes you wrote, per realm.') }}</p>
    @forelse ($sections as $section)
        <section class="account-data__realm" aria-labelledby="data-realm-{{ $section['realm']->id }}">
            <h2 id="data-realm-{{ $section['realm']->id }}" class="account-data__heading">{{ $section['realm']->name }}</h2>
            @if ($section['notes']->isEmpty())
                <p class="shell__lede">{{ __('No notes of yours in :realm yet.', ['realm' => $section['realm']->name]) }}</p>
            @else
                @include('notes._rows', ['notes' => $section['notes'], 'switchRealm' => true, 'activeRealmId' => $activeRealmId])
            @endif
        </section>
    @empty
        <p class="shell__lede">{{ __('You are not a member of any realm yet.') }}</p>
    @endforelse
@endsection
