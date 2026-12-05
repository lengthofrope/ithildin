<section class="graph__form-card" aria-labelledby="import-upload-title">
    <h2 class="capture__title" id="import-upload-title">{{ __('Upload a file') }}</h2>
    <form class="graph__form" method="POST" action="{{ route('imports.store') }}" enctype="multipart/form-data">
        @csrf
        <label class="capture__label" for="import-file">{{ __('CSV or XLSX file') }}</label>
        <input class="capture__text" id="import-file" name="file" type="file" accept=".csv,.xlsx" required @error('file') aria-invalid="true" aria-describedby="import-file-error" @enderror>
        @error('file')<p class="capture__error" id="import-file-error" role="alert">{{ $message }}</p>@enderror

        @include('graph._visibility', ['bag' => 'default', 'id' => 'import-visibility'])
        <button class="button button--primary" type="submit">{{ __('Upload') }}</button>
    </form>
</section>
