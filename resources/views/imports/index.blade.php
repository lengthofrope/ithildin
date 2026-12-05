@extends('layouts.app')

@section('title', __('Import').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Import') }}</h1>

    @if ($realm === null)
        <p class="shell__lede">{{ __('Choose a realm to import into.') }}</p>
    @else
        <p class="shell__lede">{{ __(':realm realm', ['realm' => $realm->name]) }}</p>

        @if (session('status'))
            <p class="capture__notice" role="status">{{ session('status') }}</p>
        @endif

        <p class="shell__lede"><a href="{{ route('imports.word.index') }}">{{ __('Word imports') }}</a></p>

        @if ($mayWrite)
            @if ($pending)
                @include('imports._sheet')
            @endif
            @include('imports._upload')
        @endif

        @if ($batches->isEmpty())
            <p class="shell__lede">{{ __('No imports in :realm yet.', ['realm' => $realm->name]) }}</p>
        @else
            <ul class="imports__batches">
                @foreach ($batches as $batch)
                    <li class="imports__batch">
                        <h2 class="imports__name"><a href="{{ route('imports.show', $batch) }}">{{ $batch->original_name }}</a></h2>
                        <p class="imports__meta">
                            <span class="imports__status">{{ $batch->status->value }}</span>
                            @if ($batch->preset) · {{ $batch->preset->name }} @endif
                            · {{ $batch->created_at->format('Y-m-d H:i') }}
                        </p>
                        @if ($batch->counts)
                            <p class="imports__meta">{{ __(':new new, :matched matched, :conflict in conflict, :duplicate duplicate, :skipped skipped', $batch->counts) }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
@endsection
