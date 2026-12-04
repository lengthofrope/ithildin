@extends('layouts.app')

@section('content')
    <h1 class="shell__title">{{ config('app.name') }}</h1>
    <p class="shell__lede">{{ __('Type it plainly. The structure is Ithildin\'s job.') }}</p>
@endsection
