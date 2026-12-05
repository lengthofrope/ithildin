<p class="review__meta" role="status">
    @if ($metrics->share() === null)
        {{ __('No reviewed items yet') }}
    @else
        {{ __(':share% approved without edits', ['share' => round($metrics->share() * 100)]) }}
    @endif
    · {{ trans_choice(':count duplicate|:count duplicates', $metrics->duplicates) }}
    · {{ trans_choice('over :count reviewed note|over :count reviewed notes', $metrics->reviewedNotes) }}
</p>
