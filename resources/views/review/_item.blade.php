@php
    $version = $item->edited ?? $item->proposal;
    $errorKey = 'item_'.$item->id;
    $refused = $errors->has($errorKey);
    $input = fn (string $key, mixed $current) => $refused ? old($key, $current) : $current;
    $decide = $open && $item->status === \App\Extraction\ExtractionItemStatus::Proposed;
    $ambiguous = $item->kind === 'node' && ! empty($item->options);
    $closure = $item->kind === 'closure';
    $fixed = $closure || isset($version['ends']);
@endphp
<article class="review__item review__item--{{ $item->status->value }}" id="item-{{ $item->id }}">
    <h3 class="review__item-title">
        @if ($closure)
            {{ __('Close :fact', ['fact' => $version['description']]) }}
        @elseif (isset($version['ends']))
            {{ $version['ends']['from']['name'] }} {{ $version['type'] }} {{ $version['ends']['to']['name'] }}
        @elseif ($item->kind === 'node')
            {{ $names[$item->key] ?? $item->key }}
        @else
            {{ $names[$version['from']] ?? $version['from'] }} {{ $version['type'] }} {{ $names[$version['to']] ?? $version['to'] }}
        @endif
    </h3>
    <p class="review__meta">
        <span class="review__status">{{ $item->status->value }}</span>
        @if ($item->confidence !== null) · {{ __('confidence :value', ['value' => number_format($item->confidence, 2)]) }} @endif
        @if ($closure) · {{ __('ends :date', ['date' => \Carbon\CarbonImmutable::parse($version['valid_to'])->toDateString()]) }} @endif
        @if ($item->kind === 'edge' && isset($version['ends'])) · {{ __('from :date', ['date' => \Carbon\CarbonImmutable::parse($version['valid_from'])->toDateString()]) }}
            @foreach ($version['ends'] as $end)
                @if ($end['new']) · {{ __('new :label :name', ['label' => $end['label'], 'name' => $end['name']]) }} @endif
            @endforeach
        @elseif ($item->kind === 'edge' && ($version['valid_from'] ?? null)) · {{ __('from :date', ['date' => $version['valid_from']]) }} @endif
        @if ($item->kind === 'edge' && ($version['valid_to'] ?? null)) · {{ __('until :date', ['date' => $version['valid_to']]) }} @endif
        @if ($item->kind === 'edge' && ($version['ended'] ?? false)) · {{ __('ends this fact') }} @endif
        @if ($item->edited !== null) · {{ __('edited') }} @endif
        @if ($item->duplicate_of_existing) · {{ __('duplicates an existing name') }} @endif
    </p>
    @if ($item->kind === 'node' && $item->suggested_match)
        <p class="review__meta">{{ __('Suggested match: :name', ['name' => $item->suggested_match['name']]) }}</p>
    @endif
    @include('review._closes', ['item' => $item])
    @if ($item->status === \App\Extraction\ExtractionItemStatus::WaitingType)
        <p class="review__meta">{{ __('Waiting for the proposed ontology type to be approved.') }}</p>
    @endif
    @error($errorKey)<p class="capture__error" role="alert">{{ $message }}</p>@enderror

    @if ($ambiguous)
        <p class="review__meta">{{ __('Ambiguous: pick who is meant') }}</p>
    @endif

    @if ($decide)
        @if ($ambiguous)
            <div class="review__actions">
                @foreach ($item->options as $option)
                    <form method="POST" action="{{ route('review.items.link', [$extraction, $item]) }}">
                        @csrf
                        <input type="hidden" name="node_id" value="{{ $option['id'] }}">
                        <button class="button button--primary" type="submit">{{ $option['name'] }}</button>
                    </form>
                @endforeach
            </div>
        @endif
        <div class="review__actions">
            @unless ($ambiguous)
                <form method="POST" action="{{ route('review.items.approve', [$extraction, $item]) }}">
                    @csrf
                    <button class="button button--primary" type="submit">{{ __('Approve') }}</button>
                </form>
            @endunless
            @if ($item->kind === 'node' && $item->suggested_match)
                <form method="POST" action="{{ route('review.items.link', [$extraction, $item]) }}">
                    @csrf
                    <button class="button" type="submit">{{ __('Link to :name', ['name' => $item->suggested_match['name']]) }}</button>
                </form>
            @endif
            <form method="POST" action="{{ route('review.items.reject', [$extraction, $item]) }}">
                @csrf
                <button class="button" type="submit">{{ __('Reject') }}</button>
            </form>
        </div>
        @if ($item->kind === 'node')
            <details class="review__edit">
                <summary>{{ __('Link to another node') }}</summary>
                <form class="graph__form" method="POST" action="{{ route('review.items.link', [$extraction, $item]) }}">
                    @csrf
                    <div data-node-picker data-url="{{ route('graph.nodes') }}" data-label="{{ $version['label'] }}">
                        <label class="capture__label" for="link-{{ $item->id }}">{{ __('Search a :label', ['label' => $version['label']]) }}</label>
                        <input class="capture__text" id="link-{{ $item->id }}" type="text" autocomplete="off" data-picker-name>
                        <input name="node_id" type="hidden" value="" data-picker-id>
                        <ul class="imports__picker" data-picker-results></ul>
                    </div>
                    <button class="button" type="submit">{{ __('Link') }}</button>
                </form>
            </details>
        @endif
        @unless ($ambiguous || $fixed)
        <details class="review__edit"{{ $refused ? ' open' : '' }}>
            <summary>{{ __('Edit') }}</summary>
            <form class="graph__form" method="POST" action="{{ route('review.items.edit', [$extraction, $item]) }}">
                @csrf
                @php($chosenLabel = $input('label', $version['label'] ?? null))
                @if ($item->kind === 'node')
                    <label class="capture__label" for="label-{{ $item->id }}">{{ __('Label') }}</label>
                    <select class="capture__text" id="label-{{ $item->id }}" name="label">
                        @foreach ($labels as $label)
                            <option value="{{ $label }}" @selected($label === $chosenLabel)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @foreach ($properties[$chosenLabel] ?? [] as $property)
                        @php($current = $version['properties'][$property] ?? null)
                        @if ($property === 'aliases' || is_array($current))
                            @php($listItems = array_values(array_filter((array) $input('properties.'.$property, $current ?? []), fn ($listItem) => trim((string) $listItem) !== '')))
                            <span class="capture__label">{{ $property }}</span>
                            @foreach ([...$listItems, ''] as $index => $listItem)
                                <input class="capture__text" id="prop-{{ $item->id }}-{{ $property }}-{{ $index }}" name="properties[{{ $property }}][]" type="text" value="{{ $listItem }}" aria-label="{{ $property }}">
                            @endforeach
                        @else
                            <label class="capture__label" for="prop-{{ $item->id }}-{{ $property }}">{{ $property }}</label>
                            <input class="capture__text" id="prop-{{ $item->id }}-{{ $property }}" name="properties[{{ $property }}]" type="text" value="{{ $input('properties.'.$property, $current ?? '') }}">
                        @endif
                    @endforeach
                @else
                    <label class="capture__label" for="type-{{ $item->id }}">{{ __('Relation type') }}</label>
                    <select class="capture__text" id="type-{{ $item->id }}" name="type">
                        @foreach ($relationshipTypes as $type)
                            <option value="{{ $type }}" @selected($type === $input('type', $version['type']))>{{ $type }}</option>
                        @endforeach
                    </select>
                    <label class="capture__label" for="from-{{ $item->id }}">{{ __('Valid from (2019, 2019-06 or 2019-06-03)') }}</label>
                    <input class="capture__text" id="from-{{ $item->id }}" name="valid_from" type="text" value="{{ $input('valid_from', $version['valid_from'] ?? '') }}">
                @endif
                <button class="button" type="submit">{{ __('Save and approve') }}</button>
            </form>
        </details>
        @endunless
    @endif
</article>
