@extends('layouts.app')

@section('title', $batch->original_name.' · '.config('app.name'))

@section('content')
    <x-page :title="$batch->original_name">
        <x-slot:actions>
            <a class="button" href="{{ route('imports.index') }}">{{ __('All imports') }}</a>
            @if ($batch->counts !== null && in_array($batch->status->value, ['review', 'failed', 'done'], true))
                <a class="button" href="{{ route('imports.review', $batch) }}">{{ __('Review') }}</a>
            @endif
            @if ($mayManage && $batch->status->value === 'done')
                <a class="button" href="{{ route('imports.undo.confirm', $batch) }}">{{ __('Undo') }}</a>
            @endif
        </x-slot:actions>

        <p class="imports__meta"><span class="imports__status">{{ $batch->status->value }}</span> · {{ __(':count rows', ['count' => $batch->total_rows]) }}</p>

        @if (session('status'))
            <p class="capture__notice" role="status">{{ session('status') }}</p>
        @endif
        @error('undo')<p class="capture__error" role="alert">{{ $message }}</p>@enderror
        @if ($errors->has('mapping'))<p class="capture__error" role="alert">{{ $errors->first('mapping') }}</p>@endif

        @php($progressShown = $running || session('queued'))
        @if ($progressShown)
            @include('imports._progress')
        @endif

        @if ($batch->counts !== null)
            <dl class="imports__stats">
                @foreach (['new' => __('New'), 'matched' => __('Matched'), 'conflict' => __('Conflict'), 'duplicate' => __('Duplicate'), 'skipped' => __('Skipped')] as $key => $label)
                    <div class="imports__stat">
                        <dt>{{ $label }}</dt>
                        <dd>{{ $batch->counts[$key] ?? 0 }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif

        @include('imports._preview')

        @if ($mayWrite && ! $running && in_array($batch->status->value, ['uploaded', 'review', 'failed'], true))
            @include('imports._suggestion')
            @include('imports._mapping')
        @endif
    </x-page>
@endsection
