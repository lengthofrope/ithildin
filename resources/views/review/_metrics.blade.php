<div class="stats" role="status">
    <p class="stat" data-stat="share"><span class="stat__value">{{ $metrics->share() === null ? '–' : round($metrics->share() * 100).'%' }}</span> <span class="stat__label">{{ $metrics->share() === null ? __('No reviewed items yet') : __('approved without edits') }}</span></p>
    <p class="stat" data-stat="duplicates"><span class="stat__value">{{ $metrics->duplicates }}</span> <span class="stat__label">{{ trans_choice('duplicate|duplicates', $metrics->duplicates) }}</span></p>
    <p class="stat" data-stat="reviewed"><span class="stat__value">{{ $metrics->reviewedNotes }}</span> <span class="stat__label">{{ trans_choice('reviewed note|reviewed notes', $metrics->reviewedNotes) }}</span></p>
</div>
