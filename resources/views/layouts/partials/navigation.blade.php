@php
    $icon = fn (string $path) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
    $items = array_merge(...array_values($navigation));
@endphp
<nav class="shell__nav" aria-label="{{ __('Main') }}">
    @foreach ($items as $item)
        @if ($item['route'])
            <a class="shell__nav-item" href="{{ route($item['route']) }}" @if (request()->routeIs(...\Illuminate\Support\Arr::wrap($item['match'] ?? $item['route']))) aria-current="page" @endif>
                {!! $icon($item['icon']) !!}
                <span>{{ $item['label'] }}</span>
                @if (($item['badge'] ?? 0) > 0)
                    <span class="shell__badge" aria-label="{{ __(':count open', ['count' => $item['badge']]) }}">{{ $item['badge'] }}</span>
                @endif
            </a>
        @else
            <span class="shell__nav-item shell__nav-item--soon" aria-disabled="true">
                {!! $icon($item['icon']) !!}
                <span>{{ $item['label'] }}</span>
            </span>
        @endif
    @endforeach
</nav>
