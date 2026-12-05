@php
    $icon = fn (string $path) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
    $tabs = array_values(array_filter($navigation['realm'], fn (array $item) => $item['tab']));
@endphp
<nav class="shell__tabbar" aria-label="{{ __('Quick navigation') }}">
    @foreach ($tabs as $item)
        <a class="shell__tab" href="{{ route($item['route']) }}" @if (request()->routeIs(...\Illuminate\Support\Arr::wrap($item['match']))) aria-current="page" @endif>
            {!! $icon($item['icon']) !!}
            <span>{{ $item['tab_label'] }}</span>
            @if ($item['badge'] > 0)
                <span class="shell__badge" aria-label="{{ __(':count open', ['count' => $item['badge']]) }}">{{ $item['badge'] }}</span>
            @endif
        </a>
    @endforeach
    <a class="shell__tab" href="{{ route('menu') }}" data-more-trigger @if (request()->routeIs('menu')) aria-current="page" @endif>
        {!! $icon('<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>') !!}
        <span>{{ __('More') }}</span>
    </a>
</nav>
<template data-more-sheet data-close-label="{{ __('Close') }}">
    @include('layouts.partials.menu-groups')
</template>
