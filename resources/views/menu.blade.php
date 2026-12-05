@extends('layouts.app')

@section('title', __('More').' · '.config('app.name'))

@section('content')
    <x-page :title="__('More')" narrow>
        @include('layouts.partials.menu-groups')
    </x-page>
@endsection
