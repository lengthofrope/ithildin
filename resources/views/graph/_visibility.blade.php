<label class="capture__label" for="{{ $id }}">{{ __('Visibility') }}</label>
<select class="capture__text" id="{{ $id }}" name="visibility">
    <option value="shared" @selected(old('visibility', 'shared') === 'shared')>{{ __('Shared') }}</option>
    <option value="private" @selected(old('visibility') === 'private')>{{ __('Private') }}</option>
</select>
@error('visibility')<p class="capture__error" role="alert">{{ $message }}</p>@enderror
