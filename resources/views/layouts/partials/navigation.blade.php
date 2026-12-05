@php
    $icon = fn (string $path) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
    $items = [
        ['label' => __('Home'), 'route' => 'home', 'icon' => '<path d="M12 20h9"/><path d="M16.4 3.6a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>'],
        ['label' => __('People and facts'), 'route' => 'graph.people', 'match' => 'graph.*', 'icon' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>'],
        ['label' => __('Review'), 'route' => 'review.index', 'match' => 'review.*', 'badge' => $openReviews ?? 0, 'icon' => '<path d="M18 6 7 17l-5-5"/><path d="m22 10-7.5 7.5L13 16"/>'],
        ['label' => __('Ask'), 'route' => 'ask.show', 'match' => 'ask.*', 'icon' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>'],
        ['label' => __('Data'), 'route' => 'account.data.show', 'match' => 'account.data.*', 'icon' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>'],
        ['label' => __('Security'), 'route' => 'account.security.show', 'match' => ['account.security.*', 'account.totp.*', 'account.recovery-codes.*', 'account.webauthn.*', 'account.trusted-devices.*'], 'icon' => '<path d="M20 13c0 5-3.5 7.5-7.7 8.9a1 1 0 0 1-.6 0C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.2-2.7a1.2 1.2 0 0 1 1.6 0C14.5 3.8 17 5 19 5a1 1 0 0 1 1 1Z"/>'],
    ];

    if ($mayImport ?? false) {
        array_splice($items, 4, 0, [['label' => __('Import'), 'route' => 'imports.index', 'match' => 'imports.*', 'icon' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>']]);
    }

    if ($mayManageMembers ?? false) {
        $items[] = ['label' => __('Users and roles'), 'route' => 'admin.users.index', 'match' => 'admin.users.*', 'icon' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>'];

        $items[] = ['label' => __('Merge candidates'), 'route' => 'admin.merge-candidates.index', 'match' => 'admin.merge-candidates.*', 'icon' => '<circle cx="18" cy="18" r="3"/><circle cx="6" cy="6" r="3"/><path d="M6 21V9a9 9 0 0 0 9 9"/>'];
    }

    if (auth()->user()?->is_global_admin) {
        $items[] = ['label' => __('Realms'), 'route' => 'admin.realms.index', 'match' => 'admin.realms.*', 'icon' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>'];

        $items[] = ['label' => __('Realm links'), 'route' => 'admin.realm-links.index', 'match' => 'admin.realm-links.*', 'icon' => '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>'];

        $items[] = ['label' => __('Graph console'), 'route' => 'admin.graph.show', 'match' => 'admin.graph.*', 'icon' => '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>'];
    }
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
