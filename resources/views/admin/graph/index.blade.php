@extends('layouts.app')

@section('title', __('Graph console').' · '.config('app.name'))

@section('content')
    <x-page class="admin-graph page--stack" :title="__('Graph console')" :lede="__('Read-only Cypher. Queries that would change the graph are refused.')">
        <form class="form" method="POST" action="{{ route('admin.graph.run') }}">
            @csrf
            <div class="form__field">
                <label class="form__label" for="graph-query">{{ __('Query') }}</label>
                <textarea class="form__input admin-graph__query" id="graph-query" name="query" rows="6" required @error('query') aria-invalid="true" aria-describedby="graph-query-error" @enderror>{{ old('query', $query) }}</textarea>
                @error('query')
                    <p class="form__error" id="graph-query-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <button class="button button--primary" type="submit">{{ __('Run query') }}</button>
        </form>

        @if ($error !== null)
            <p class="form__error" role="alert">{{ $error }}</p>
        @endif

        @if ($result !== null)
            @if ($result->rows === [])
                <x-empty>{{ __('No rows. The query ran, but nothing matched; results appear here when it returns rows.') }}</x-empty>
            @else
                <div class="admin-graph__scroll">
                    <table class="admin-graph__table">
                        <thead>
                            <tr>
                                @foreach ($result->columns as $column)
                                    <th scope="col">{{ $column }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result->rows as $row)
                                <tr>
                                    @foreach ($row as $value)
                                        <td>{{ \App\Graph\CypherResult::formatCell($value) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($result->truncated)
                    <p class="account__notice" role="status">{{ __('Only the first :count rows are shown.', ['count' => count($result->rows)]) }}</p>
                @endif
            @endif
        @endif
    </x-page>
@endsection
