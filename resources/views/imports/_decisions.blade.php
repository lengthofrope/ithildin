<section class="imports__items" aria-labelledby="import-conflicts-title">
    <h2 class="capture__title" id="import-conflicts-title">{{ __('Conflicts') }}</h2>
    @forelse ($conflicts as $item)
        <article class="graph__form-card">
            <h3 class="imports__name">{{ $item['name'] }} <span class="graph__meta">({{ $item['label'] }})</span></h3>
            @if ($item['decision'])
                <p class="imports__meta" role="status">{{ __('Decided: :action', ['action' => str_replace('_', ' ', $item['decision']['action'])]) }}@if ($item['picked']), {{ $item['picked'] }}@endif</p>
            @endif
            @foreach ($item['candidates'] as $candidate)
                <form class="graph__form" method="POST" action="{{ route('imports.decisions.store', $batch) }}">
                    @csrf
                    <input type="hidden" name="item" value="{{ $item['key'] }}">
                    <input type="hidden" name="action" value="pick">
                    <input type="hidden" name="candidate" value="{{ $candidate['id'] }}">
                    <p class="imports__meta">{{ $candidate['description'] }}</p>
                    <button class="button" type="submit" aria-label="{{ __('Pick :candidate for :item', ['candidate' => $candidate['description'], 'item' => $item['name']]) }}">{{ __('Pick one') }}</button>
                </form>
            @endforeach
            <form class="graph__form" method="POST" action="{{ route('imports.decisions.store', $batch) }}">
                @csrf
                <input type="hidden" name="item" value="{{ $item['key'] }}">
                <input type="hidden" name="action" value="keep_both">
                <button class="button" type="submit">{{ __('Keep both') }}</button>
            </form>
        </article>
    @empty
        <p class="shell__lede">{{ __('No conflicts.') }}</p>
    @endforelse
</section>

<section class="imports__items" aria-labelledby="import-checks-title">
    <h2 class="capture__title" id="import-checks-title">{{ __('New entities to check') }}</h2>
    @forelse ($checks as $item)
        <article class="graph__form-card">
            <h3 class="imports__name">{{ $item['name'] }} <span class="graph__meta">({{ $item['label'] }})</span></h3>
            @if ($item['decision'])
                <p class="imports__meta" role="status">{{ __('Decided: :action', ['action' => $item['decision']['action']]) }}</p>
            @endif
            @foreach (['accept' => __('Accept'), 'reject' => __('Reject')] as $action => $text)
                <form class="graph__form" method="POST" action="{{ route('imports.decisions.store', $batch) }}">
                    @csrf
                    <input type="hidden" name="item" value="{{ $item['key'] }}">
                    <input type="hidden" name="action" value="{{ $action }}">
                    <button class="button" type="submit" aria-label="{{ __(':action :item', ['action' => $text, 'item' => $item['name']]) }}">{{ $text }}</button>
                </form>
            @endforeach
        </article>
    @empty
        <p class="shell__lede">{{ __('No new entities to check.') }}</p>
    @endforelse
</section>

<form class="graph__form" method="POST" action="{{ route('imports.approval.store', $batch) }}">
    @csrf
    @if ($undecided > 0)
        <p class="imports__meta">{{ trans_choice('{1} Decide :count more conflict before approving.|[2,*] Decide :count more conflicts before approving.', $undecided) }}</p>
    @endif
    <button class="button button--primary" type="submit" @disabled($undecided > 0)>{{ __('Approve') }}</button>
</form>
