@extends('layouts.app')

@section('title', __('Review').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Review') }}</h1>

    @if ($realm === null)
        <p class="shell__lede">{{ __('Choose a realm to review.') }}</p>
    @else
        <p class="shell__lede">{{ __(':realm realm', ['realm' => $realm->name]) }}</p>

        @include('review._metrics', ['metrics' => $metrics])

        @error('review')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

        @if (session('status'))
            <p class="capture__notice" role="status">{{ session('status') }}</p>
        @endif

        @if ($open->isEmpty() && $failed->isEmpty())
            <p class="shell__lede">{{ __('Nothing to review in :realm.', ['realm' => $realm->name]) }}</p>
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
@endsection
