@extends('layouts.app')

@section('title', $batch->original_name.' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ $batch->original_name }}</h1>
    <p class="shell__lede"><a href="{{ route('imports.word.index') }}">{{ __('All document imports') }}</a> · <span class="imports__status">{{ $batch->status->value }}</span> · {{ __(':count chunks', ['count' => $batch->total_rows]) }}</p>

    @if (session('status'))
        <p class="capture__notice" role="status">{{ session('status') }}</p>
    @endif
    @error('undo')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

    @include('review._metrics', ['metrics' => $metrics])

    @include('imports.word._rejected', ['rejected' => $rejected])

    @if ($mayManage && $batch->status->value === 'done')
        <p><a class="button" href="{{ route('imports.word.undo.confirm', $batch) }}">{{ __('Undo') }}</a></p>
    @endif

    <ul class="imports__batches">
        @foreach ($rows as $row)
            <li class="imports__batch">
                <h2 class="imports__name">
                    @if ($row->note_id !== null && $row->status->value === 'written')
                        <a href="{{ route('notes.show', $row->note_id) }}">{{ $row->data['heading'] ?? __('Chunk :position', ['position' => $row->data['position']]) }}</a>
                    @else
                        {{ $row->data['heading'] ?? __('Chunk :position', ['position' => $row->data['position']]) }}
                    @endif
                </h2>
                <p class="imports__meta">
                    {{ $row->data['file'] }} · {{ __('position :position', ['position' => $row->data['position']]) }}
                    · <span class="imports__status">{{ $row->status->value === 'duplicate' ? __('Duplicate') : $row->status->value }}</span>
                </p>
            </li>
        @endforeach
    </ul>
@endsection
