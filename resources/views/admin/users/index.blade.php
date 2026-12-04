@extends('layouts.app')

@section('title', __('Users and roles').' · '.config('app.name'))

@section('content')
    <div class="account">
        <h1 class="account__title">{{ __('Users and roles') }}</h1>
        <p class="account__lede">{{ $realm->name }}</p>
    </div>
@endsection
