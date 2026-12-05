<li class="graph__fact @if ($fact['closed']) graph__fact--closed @endif">
    @php($linked = $fact['realm_id'] !== $realm->id)
    <div class="graph__fact-body">
    <span class="graph__fact-text">
        @php($relation = __((string) str($fact['type'])->lower()->replace('_', ' ')->ucfirst()))
        @if ($fact['outgoing'])
            {{ $relation }}
        @endif
        @php($otherEnd = $fact['other_label'] === 'Person' ? ($linked ? 'plain' : 'link') : 'kind')
        @if ($otherEnd === 'link')
            <a class="graph__link" href="{{ route('graph.people.show', $fact['other_id']) }}">{{ $fact['other_name'] }}</a>{{ $fact['outgoing'] ? '' : ', '.str($relation)->lower().' '.$personName }}
        @elseif ($otherEnd === 'plain')
            {{ $fact['other_name'] }}{{ $fact['outgoing'] ? '' : ', '.str($relation)->lower().' '.$personName }}
        @else
            {{ $fact['other_name'] }} <span class="graph__meta">({{ $fact['other_label'] }})</span>{{ $fact['outgoing'] ? '' : ', '.str($relation)->lower().' '.$personName }}
        @endif
        @if ($linked)
            <span class="graph__meta">{{ __('in :realm', ['realm' => $fact['realm_name']]) }}</span>
        @endif
        @if ($fact['hidden'])
            <span class="graph__meta">{{ __('Hidden') }}</span>
        @endif
    </span>
    <span class="graph__meta graph__meta-row">
        {{ __('From :date', ['date' => \Carbon\CarbonImmutable::parse($fact['valid_from'])->toDateString()]) }}
        @if ($fact['closed'])<strong class="graph__closed">{{ __('Closed :date', ['date' => \Carbon\CarbonImmutable::parse($fact['valid_to'])->toDateString()]) }}</strong>@endif
        @if ($linked)
            @if ($fact['source_note_id']){{ __('Source note') }}@elseif ($fact['import_batch_id']){{ __('Import batch') }}@endif
        @else
            @if ($fact['source_note_id'])<a class="graph__link" href="{{ route('notes.show', $fact['source_note_id']) }}">{{ __('Source note') }}</a>@elseif ($fact['import_batch_id'])<a class="graph__link" href="{{ route('imports.show', $fact['import_batch_id']) }}">{{ __('Import batch') }}</a>@endif
        @endif
    </span>
    </div>
    @if (! $linked && ($fact['may_correct'] || $fact['may_hide']) && (! $fact['closed'] || $fact['hidden']))
        @php($factName = $fact['outgoing'] ? $personName.' '.$fact['type'].' '.$fact['other_name'] : $fact['other_name'].' '.$fact['type'].' '.$personName)
        <div class="graph__fact-actions">
            @if ($fact['may_correct'] && ! $fact['closed'])
                <a class="button" href="{{ route('graph.facts.correct', $fact['id']) }}">{{ __('Correct') }}<span class="admin-users__sr"> {{ $factName }}</span></a>
            @endif
            @if ($fact['may_hide'])
                <form method="POST" action="{{ route('graph.facts.hide', $fact['id']) }}">
                    @csrf
                    @if ($fact['hidden'])
                        @method('DELETE')
                        <button class="button" type="submit">{{ __('Show') }}<span class="admin-users__sr"> {{ $factName }}</span></button>
                    @else
                        <button class="button" type="submit">{{ __('Hide') }}<span class="admin-users__sr"> {{ $factName }}</span></button>
                    @endif
                </form>
            @endif
        </div>
    @endif
</li>
