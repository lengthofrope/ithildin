@if ($item->kind === 'edge' && ! empty($item->closes))
    <div class="review__meta">
        <span>{{ __('Closes') }}:</span>
        <ul class="review__list">
            @foreach ($item->closes as $closed)
                <li class="review__entry">{{ $closed['description'] }}</li>
            @endforeach
        </ul>
    </div>
@endif
