@php($status = $suggestionStatus?->value)
@if ($status !== null)
    <section class="graph__form-card imports__suggestion" aria-labelledby="import-suggestion-title">
        <h2 class="capture__title" id="import-suggestion-title">{{ __('Suggestion') }}</h2>

        @if ($suggestionActive && ! $progressShown)
            <div data-import-progress data-url="{{ route('imports.progress', $batch) }}" data-status="{{ $batch->status->value }}" data-run="{{ $batch->proposal_run }}" data-suggestion-status="{{ $status }}">
                <p class="imports__meta" role="status" aria-live="polite">{{ __('Ithildin is suggesting a mapping…') }}</p>
                <span data-import-progress-text hidden></span>
            </div>
        @elseif ($status === 'recognised')
            <p class="imports__meta" role="status">{{ __('Recognised as preset :name', ['name' => $suggestion['preset_name'] ?? $batch->preset?->name ?? '']) }}</p>
        @elseif ($status === 'done')
            <p class="imports__meta" role="status">{{ __('Ithildin thinks this is: :description', ['description' => $suggestion['description'] ?? '']) }}</p>
            @if (($suggestion['dropped'] ?? []) !== [])
                <p class="imports__meta">{{ __('Left out of the suggestion:') }}</p>
                <ul class="imports__dropped">
                    @foreach ($suggestion['dropped'] as $dropped)
                        <li>{{ $dropped['part'] ?? '' }}: {{ $dropped['reason'] ?? '' }}</li>
                    @endforeach
                </ul>
            @endif
        @elseif ($status === 'failed')
            <p class="capture__error" role="alert">{{ $batch->mapping_suggestion_reason ?? __('No suggestion could be made.') }}</p>
        @endif

        @if ($status !== 'recognised')
            <p class="imports__meta">{{ __('Leaves this machine: :data', ['data' => $suggestionLeaves]) }}</p>
        @endif

        @if ($status !== 'running' && in_array($batch->status->value, ['uploaded', 'review', 'failed'], true))
            <form method="POST" action="{{ route('imports.suggestion.store', $batch) }}">
                @csrf
                <button class="button" type="submit">{{ __('Suggest again') }}</button>
            </form>
        @endif
    </section>
@endif
