@props(['title' => null, 'action' => null])

<div {{ $attributes->class(['empty']) }}>
    @if ($title)
        <p class="empty__title">{{ $title }}</p>
    @endif
    <p class="empty__text">{{ $slot }}</p>
    @if ($action && $action->isNotEmpty())
        <div class="empty__action">{{ $action }}</div>
    @endif
</div>
