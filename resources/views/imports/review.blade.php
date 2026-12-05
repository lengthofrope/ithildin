@extends('layouts.app')

@section('title', __('Review').' · '.$batch->original_name.' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Review :file', ['file' => $batch->original_name]) }}</h1>
    <p class="shell__lede"><a href="{{ route('imports.show', $batch) }}">{{ __('Back to the batch') }}</a> · <span class="imports__status">{{ $batch->status->value }}</span></p>

    @if (session('status'))
        <p class="capture__notice" role="status">{{ session('status') }}</p>
    @endif
    @error('review')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

    @if ($batch->counts === null)
        <p class="shell__lede">{{ __('This batch has no proposals to review yet.') }}</p>
    @else
        <section class="imports__summary" aria-labelledby="import-summary-title">
            <h2 class="capture__title" id="import-summary-title">{{ __('Summary') }}</h2>
            <p class="imports__meta">{{ __(':new new, :matched matched, :conflict in conflict, :duplicate duplicate, :skipped skipped', $batch->counts) }}</p>
        </section>

        @if ($mayReview)
            @include('imports._decisions')
        @endif
    @endif
@endsection
