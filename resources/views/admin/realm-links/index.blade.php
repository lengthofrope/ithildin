@extends('layouts.app')

@section('title', __('Realm links').' · '.config('app.name'))

@section('content')
    <x-page class="page--stack" :title="__('Realm links')" :lede="__('Linking two realms proposes SAME_AS links between nodes that describe the same thing. Nothing is linked until you approve it, and members only see the other realm when they are a member there too.')">
        @if (session('status') === 'realms-linked')
            <p class="account__notice" role="status">{{ __('Realms linked. Proposals appear below once they are found.') }}</p>
        @elseif (session('status') === 'realms-unlinked')
            <p class="account__notice" role="status">{{ __('Realms unlinked. Their SAME_AS links are closed.') }}</p>
        @elseif (session('status') === 'same-as-proposing')
            <p class="account__notice" role="status">{{ __('Looking for new proposals. They appear below once they are found.') }}</p>
        @elseif (session('status') === 'same-as-approved')
            <p class="account__notice" role="status">{{ __('SAME_AS link approved.') }}</p>
        @elseif (session('status') === 'same-as-rejected')
            <p class="account__notice" role="status">{{ __('Proposal rejected.') }}</p>
        @endif

        @foreach (['proposal', 'link'] as $field)
            @error($field)
                <p class="form__error" role="alert">{{ $message }}</p>
            @enderror
        @endforeach

        @if ($active->isEmpty())
            <x-empty :title="__('No realms are linked')">{{ __('Realms you link together appear here, with the proposed SAME_AS links between them. Link two realms with the form below.') }}</x-empty>
        @else
            <ul class="account__list">
                @foreach ($active as $link)
                    <li class="account__item account__item--stack">
                        <h2 class="account__subtitle">{{ $link->realmA->name }} ↔ {{ $link->realmB->name }}</h2>
                        <p class="form__hint">{{ __('Linked by :name on :date', ['name' => $link->linkedBy?->name ?? __('a removed user'), 'date' => $link->linked_at->toDateString()]) }}</p>

                        @php($open = $proposals->get($link->id, collect()))
                        @if ($open->isEmpty())
                            <x-empty>{{ __('No open proposals. New ones appear here when matching nodes are found in both realms.') }}</x-empty>
                        @else
                            <ul class="account__list" aria-label="{{ __('Proposals of :a and :b', ['a' => $link->realmA->name, 'b' => $link->realmB->name]) }}">
                                @foreach ($open as $proposal)
                                    @php($pair = $proposal->name_a.' ('.$link->realmA->name.') = '.$proposal->name_b.' ('.$link->realmB->name.')')
                                    <li class="account__item">
                                        <p>{{ $proposal->name_a }} <span class="form__hint">({{ $link->realmA->name }})</span> = {{ $proposal->name_b }} <span class="form__hint">({{ $link->realmB->name }}) · {{ $proposal->label }}</span></p>
                                        <form method="POST" action="{{ route('admin.realm-links.approve', $proposal) }}">
                                            @csrf
                                            <button class="button button--primary" type="submit">{{ __('Approve') }}<span class="admin-users__sr"> {{ $pair }}</span></button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.realm-links.reject', $proposal) }}">
                                            @csrf
                                            <button class="button" type="submit">{{ __('Reject') }}<span class="admin-users__sr"> {{ $pair }}</span></button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        <form method="POST" action="{{ route('admin.realm-links.propose', $link) }}">
                            @csrf
                            <button class="button" type="submit">{{ __('Propose again') }}<span class="admin-users__sr"> {{ __(':a and :b', ['a' => $link->realmA->name, 'b' => $link->realmB->name]) }}</span></button>
                        </form>
                        <a class="button" href="{{ route('admin.realm-links.confirm-unlink', $link) }}">{{ __('Unlink') }}<span class="admin-users__sr"> {{ __(':a and :b', ['a' => $link->realmA->name, 'b' => $link->realmB->name]) }}</span></a>
                    </li>
                @endforeach
            </ul>
        @endif

        <section class="account__section" aria-labelledby="new-link-title">
            <h2 class="account__heading" id="new-link-title">{{ __('Link two realms') }}</h2>
            <form class="form form-grid" method="POST" action="{{ route('admin.realm-links.store') }}">
                @csrf
                @foreach (['realm_a' => __('First realm'), 'realm_b' => __('Second realm')] as $field => $label)
                    <div class="form__field">
                        <label class="form__label" for="link-{{ $field }}">{{ $label }}</label>
                        <select class="form__input" id="link-{{ $field }}" name="{{ $field }}" required @error($field) aria-invalid="true" aria-describedby="link-{{ $field }}-error"@enderror>
                            @foreach ($realms as $realm)
                                <option value="{{ $realm->id }}" @selected((int) old($field) === $realm->id)>{{ $realm->name }}</option>
                            @endforeach
                        </select>
                        @error($field)
                            <p class="form__error" id="link-{{ $field }}-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                @endforeach
                <button class="button button--primary" type="submit">{{ __('Link realms') }}</button>
            </form>
        </section>

        @if ($past->isNotEmpty())
            <section class="account__section" aria-labelledby="past-links-title">
                <h2 class="account__heading" id="past-links-title">{{ __('Earlier links') }}</h2>
                <ul class="account__list">
                    @foreach ($past as $link)
                        <li class="account__item">
                            {{ $link->realmA->name }} ↔ {{ $link->realmB->name }}
                            <span class="form__hint">{{ __('Linked :linked, unlinked :unlinked by :name', ['linked' => $link->linked_at->toDateString(), 'unlinked' => $link->unlinked_at->toDateString(), 'name' => $link->unlinkedBy?->name ?? __('a removed user')]) }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </x-page>
@endsection
