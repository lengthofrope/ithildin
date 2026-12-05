@extends('layouts.app')

@section('title', __('Graph console').' · '.config('app.name'))

@section('content')
    <div class="account admin-graph">
        <h1 class="account__title">{{ __('Graph console') }}</h1>
        <p class="account__lede">{{ __('Read-only Cypher. Queries that would change the graph are refused.') }}</p>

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
                <p class="account__lede">{{ __('No rows.') }}</p>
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
                                        <td>{{ is_scalar($value) || $value === null ? $value : json_encode($value, JSON_UNESCAPED_UNICODE) }}</td>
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
    </div>
@endsection
