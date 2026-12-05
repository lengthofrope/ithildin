<div class="imports__row" data-row data-index="{{ $index }}">
    <label class="capture__label" for="edge-{{ $index }}-from">{{ __('From') }}</label>
    <select class="capture__text" id="edge-{{ $index }}-from" name="edges[{{ $index }}][from]" data-from>
        <option value=""></option>
        @foreach ($labels as $label)<option value="{{ $label }}" @selected($edge['from'] === $label)>{{ $label }}</option>@endforeach
    </select>
    <label class="capture__label" for="edge-{{ $index }}-type">{{ __('Relation') }}</label>
    <select class="capture__text" id="edge-{{ $index }}-type" name="edges[{{ $index }}][type]" data-relation>
        <option value=""></option>
        @foreach ($relationshipTypes as $type)<option value="{{ $type }}" @selected($edge['type'] === $type)>{{ $type }}</option>@endforeach
    </select>
    <label class="capture__label" for="edge-{{ $index }}-to">{{ __('To') }}</label>
    <select class="capture__text" id="edge-{{ $index }}-to" name="edges[{{ $index }}][to]" data-to>
        <option value=""></option>
        @foreach ($labels as $label)<option value="{{ $label }}" @selected($edge['to'] === $label)>{{ $label }}</option>@endforeach
    </select>
    <button class="button" type="button" data-remove-row>{{ __('Remove') }}</button>
    @error('edges.'.$index)<p class="capture__error" role="alert">{{ $message }}</p>@enderror
</div>
