<label class="capture__label" for="{{ $id }}">{{ __('Visibility') }}</label>
<select class="capture__text" id="{{ $id }}" name="visibility">
    <option value="shared" @selected(($errors->hasBag($bag) ? old('visibility', 'shared') : 'shared') === 'shared')>{{ __('Shared') }}</option>
    <option value="private" @selected(($errors->hasBag($bag) ? old('visibility') : null) === 'private')>{{ __('Private') }}</option>
</select>
@if ($errors->$bag->has('visibility'))<p class="capture__error" role="alert">{{ $errors->$bag->first('visibility') }}</p>@endif
