<section class="discovery discovery--card" aria-labelledby="home-discovery-title">
    <div class="discovery__header">
        <h2 class="capture__title" id="home-discovery-title">{{ __('Hidden connections') }}</h2>
        <span class="discovery__computed">{{ $discovery['computedAt'] ? $discovery['computedAt']->format('Y-m-d') : __('Found overnight') }}</span>
    </div>
    <ul class="discovery__list">
        @foreach ($discovery['suggestions'] as $suggestion)
            @include('discovery._suggestion', ['suggestion' => $suggestion])
        @endforeach
        @foreach ($discovery['clusters'] as $cluster)
            <li class="discovery__item">
                <p class="discovery__text">{{ __('A cluster of :count people around :interests', ['count' => count($cluster->members), 'interests' => collect($cluster->interests)->pluck('name')->take(2)->implode(', ')]) }}</p>
            </li>
        @endforeach
    </ul>
    <a class="recent__all" href="{{ route('discovery') }}">{{ __('All connections') }}</a>
</section>
