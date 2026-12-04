@extends('layouts.app')

@section('title', __('Ask').' · '.config('app.name'))

@section('content')
    <h1 class="shell__title">{{ __('Ask') }}</h1>

    @if ($realm === null)
        <p class="shell__lede">{{ __('Choose a realm to ask a question.') }}</p>
    @else
        <p class="shell__lede ask__scope">{{ $realm->name }}@if ($location) · {{ $location }}@endif</p>

        <section class="ask" aria-labelledby="ask-title">
            <h2 class="capture__title" id="ask-title">{{ __('Ask the :realm realm', ['realm' => $realm->name]) }}</h2>
            <form class="ask__form" method="POST" action="{{ route('ask.store') }}" data-message-busy="{{ __('Searching your notes…') }}">
                @csrf
                <label class="capture__label" for="ask-question">{{ __('Question') }}</label>
                <textarea class="capture__text" id="ask-question" name="question" rows="3" maxlength="{{ \App\Http\Controllers\AskController::MAX_QUESTION_LENGTH }}" required>{{ old('question', $question) }}</textarea>
                @error('question')
                    <p class="capture__error" role="alert">{{ $message }}</p>
                @enderror
                <button class="button button--primary" type="submit">{{ __('Ask') }}</button>
            </form>
        </section>

        @if ($failed)
            <p class="ask__state" role="status">{{ __('Could not answer') }}</p>
        @elseif ($answer && ! $answer->foundNotes())
            <p class="ask__state" role="status">{{ __('No matching notes found') }}</p>
        @elseif ($answer)
            <section class="ask__answer" aria-labelledby="ask-answer-title">
                <h2 class="capture__title" id="ask-answer-title">{{ __('Answer') }}</h2>
                <p class="ask__text">{{ $answer->text }}</p>
                @if ($sources->isNotEmpty())
                    <h3 class="ask__sources-title">{{ __('Sources') }}</h3>
                    <ul class="ask__sources">
                        @foreach ($sources as $note)
                            <li class="ask__source">
                                <a href="{{ route('notes.show', $note->id) }}">
                                    <time datetime="{{ $note->created_at->toIso8601String() }}">{{ $note->created_at->format('j M Y') }}</time>
                                    <span>{{ \Illuminate\Support\Str::limit($note->text, 140) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    @endif
@endsection
