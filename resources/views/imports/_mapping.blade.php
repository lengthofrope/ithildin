@php
    $blankEdge = ['type' => '', 'from' => '', 'to' => ''];
    $blankConstant = ['type' => '', 'label' => '', 'direction' => 'out', 'fixed_label' => '', 'fixed_name' => '', 'fixed_id' => ''];
    $edgeRows = $values['edges'] === [] ? [$blankEdge] : $values['edges'];
    $newFixed = $suggestionFills ? array_map('intval', $suggestion['new_fixed'] ?? []) : [];
    $reasons = $suggestionFills ? ($suggestion['reasons'] ?? []) : [];
    $constantRows = $values['constants'] === [] ? [$blankConstant] : $values['constants'];
@endphp
<section class="graph__form-card" aria-labelledby="import-preset-title">
    <h2 class="capture__title" id="import-preset-title">{{ __('Preset') }}</h2>
    <form class="graph__form" method="POST" action="{{ route('imports.presets.apply', $batch) }}">
        @csrf
        <div class="field">
        <label for="import-preset">{{ __('Apply a saved preset') }}</label>
        <select class="capture__text" id="import-preset" name="preset_id" required @error('preset_id') aria-invalid="true" aria-describedby="import-preset-error" @enderror>
            <option value="">{{ __('Choose a preset') }}</option>
            @foreach ($presets as $preset)
                <option value="{{ $preset->id }}" @selected($batch->import_preset_id === $preset->id)>{{ $preset->name }}</option>
            @endforeach
        </select>
        @error('preset_id')<p class="capture__error" id="import-preset-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <button class="button" type="submit">{{ __('Apply preset') }}</button>
    </form>
</section>

<section class="graph__form-card" aria-labelledby="import-mapping-title">
    <h2 class="capture__title" id="import-mapping-title">{{ __('Mapping') }}</h2>
    <form class="graph__form" method="POST" action="{{ route('imports.presets.store', $batch) }}" data-mapping-rows data-endpoints="{{ json_encode($endpoints) }}">
        @csrf
        <fieldset class="imports__fieldset">
            <legend>{{ __('Columns') }}</legend>
            <table class="imports__columns">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Source column') }}</th>
                        <th scope="col">{{ __('Target') }}</th>
                        <th scope="col">{{ __('External id source') }}</th>
                        <th scope="col">{{ __('Why') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($headers as $position => $header)
                        @php($isExternal = str_ends_with($values['columns'][$header] ?? '', '.external_ids'))
                        <tr data-column-row>
                            <th scope="row"><label for="column-{{ $position }}">{{ $header }}</label></th>
                            <td>
                                <select class="capture__text" id="column-{{ $position }}" name="columns[{{ $position }}]" data-target>
                                    <option value="">{{ __('Skip') }}</option>
                                    @foreach ($targets as $target)
                                        <option value="{{ $target }}" @selected(($values['columns'][$header] ?? '') === $target)>{{ $target }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td>
                                <div data-source-field {{ $isExternal ? '' : 'hidden' }}>
                                    <label class="imports__sr" for="source-{{ $position }}">{{ __('External id source') }}</label>
                                    <input class="capture__text" id="source-{{ $position }}" name="sources[{{ $position }}]" type="text" value="{{ $values['sources'][$header] ?? '' }}" @error('sources.'.$position) aria-invalid="true" @enderror>
                                    @error('sources.'.$position)<p class="capture__error" role="alert">{{ $message }}</p>@enderror
                                </div>
                            </td>
                            <td class="imports__reason">{{ $reasons[$header] ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </fieldset>

        <fieldset class="imports__fieldset">
            <legend>{{ __('Edges between columns') }}</legend>
            <div data-rows="edges">
                @foreach ($edgeRows as $index => $edge)
                    @include('imports._edge-row', ['index' => $index, 'edge' => $edge])
                @endforeach
            </div>
            <template data-row-template="edges">@include('imports._edge-row', ['index' => '__INDEX__', 'edge' => $blankEdge])</template>
            <button class="button" type="button" data-add-row="edges">{{ __('Add a relation') }}</button>
        </fieldset>

        <fieldset class="imports__fieldset">
            <legend>{{ __('Edges to a fixed node') }}</legend>
            <div data-rows="constants">
                @foreach ($constantRows as $index => $constant)
                    @include('imports._constant-row', ['index' => $index, 'constant' => $constant, 'newFixed' => $newFixed])
                @endforeach
            </div>
            <template data-row-template="constants">@include('imports._constant-row', ['index' => '__INDEX__', 'constant' => $blankConstant])</template>
            <button class="button" type="button" data-add-row="constants">{{ __('Add a fixed node') }}</button>
        </fieldset>

        @include('imports._owner')

        <fieldset class="imports__fieldset">
            <legend>{{ __('Check new entities by hand') }}</legend>
            <div class="imports__checks">
                @foreach ($labels as $label)
                    <label class="imports__check"><input type="checkbox" name="check_labels[]" value="{{ $label }}" @checked(in_array($label, $values['check_labels'], true))> {{ $label }}</label>
                @endforeach
            </div>
        </fieldset>

        <div class="field">
            <label for="import-preset-name">{{ __('Preset name') }}</label>
            <input class="capture__text" id="import-preset-name" name="preset_name" type="text" value="{{ old('preset_name', $batch->preset?->name ?? ($suggestionFills ? ($suggestion['description'] ?? '') : '')) }}" @error('preset_name') aria-invalid="true" aria-describedby="import-preset-name-error" @enderror>
            @error('preset_name')<p class="capture__error" id="import-preset-name-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <button class="button" type="submit">{{ __('Save as preset') }}</button>
        <button class="button button--primary" type="submit" formaction="{{ route('imports.proposals.store', $batch) }}">{{ __('Start proposals') }}</button>
    </form>
</section>
