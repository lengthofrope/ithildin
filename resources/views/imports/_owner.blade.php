<fieldset class="imports__fieldset">
    <legend>{{ __('Whose data is this?') }}</legend>
    <div class="imports__row imports__row--owner" data-row data-index="owner">
        <input type="hidden" value="Person" data-from>
        <div class="field">
            <label for="owner-name">{{ __('Person') }}</label>
            <div data-node-picker data-url="{{ route('graph.nodes') }}" data-label="Person">
                <input class="capture__text" id="owner-name" name="owner_name" type="text" value="{{ $owner['name'] }}" autocomplete="off" data-picker-name>
                <input name="owner_node_id" type="hidden" value="{{ $owner['node_id'] }}" data-picker-id>
                <ul class="imports__picker" data-picker-results></ul>
            </div>
        </div>
        <div class="field">
            <label for="owner-relation">{{ __('Relation') }}</label>
            <select class="capture__text" id="owner-relation" name="owner_relation" data-relation>
                <option value=""></option>
                @foreach ($relationshipTypes as $type)<option value="{{ $type }}" @selected($owner['relation'] === $type)>{{ $type }}</option>@endforeach
            </select>
        </div>
        <div class="field">
            <label for="owner-label">{{ __('Kind') }}</label>
            <select class="capture__text" id="owner-label" name="owner_label" data-to>
                <option value=""></option>
                @foreach ($labels as $label)<option value="{{ $label }}" @selected($owner['label'] === $label)>{{ $label }}</option>@endforeach
            </select>
        </div>
    </div>
</fieldset>
