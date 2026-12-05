<div class="imports__row imports__row--edge" data-row data-index="{{ $index }}">
    <div class="field">
        <label for="edge-{{ $index }}-from">{{ __('From') }}</label>
        <select class="capture__text" id="edge-{{ $index }}-from" name="edges[{{ $index }}][from]" data-from>
            <option value=""></option>
            @foreach ($labels as $label)<option value="{{ $label }}" @selected($edge['from'] === $label)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="edge-{{ $index }}-type">{{ __('Relation') }}</label>
        <select class="capture__text" id="edge-{{ $index }}-type" name="edges[{{ $index }}][type]" data-relation>
            <option value=""></option>
            @foreach ($relationshipTypes as $type)<option value="{{ $type }}" @selected($edge['type'] === $type)>{{ $type }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="edge-{{ $index }}-to">{{ __('To') }}</label>
        <select class="capture__text" id="edge-{{ $index }}-to" name="edges[{{ $index }}][to]" data-to>
            <option value=""></option>
            @foreach ($labels as $label)<option value="{{ $label }}" @selected($edge['to'] === $label)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <button class="button imports__remove" type="button" data-remove-row>{{ __('Remove') }}</button>
    @error('edges.'.$index)<p class="capture__error imports__row-error" role="alert">{{ $message }}</p>@enderror
</div>
