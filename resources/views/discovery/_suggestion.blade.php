<li class="discovery__item">
    <p class="discovery__text">
        <strong>{{ __(':person might like :item', ['person' => $suggestion['forName'], 'item' => $suggestion['itemName']]) }}</strong>:
        <a href="{{ route('graph.people.show', $suggestion['viaId']) }}">{{ $suggestion['viaName'] }}</a>,
        {{ __('who shares :count interests with :person, likes it', ['count' => $suggestion['score'], 'person' => $suggestion['forName']]) }}
    </p>
</li>
