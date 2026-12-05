@extends('layouts.app')

@section('title', __('Undo import').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Undo :file?', ['file' => $batch->original_name]) }}</h1>
    <p class="shell__lede">{{ __('This withdraws the notes of the import: they disappear from search, Ask and lists, and the facts approved from them leave the graph. The documents can be imported again afterwards.') }}</p>

    <form class="graph__form" method="POST" action="{{ route('imports.word.undo.destroy', $batch) }}">
        @csrf
        @method('DELETE')
        <button class="button button--primary" type="submit">{{ __('Undo import') }}</button>
        <a class="button" href="{{ route('imports.word.show', $batch) }}">{{ __('Cancel') }}</a>
    </form>
@endsection
