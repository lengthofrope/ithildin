@extends('layouts.app')

@section('title', __('Document import').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Document import') }}</h1>

    @if ($realm === null)
        <p class="shell__lede">{{ __('Choose a realm to import into.') }}</p>
    @else
        <p class="shell__lede"><a href="{{ route('imports.index') }}">{{ __('All imports') }}</a> · {{ __(':realm realm', ['realm' => $realm->name]) }}</p>

        @if (session('status'))
            <p class="capture__notice" role="status">{{ session('status') }}</p>
        @endif

        @include('imports.word._rejected', ['rejected' => $rejected])

        @if ($mayWrite)
            <section class="graph__form-card" aria-labelledby="word-upload-title">
                <h2 class="capture__title" id="word-upload-title">{{ __('Upload documents') }}</h2>
                <form class="graph__form" method="POST" action="{{ route('imports.word.store') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="capture__label" for="word-files">{{ __('DOCX or PDF files') }}</label>
                    <input class="capture__text" id="word-files" name="files[]" type="file" accept=".docx,.pdf" multiple required @error('files') aria-invalid="true" aria-describedby="word-files-error" @enderror>
                    @error('files')<p class="capture__error" id="word-files-error" role="alert">{{ $message }}</p>@enderror
                    @error('files.*')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

                    @include('graph._visibility', ['bag' => 'default', 'id' => 'word-visibility'])
                    <button class="button button--primary" type="submit">{{ __('Import') }}</button>
                </form>
            </section>
        @endif

        @if ($batches->isEmpty())
            <p class="shell__lede">{{ __('No document imports in :realm yet.', ['realm' => $realm->name]) }}</p>
        @else
            <ul class="imports__batches">
                @foreach ($batches as $batch)
                    <li class="imports__batch">
                        <h2 class="imports__name"><a href="{{ route('imports.word.show', $batch) }}">{{ $batch->original_name }}</a></h2>
                        <p class="imports__meta">
                            <span class="imports__status">{{ $batch->status->value }}</span>
                            · {{ __(':notes notes', ['notes' => $batch->counts['notes'] ?? 0]) }}
                            · {{ $batch->created_at->format('Y-m-d H:i') }}
                        </p>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
@endsection
