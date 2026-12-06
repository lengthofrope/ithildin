@extends('layouts.app')

@section('title', __('Import').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Import')" :lede="$realm ? __(':realm realm', ['realm' => $realm->name]) : __('Choose a realm to import into.')">
        @if ($realm !== null)
            <x-slot:actions>
                <a class="button" href="{{ route('imports.word.index') }}">{{ __('Document imports') }}</a>
            </x-slot:actions>

            @if (session('status'))
                <p class="capture__notice" role="status">{{ session('status') }}</p>
            @endif

            @if ($mayWrite)
                @if ($pending)
                    @include('imports._sheet')
                @endif
                @include('imports._upload')
            @endif

            @if ($batches->isEmpty())
                <x-empty :title="__('No imports in :realm yet.', ['realm' => $realm->name])">{{ __('Files you upload appear here, with their status and counts, so you can open a batch and review it.') }}</x-empty>
            @else
                <table class="imports__batch-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('File') }}</th>
                            <th scope="col">{{ __('Status') }}</th>
                            <th scope="col">{{ __('Date') }}</th>
                            <th scope="col">{{ __('Counts') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($batches as $batch)
                            <tr>
                                <td data-label="{{ __('File') }}">
                                    <a class="imports__name" href="{{ route('imports.show', $batch) }}" title="{{ $batch->original_name }}">{{ $batch->original_name }}</a>
                                    @if ($batch->preset)<span class="imports__meta">{{ $batch->preset->name }}</span>@endif
                                </td>
                                <td data-label="{{ __('Status') }}"><span class="imports__status">{{ $batch->status->value }}</span></td>
                                <td data-label="{{ __('Date') }}">{{ $batch->created_at->format('Y-m-d H:i') }}</td>
                                <td data-label="{{ __('Counts') }}">
                                    @if ($batch->counts)
                                        {{ __(':new new, :matched matched, :conflict in conflict, :duplicate duplicate, :skipped skipped', $batch->counts) }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    </x-page>
@endsection
