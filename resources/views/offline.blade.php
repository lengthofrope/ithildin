@extends('layouts.app')

@section('title', __('Offline').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('You are offline') }}</h1>
    <p class="shell__lede">{{ __('The shell is available offline. Pages that need the server will load again when the connection returns.') }}</p>
@endsection
