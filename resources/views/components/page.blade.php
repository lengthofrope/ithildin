@props(['title', 'lede' => null, 'narrow' => false, 'actions' => null, 'aside' => null])

<div {{ $attributes->class(['page', 'page--narrow' => $narrow]) }}>
    <header class="page__header">
        <div class="page__heading">
            <h1 class="page__title">{{ $title }}</h1>
            @if ($lede)
                <p class="page__lede">{{ $lede }}</p>
            @endif
        </div>
        @if ($actions && $actions->isNotEmpty())
            <div class="page__actions">{{ $actions }}</div>
        @endif
    </header>

    <div class="page__body">
        <div class="page__main">{{ $slot }}</div>
        @if ($aside && $aside->isNotEmpty())
            <aside class="page__aside">{{ $aside }}</aside>
        @endif
    </div>
</div>
