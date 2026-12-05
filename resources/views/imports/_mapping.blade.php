@php
    $edgeRows = array_pad($values['edges'], count($values['edges']) + 2, ['type' => '', 'from' => '', 'to' => '']);
    $constantRows = array_pad($values['constants'], count($values['constants']) + 1, ['type' => '', 'label' => '', 'direction' => 'out', 'fixed_label' => '', 'fixed_name' => '']);
@endphp
<section class="graph__form-card" aria-labelledby="import-preset-title">
    <h2 class="capture__title" id="import-preset-title">{{ __('Preset') }}</h2>
    <form class="graph__form" method="POST" action="{{ route('imports.presets.apply', $batch) }}">
        @csrf
        <label class="capture__label" for="import-preset">{{ __('Apply a saved preset') }}</label>
        <select class="capture__text" id="import-preset" name="preset_id" required @error('preset_id') aria-invalid="true" aria-describedby="import-preset-error" @enderror>
            <option value="">{{ __('Choose a preset') }}</option>
            @foreach ($presets as $preset)
                <option value="{{ $preset->id }}" @selected($batch->import_preset_id === $preset->id)>{{ $preset->name }}</option>
            @endforeach
        </select>
        @error('preset_id')<p class="capture__error" id="import-preset-error" role="alert">{{ $message }}</p>@enderror
        <button class="button" type="submit">{{ __('Apply preset') }}</button>
    </form>
</section>

<section class="graph__form-card" aria-labelledby="import-mapping-title">
    <h2 class="capture__title" id="import-mapping-title">{{ __('Mapping') }}</h2>
    <form class="graph__form" method="POST" action="{{ route('imports.presets.store', $batch) }}">
        @csrf
        <fieldset class="imports__fieldset">
            <legend class="capture__label">{{ __('Columns') }}</legend>
            @foreach ($headers as $position => $header)
                <div class="imports__row">
                    <label class="capture__label" for="column-{{ $position }}">{{ $header }}</label>
                    <select class="capture__text" id="column-{{ $position }}" name="columns[{{ $position }}]">
                        <option value="">{{ __('Skip') }}</option>
                        @foreach ($targets as $target)
                            <option value="{{ $target }}" @selected(($values['columns'][$header] ?? '') === $target)>{{ $target }}</option>
                        @endforeach
                    </select>
                    <label class="capture__label" for="source-{{ $position }}">{{ __('External id source') }}</label>
                    <input class="capture__text" id="source-{{ $position }}" name="sources[{{ $position }}]" type="text" value="{{ $values['sources'][$header] ?? '' }}">
                </div>
            @endforeach
        </fieldset>

        <fieldset class="imports__fieldset">
            <legend class="capture__label">{{ __('Edges between columns') }}</legend>
            @foreach ($edgeRows as $index => $edge)
                <div class="imports__row">
                    <label class="capture__label" for="edge-{{ $index }}-from">{{ __('From') }}</label>
                    <select class="capture__text" id="edge-{{ $index }}-from" name="edges[{{ $index }}][from]">
                        <option value=""></option>
                        @foreach ($labels as $label)<option value="{{ $label }}" @selected($edge['from'] === $label)>{{ $label }}</option>@endforeach
                    </select>
                    <label class="capture__label" for="edge-{{ $index }}-type">{{ __('Relation') }}</label>
                    <select class="capture__text" id="edge-{{ $index }}-type" name="edges[{{ $index }}][type]">
                        <option value=""></option>
                        @foreach ($relationshipTypes as $type)<option value="{{ $type }}" @selected($edge['type'] === $type)>{{ $type }}</option>@endforeach
                    </select>
                    <label class="capture__label" for="edge-{{ $index }}-to">{{ __('To') }}</label>
                    <select class="capture__text" id="edge-{{ $index }}-to" name="edges[{{ $index }}][to]">
                        <option value=""></option>
                        @foreach ($labels as $label)<option value="{{ $label }}" @selected($edge['to'] === $label)>{{ $label }}</option>@endforeach
                    </select>
                </div>
            @endforeach
        </fieldset>

        <fieldset class="imports__fieldset">
            <legend class="capture__label">{{ __('Edges to a fixed node') }}</legend>
            @foreach ($constantRows as $index => $constant)
                <div class="imports__row">
                    <label class="capture__label" for="constant-{{ $index }}-label">{{ __('Mapped kind') }}</label>
                    <select class="capture__text" id="constant-{{ $index }}-label" name="constants[{{ $index }}][label]">
                        <option value=""></option>
                        @foreach ($labels as $label)<option value="{{ $label }}" @selected($constant['label'] === $label)>{{ $label }}</option>@endforeach
                    </select>
                    <label class="capture__label" for="constant-{{ $index }}-direction">{{ __('Direction') }}</label>
                    <select class="capture__text" id="constant-{{ $index }}-direction" name="constants[{{ $index }}][direction]">
                        <option value="out" @selected($constant['direction'] === 'out')>{{ __('Mapped to fixed') }}</option>
                        <option value="in" @selected($constant['direction'] === 'in')>{{ __('Fixed to mapped') }}</option>
                    </select>
                    <label class="capture__label" for="constant-{{ $index }}-type">{{ __('Relation') }}</label>
                    <select class="capture__text" id="constant-{{ $index }}-type" name="constants[{{ $index }}][type]">
                        <option value=""></option>
                        @foreach ($relationshipTypes as $type)<option value="{{ $type }}" @selected($constant['type'] === $type)>{{ $type }}</option>@endforeach
                    </select>
                    <label class="capture__label" for="constant-{{ $index }}-fixed-label">{{ __('Fixed kind') }}</label>
                    <select class="capture__text" id="constant-{{ $index }}-fixed-label" name="constants[{{ $index }}][fixed_label]">
                        <option value=""></option>
                        @foreach ($labels as $label)<option value="{{ $label }}" @selected($constant['fixed_label'] === $label)>{{ $label }}</option>@endforeach
                    </select>
                    <label class="capture__label" for="constant-{{ $index }}-fixed-name">{{ __('Fixed name') }}</label>
                    <input class="capture__text" id="constant-{{ $index }}-fixed-name" name="constants[{{ $index }}][fixed_name]" type="text" value="{{ $constant['fixed_name'] }}">
                </div>
            @endforeach
        </fieldset>

        <fieldset class="imports__fieldset">
            <legend class="capture__label">{{ __('Check new entities by hand') }}</legend>
            @foreach ($labels as $label)
                <label class="imports__check"><input type="checkbox" name="check_labels[]" value="{{ $label }}" @checked(in_array($label, $values['check_labels'], true))> {{ $label }}</label>
            @endforeach
        </fieldset>

        <label class="capture__label" for="import-preset-name">{{ __('Preset name') }}</label>
        <input class="capture__text" id="import-preset-name" name="preset_name" type="text" value="{{ old('preset_name', $batch->preset?->name) }}" @error('preset_name') aria-invalid="true" aria-describedby="import-preset-name-error" @enderror>
        @error('preset_name')<p class="capture__error" id="import-preset-name-error" role="alert">{{ $message }}</p>@enderror
        <button class="button" type="submit">{{ __('Save as preset') }}</button>
        <button class="button button--primary" type="submit" formaction="{{ route('imports.proposals.store', $batch) }}">{{ __('Start proposals') }}</button>
    </form>
</section>
