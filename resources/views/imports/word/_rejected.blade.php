@if ($rejected !== [])
    <section aria-labelledby="word-rejected-title">
        <h2 class="capture__title" id="word-rejected-title">{{ __('Files that could not be imported') }}</h2>
        <ul class="imports__batches">
            @foreach ($rejected as $rejection)
                <li class="imports__batch"><span class="imports__name">{{ $rejection['file'] }}</span> <span class="capture__error" role="alert">{{ $rejection['reason'] }}</span></li>
            @endforeach
        </ul>
    </section>
@endif
