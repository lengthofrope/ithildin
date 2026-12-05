@extends('layouts.app')

@section('title', $batch->original_name.' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ $batch->original_name }}</h1>
    <p class="shell__lede"><a href="{{ route('imports.index') }}">{{ __('All imports') }}</a> · <span class="imports__status">{{ $batch->status->value }}</span> · {{ __(':count rows', ['count' => $batch->total_rows]) }}</p>

    @if (session('status'))
        <p class="capture__notice" role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->has('mapping'))<p class="capture__error" role="alert">{{ $errors->first('mapping') }}</p>@endif

    @include('imports._preview')

    @if ($mayWrite)
        @include('imports._mapping')
    @endif
@endsection
