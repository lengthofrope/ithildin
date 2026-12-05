@php($bag = "model-{$suffix}")
<div class="form__field">
    <label class="form__label" for="model-name-{{ $suffix }}">{{ __('Model name') }}</label>
    <input class="form__input" id="model-name-{{ $suffix }}" name="name" type="text" maxlength="255" value="{{ $model->name }}" required @error('name', $bag) aria-invalid="true" aria-describedby="model-name-{{ $suffix }}-error"@enderror>
    @error('name', $bag)<p class="form__error" id="model-name-{{ $suffix }}-error" role="alert">{{ $message }}</p>@enderror
</div>
<div class="admin-providers__capabilities">
    <label><input type="checkbox" name="tool_calling" value="1" @checked($model->tool_calling)> {{ __('Tool calling') }}</label>
    <label><input type="checkbox" name="structured_output" value="1" @checked($model->structured_output)> {{ __('Structured output') }}</label>
    <label><input type="checkbox" name="embeddings" value="1" @checked($model->embeddings)> {{ __('Embeddings') }}</label>
</div>
@error('embeddings', $bag)<p class="form__error" role="alert">{{ $message }}</p>@enderror
<div class="form__field">
    <label class="form__label" for="model-dimensions-{{ $suffix }}">{{ __('Dimensions (embeddings)') }}</label>
    <input class="form__input" id="model-dimensions-{{ $suffix }}" name="dimensions" type="number" min="1" value="{{ $model->dimensions }}">
    @error('dimensions', $bag)<p class="form__error" role="alert">{{ $message }}</p>@enderror
</div>
<div class="form__field">
    <label class="form__label" for="model-context-{{ $suffix }}">{{ __('Context size') }}</label>
    <input class="form__input" id="model-context-{{ $suffix }}" name="context_size" type="number" min="1" value="{{ $model->context_size }}">
    @error('context_size', $bag)<p class="form__error" role="alert">{{ $message }}</p>@enderror
</div>
<div class="form__field">
    <label class="form__label" for="model-docprefix-{{ $suffix }}">{{ __('Document prefix') }}</label>
    <input class="form__input" id="model-docprefix-{{ $suffix }}" name="document_prefix" type="text" maxlength="255" value="{{ $model->document_prefix }}">
    @error('document_prefix', $bag)<p class="form__error" role="alert">{{ $message }}</p>@enderror
</div>
<div class="form__field">
    <label class="form__label" for="model-queryprefix-{{ $suffix }}">{{ __('Query prefix') }}</label>
    <input class="form__input" id="model-queryprefix-{{ $suffix }}" name="query_prefix" type="text" maxlength="255" value="{{ $model->query_prefix }}">
    @error('query_prefix', $bag)<p class="form__error" role="alert">{{ $message }}</p>@enderror
</div>
