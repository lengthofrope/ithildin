<div class="imports__row imports__row--constant" data-row data-index="{{ $index }}">
    <div class="field">
        <label for="constant-{{ $index }}-label">{{ __('Mapped kind') }}</label>
        <select class="capture__text" id="constant-{{ $index }}-label" name="constants[{{ $index }}][label]" data-from>
            <option value=""></option>
            @foreach ($labels as $label)<option value="{{ $label }}" @selected($constant['label'] === $label)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="constant-{{ $index }}-direction">{{ __('Direction') }}</label>
        <select class="capture__text" id="constant-{{ $index }}-direction" name="constants[{{ $index }}][direction]" data-direction>
            <option value="out" @selected($constant['direction'] === 'out')>{{ __('Mapped to fixed') }}</option>
            <option value="in" @selected($constant['direction'] === 'in')>{{ __('Fixed to mapped') }}</option>
        </select>
    </div>
    <div class="field">
        <label for="constant-{{ $index }}-type">{{ __('Relation') }}</label>
        <select class="capture__text" id="constant-{{ $index }}-type" name="constants[{{ $index }}][type]" data-relation>
            <option value=""></option>
            @foreach ($relationshipTypes as $type)<option value="{{ $type }}" @selected($constant['type'] === $type)>{{ $type }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="constant-{{ $index }}-fixed-label">{{ __('Fixed kind') }}</label>
        <select class="capture__text" id="constant-{{ $index }}-fixed-label" name="constants[{{ $index }}][fixed_label]" data-to>
            <option value=""></option>
            @foreach ($labels as $label)<option value="{{ $label }}" @selected($constant['fixed_label'] === $label)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="constant-{{ $index }}-fixed-name">{{ __('Fixed node') }}</label>
        <div data-node-picker data-url="{{ route('graph.nodes') }}" data-label-source="#constant-{{ $index }}-fixed-label">
            <input class="capture__text" id="constant-{{ $index }}-fixed-name" name="constants[{{ $index }}][fixed_name]" type="text" value="{{ $constant['fixed_name'] }}" autocomplete="off" data-picker-name>
            <input name="constants[{{ $index }}][fixed_id]" type="hidden" value="{{ $constant['fixed_id'] }}" data-picker-id>
            <ul class="imports__picker" data-picker-results></ul>
        </div>
        @if (in_array($index, $newFixed ?? [], true))<span class="imports__new" data-new-fixed>{{ __('new') }}</span>@endif
    </div>
    <button class="button imports__remove" type="button" data-remove-row>{{ __('Remove') }}</button>
    @error('constants.'.$index)<p class="capture__error imports__row-error" role="alert">{{ $message }}</p>@enderror
</div>
