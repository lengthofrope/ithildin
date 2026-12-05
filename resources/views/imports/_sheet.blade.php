<section class="graph__form-card" aria-labelledby="import-sheet-title">
    <h2 class="capture__title" id="import-sheet-title">{{ __('Which sheet of :file?', ['file' => $pending['name']]) }}</h2>
    <form class="graph__form" method="POST" action="{{ route('imports.store') }}">
        @csrf
        <div class="field">
        <label for="import-sheet">{{ __('Sheet') }}</label>
        <select class="capture__text" id="import-sheet" name="sheet" required @error('sheet') aria-invalid="true" aria-describedby="import-sheet-error" @enderror>
            @foreach ($pending['sheets'] as $sheet)
                <option value="{{ $sheet }}">{{ $sheet }}</option>
            @endforeach
        </select>
        @error('sheet')<p class="capture__error" id="import-sheet-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <button class="button button--primary" type="submit">{{ __('Use this sheet') }}</button>
    </form>
</section>
