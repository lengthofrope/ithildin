@extends('layouts.app')

@section('title', __('Review').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Review')" :lede="$realm ? __(':realm realm', ['realm' => $realm->name]) : null">
        @if ($realm === null)
            <x-empty>{{ __('Choose a realm to review.') }}</x-empty>
        @else
            @include('review._metrics', ['metrics' => $metrics])

            @error('review')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            @if (session('status'))
                <p class="capture__notice" role="status">{{ session('status') }}</p>
            @endif

            @if ($open->isEmpty() && $failed->isEmpty())
                <x-empty :title="__('Nothing to review in :realm.', ['realm' => $realm->name])">{{ __('Notes appear here after extraction, when the model has proposed people, places and relations for you to approve.') }}</x-empty>
            @endif

            @if ($open->isNotEmpty())
                <ul class="review__list">
                    @foreach ($open as $extraction)
                        <li class="review__entry">
                            <h2 class="review__note"><a href="{{ route('review.show', $extraction) }}">{{ \Illuminate\Support\Str::limit($extraction->note->text, 140) }}</a></h2>
                            <p class="review__meta">
                                {{ $extraction->note->author?->name }}
                                · {{ $extraction->note->created_at->format('Y-m-d H:i') }}
                                · {{ trans_choice(':count open item|:count open items', $extraction->open_items_count) }}
                            </p>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($failed->isNotEmpty())
                <h2 class="capture__title">{{ __('Failed extractions') }}</h2>
                <ul class="review__list">
                    @foreach ($failed as $extraction)
                        <li class="review__entry review__entry--failed">
                            <p class="review__note">{{ \Illuminate\Support\Str::limit($extraction->note->text, 140) }}</p>
                            <p class="review__meta">{{ $extraction->error }}</p>
                            <form method="POST" action="{{ route('review.requeue', $extraction) }}">
                                @csrf
                                <button class="button" type="submit">{{ __('Extract again') }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    </x-page>
@endsection
