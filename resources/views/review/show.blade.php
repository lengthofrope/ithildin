@extends('layouts.app')

@section('title', __('Review note').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Review note')" :lede="null">
        <x-slot:actions><a class="button" href="{{ route('review.index') }}">{{ __('Back to the review queue') }}</a></x-slot:actions>
        <x-slot:aside>
            <section class="review__note-card" aria-labelledby="review-note-title">
                <h2 class="capture__title" id="review-note-title">{{ __('Note') }}</h2>
                <p class="review__text">{{ $extraction->note->text }}</p>
                <p class="review__meta">{{ $extraction->note->author?->name }} · {{ $extraction->note->created_at->format('Y-m-d H:i') }}</p>
            </section>
        </x-slot:aside>

        @error('review')<p class="capture__error" role="alert">{{ $message }}</p>@enderror
        @if (session('status'))
            <p class="capture__notice" role="status">{{ session('status') }}</p>
        @endif


        @unless ($open)
            <p class="capture__notice" role="status">{{ __('This extraction is no longer open for review (:status).', ['status' => $extraction->status->value]) }}</p>
        @endunless

        @if ($open)
            <form method="POST" action="{{ route('review.approve-all', $extraction) }}">
                @csrf
                <button class="button button--primary" type="submit">{{ __('Approve all') }}</button>
            </form>
        @endif

        @if ($closures->isNotEmpty())
            <section aria-labelledby="review-closures-title">
                <h2 class="capture__title" id="review-closures-title">{{ __('Facts to close') }}</h2>
                @foreach ($closures as $item)
                    @include('review._item', ['item' => $item])
                @endforeach
            </section>
        @endif

        <section aria-labelledby="review-nodes-title">
            <h2 class="capture__title" id="review-nodes-title">{{ __('Proposed nodes') }}</h2>
            @forelse ($nodes as $item)
                @include('review._item', ['item' => $item])
            @empty
                <p class="shell__lede">{{ __('No nodes proposed.') }}</p>
            @endforelse
        </section>

        <section aria-labelledby="review-edges-title">
            <h2 class="capture__title" id="review-edges-title">{{ __('Proposed edges') }}</h2>
            @forelse ($edges as $item)
                @include('review._item', ['item' => $item])
            @empty
                <p class="shell__lede">{{ __('No edges proposed.') }}</p>
            @endforelse
        </section>

        @if ($dropped !== [])
            <section aria-labelledby="review-dropped-title">
                <h2 class="capture__title" id="review-dropped-title">{{ __('Dropped by the extraction') }}</h2>
                <ul class="review__list">
                    @foreach ($dropped as $drop)
                        <li class="review__entry review__entry--dropped">
                            <span class="review__kind">{{ $drop['kind'] ?? '' }}</span>
                            {{ $drop['key'] ?? '' }}: {{ $drop['reason'] ?? '' }}
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </x-page>
@endsection
