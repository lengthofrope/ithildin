@extends('layouts.app')

@section('title', __('Merge candidates').' · '.config('app.name'))

@section('content')
    <x-page class="page--stack" :title="__('Merge candidates')" :lede="__('A nightly check lists nodes of one kind that share a name or an alias. Merging folds the second node into the first: its facts and names move over. Dismissing keeps both nodes for good.')">
        @if (session('status') === 'merged')
            <p class="account__notice" role="status">{{ __('Nodes merged.') }}</p>
        @elseif (session('status') === 'dismissed')
            <p class="account__notice" role="status">{{ __('Pair dismissed.') }}</p>
        @endif

        @error('candidate')
            <p class="form__error" role="alert">{{ $message }}</p>
        @enderror

        @forelse ($candidates as $realmId => $pairs)
            <section class="account__section" aria-labelledby="pairs-{{ $realmId }}">
                <h2 class="account__heading" id="pairs-{{ $realmId }}">{{ $realms[$realmId]->name }}</h2>
                <ul class="account__list">
                    @foreach ($pairs as $pair)
                        @php($names = $pair->name_a.' / '.$pair->name_b)
                        <li class="account__item">
                            <p>{{ $pair->name_a }} / {{ $pair->name_b }} <span class="form__hint">{{ $pair->label }} · {{ __($pair->reason) }}</span></p>
                            <form method="POST" action="{{ route('admin.merge-candidates.merge', $pair) }}">
                                @csrf
                                <button class="button button--primary" type="submit">{{ __('Merge') }}<span class="admin-users__sr"> {{ $names }}</span></button>
                            </form>
                            <form method="POST" action="{{ route('admin.merge-candidates.dismiss', $pair) }}">
                                @csrf
                                <button class="button" type="submit">{{ __('Dismiss') }}<span class="admin-users__sr"> {{ $names }}</span></button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @empty
            <x-empty :title="__('No merge candidates')">{{ __('Pairs of nodes that share a name or an alias appear here after the nightly check.') }}</x-empty>
        @endforelse

        @if ($rareTypes->isNotEmpty())
            <section class="account__section" aria-labelledby="rare-types-title">
                <h2 class="account__heading" id="rare-types-title">{{ __('Rare relationship types') }}</h2>
                <p class="form__hint">{{ __('Types with fewer than :count valid edges; look for typos or near synonyms.', ['count' => $threshold]) }}</p>
                @foreach ($rareTypes as $realmId => $types)
                    <h3 class="account__subtitle">{{ $realms[$realmId]->name }}</h3>
                    <ul class="account__list">
                        @foreach ($types as $type => $edges)
                            <li class="account__item">{{ $type }} <span class="form__hint">{{ trans_choice(':count edge|:count edges', $edges) }}</span></li>
                        @endforeach
                    </ul>
                @endforeach
            </section>
        @endif
    </x-page>
@endsection
