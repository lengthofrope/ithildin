<section class="imports__progress" aria-labelledby="import-progress-title" data-import-progress data-url="{{ route('imports.progress', $batch) }}" data-status="{{ $batch->status->value }}" data-run="{{ $batch->proposal_run }}" data-message-progress="{{ __(':processed of :total rows') }}" @if (! $running) data-queued @endif>
    <h2 class="capture__title" id="import-progress-title">{{ $batch->status->value === 'writing' ? __('Writing to the graph') : __('Proposing') }}</h2>
    <p class="imports__meta" role="status" aria-live="polite" data-import-progress-text>{{ __(':processed of :total rows', ['processed' => $batch->processed_rows, 'total' => $batch->total_rows]) }}</p>
</section>
