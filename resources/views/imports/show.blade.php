@extends('layouts.app')

@section('title', $batch->original_name.' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ $batch->original_name }}</h1>
    <p class="shell__lede"><a href="{{ route('imports.index') }}">{{ __('All imports') }}</a> · <span class="imports__status">{{ $batch->status->value }}</span> · {{ __(':count rows', ['count' => $batch->total_rows]) }}</p>

    @if (session('status'))
        <p class="capture__notice" role="status">{{ session('status') }}</p>
    @endif
    @error('undo')<p class="capture__error" role="alert">{{ $message }}</p>@enderror
    @if ($errors->has('mapping'))<p class="capture__error" role="alert">{{ $errors->first('mapping') }}</p>@endif

    @if ($running || session('queued'))
        @include('imports._progress')
    @endif

    @if ($batch->counts !== null && in_array($batch->status->value, ['review', 'failed', 'done'], true))
        <p><a class="button" href="{{ route('imports.review', $batch) }}">{{ __('Review') }}</a></p>
    @endif

    @if ($mayManage && $batch->status->value === 'done')
        <p><a class="button" href="{{ route('imports.undo.confirm', $batch) }}">{{ __('Undo') }}</a></p>
    @endif

    @include('imports._preview')

    @if ($mayWrite && ! $running && in_array($batch->status->value, ['uploaded', 'review', 'failed'], true))
        @include('imports._mapping')
    @endif
@endsection
