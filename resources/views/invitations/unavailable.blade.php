@extends('layouts.guest')

@section('title', __('Invitation').' · '.config('app.name'))

@section('content')
    <h1 class="guest__title">{{ __('Invitation') }}</h1>
    <p class="guest__lede" role="alert">{{ $message }}</p>
    <p class="guest__footnote">{{ __('Ask an admin for a new invite.') }}</p>
@endsection
