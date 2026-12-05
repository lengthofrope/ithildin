@php
    $icon = fn (string $path) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
    $groups = [
        'realm' => ['heading' => __('This realm'), 'items' => $navigation['realm']],
        'admin' => ['heading' => __('Admin'), 'items' => $navigation['admin']],
        'account' => ['heading' => __('Account'), 'items' => $navigation['account']],
    ];
@endphp
<nav class="shell__nav" aria-label="{{ __('Main') }}">
    @foreach ($groups as $name => $group)
        @continue ($group['items'] === [])
        <div class="shell__nav-group shell__nav-group--{{ $name }}">
            <h2 class="shell__nav-heading">{{ $group['heading'] }}</h2>
            @foreach ($group['items'] as $item)
                <a class="shell__nav-item" href="{{ route($item['route']) }}" @if (request()->routeIs(...\Illuminate\Support\Arr::wrap($item['match']))) aria-current="page" @endif>
                    {!! $icon($item['icon']) !!}
                    <span>{{ $item['label'] }}</span>
                    @if ($item['badge'] > 0)
                        <span class="shell__badge" aria-label="{{ __(':count open', ['count' => $item['badge']]) }}">{{ $item['badge'] }}</span>
                    @endif
                </a>
            @endforeach
            @if ($name === 'account' && auth()->check() && ! request()->routeIs('offline'))
                <form class="shell__nav-signout" method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="shell__nav-item shell__nav-button" type="submit">{{ __('Sign out') }}</button>
                </form>
            @endif
        </div>
    @endforeach
</nav>
