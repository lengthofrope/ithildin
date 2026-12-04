@extends('layouts.app')

@section('title', __('Not allowed').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Not allowed') }}</h1>
    <p class="shell__lede" role="alert">{{ $exception->getMessage() ?: __('You may not do this.') }}</p>
    <p class="shell__lede"><a href="{{ route('home') }}">{{ __('Back to home') }}</a></p>
@endsection
