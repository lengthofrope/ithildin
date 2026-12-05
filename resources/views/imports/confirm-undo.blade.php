@extends('layouts.app')

@section('title', __('Undo import').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Undo :file?', ['file' => $batch->original_name]) }}</h1>
    <p class="shell__lede">{{ __('This removes the edges of the import and the nodes it created that nothing else uses. The rows can be imported again afterwards.') }}</p>

    <form class="graph__form" method="POST" action="{{ route('imports.undo.destroy', $batch) }}">
        @csrf
        @method('DELETE')
        <button class="button button--primary" type="submit">{{ __('Undo import') }}</button>
        <a class="button" href="{{ route('imports.show', $batch) }}">{{ __('Cancel') }}</a>
    </form>
@endsection
