@extends('layouts.app')

@section('title', __('Correct a fact').' · '.config('app.name'))

@section('content')
    @php($since = \Carbon\CarbonImmutable::parse($fact['valid_from'])->toDateString())
    <x-page narrow :title="__('Correct a fact')" :lede="$fact['from_name'].' '.$fact['type'].' '.$fact['to_name'].' ('.__('since :date', ['date' => $since]).')'">
    <p class="graph__meta">{{ __('An admin of :realm reviews your correction before the fact changes.', ['realm' => $realm->name]) }}</p>

    <form class="graph__form" method="POST" action="{{ route('graph.facts.correct.store', $fact['id']) }}">
        @csrf
        <fieldset>
            <legend class="capture__label">{{ __('What is wrong?') }}</legend>
            <div class="graph__choices">
            <label class="graph__choice"><input type="radio" name="kind" value="end" @checked(old('kind', 'end') === 'end')> {{ __('It no longer holds') }}</label>
            <label class="graph__choice"><input type="radio" name="kind" value="replace" @checked(old('kind') === 'replace')> {{ __('It holds for another :label', ['label' => $replacedLabel]) }}</label>
            </div>
        </fieldset>
        @error('kind')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

        <label class="capture__label" for="correct-valid-to">{{ __('Since when (empty for today)') }}</label>
        <input class="capture__text" id="correct-valid-to" name="valid_to" type="date" value="{{ old('valid_to') }}" @error('valid_to') aria-invalid="true" @enderror>
        @error('valid_to')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

        <div data-node-picker data-url="{{ route('graph.nodes') }}" data-label="{{ $replacedLabel }}">
            <label class="capture__label" for="correct-target">{{ __('The right :label (pick one, or type the name of a new one)', ['label' => $replacedLabel]) }}</label>
            <input class="capture__text" id="correct-target" name="target_name" type="text" autocomplete="off" value="{{ old('target_name') }}" data-picker-name @error('target_name') aria-invalid="true" @enderror>
            <input name="target_id" type="hidden" value="{{ old('target_id') }}" data-picker-id>
            <ul class="imports__picker" data-picker-results></ul>
        </div>
        @error('target_name')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

        <label class="capture__label" for="correct-text">{{ __('Explanation') }}</label>
        <textarea class="capture__text" id="correct-text" name="text" rows="4" required @error('text') aria-invalid="true" @enderror>{{ old('text') }}</textarea>
        @error('text')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

        <button class="button button--primary" type="submit">{{ __('Send correction') }}</button>
        <a class="button" href="{{ route('graph.people.show', $fact['person_id']) }}">{{ __('Cancel') }}</a>
    </form>
    </x-page>
@endsection
