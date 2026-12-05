@extends('layouts.app')

@section('title', __('Remove enrichment').' · '.config('app.name'))

@section('content')
    <x-page :narrow="true" :title="__('Remove the enrichment of :name?', ['name' => $name])">
        <p>{{ __('The facts from :source (id :id) leave the graph, and entities only this enrichment added are removed with them. It is not queued again until you enrich it again.', ['source' => $enrichment->source->label(), 'id' => $enrichment->external_id]) }}</p>

        <form class="admin-users__form" method="POST" action="{{ route('admin.enrichment.destroy', $enrichment) }}">
            @csrf
            @method('DELETE')
            <button class="button" type="submit">{{ __('Remove') }}</button>
            <a href="{{ route('admin.enrichment.index') }}">{{ __('Cancel') }}</a>
        </form>
    </x-page>
@endsection
