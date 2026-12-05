@extends('layouts.app')

@section('content')
    <x-page :title="$greeting" :lede="$lede ?? __('Type it plainly. The structure is Ithildin\'s job.')">
        @auth
            @if ($realm)
                @if ($canCapture)
                    <section class="capture" aria-labelledby="capture-title">
                        <h2 class="capture__title" id="capture-title">{{ __('New note') }}</h2>
                        @if (session('status'))
                            <p class="capture__notice" role="status">{{ session('status') }}</p>
                        @endif
                        @error('text')
                            <p class="capture__error" role="alert">{{ $message }}</p>
                        @enderror
                        <form class="capture__form" method="POST" action="{{ route('notes.store') }}" data-capture-form data-realm-id="{{ $realm->id }}" data-user-id="{{ auth()->id() }}">
                            @csrf
                            <label class="capture__label" for="capture-text">{{ __('Note text') }}</label>
                            <textarea class="capture__text" id="capture-text" name="text" rows="5" maxlength="{{ $maxLength }}" required placeholder="{{ __('Type it plainly. The structure is Ithildin\'s job.') }}" data-capture-text>{{ old('text') }}</textarea>
                            <p class="capture__realm">{{ __('Saving to the :realm realm', ['realm' => $realm->name]) }}</p>
                            <div class="capture__actions">
                                <fieldset class="capture__visibility">
                                    <legend class="capture__label">{{ __('Visibility') }}</legend>
                                    <label class="capture__choice"><input type="radio" name="visibility" value="shared" checked> {{ __('Shared') }}</label>
                                    <label class="capture__choice"><input type="radio" name="visibility" value="private"> {{ __('Private') }}</label>
                                </fieldset>
                                <button class="button button--primary" type="submit">{{ __('Save note') }}</button>
                            </div>
                            <p class="capture__feedback" role="status" data-capture-feedback></p>
                            <h3 class="capture__rejected-title" data-capture-rejected-heading hidden>{{ __('Not saved') }}</h3>
                            <ul class="capture__rejected" data-capture-rejected></ul>
                        </form>
                    </section>
                @else
                    <p class="shell__lede" role="status">{{ __('Your role in this realm is read-only.') }}</p>
                @endif

                <section class="recent" aria-labelledby="recent-title">
                    <div class="recent__header">
                        <h2 class="capture__title" id="recent-title">{{ __('Recent notes') }}</h2>
                        <a class="recent__all" href="{{ route('notes.index') }}">{{ __('All notes') }}</a>
                    </div>
                    <div data-recent-notes>
                        @if ($notes->isEmpty())
                            <x-empty :title="__('No notes yet.')">{{ __('Notes you save appear here.') }}</x-empty>
                        @else
                            @include('home._recent', ['notes' => $notes, 'statuses' => $statuses])
                        @endif
                    </div>
                </section>
            @else
                <p class="shell__lede">{{ __('You are not in a realm yet. Ask an admin to add you to one.') }}</p>
            @endif
        @endauth

        @if ($realm)
            <x-slot:aside>
                    <section class="counters" aria-label="{{ __('Overview') }}">
                        @foreach ($counters as $key => $counter)
                            <a class="counter" data-counter="{{ $key }}" href="{{ $counter['url'] }}">
                                <span class="counter__count">{{ $counter['count'] }}</span>
                                <span class="counter__label">{{ $counter['label'] }}</span>
                            </a>
                        @endforeach
                    </section>

                @if ($discovery && ($discovery['suggestions'] !== [] || $discovery['clusters'] !== []))
                    @include('home._hidden-connections', ['discovery' => $discovery])
                @endif

                <section class="ask ask--card" aria-labelledby="home-ask-title">
                    <h2 class="capture__title" id="home-ask-title">{{ __('Ask the :realm realm', ['realm' => $realm->name]) }}</h2>
                    <form class="ask__form" method="POST" action="{{ route('ask.store') }}" data-message-busy="{{ __('Searching your notes…') }}">
                        @csrf
                        <label class="capture__label" for="home-ask-question">{{ __('Question') }}</label>
                        <textarea class="capture__text" id="home-ask-question" name="question" rows="2" maxlength="{{ \App\Http\Controllers\AskController::MAX_QUESTION_LENGTH }}" required>{{ old('question') }}</textarea>
                        @error('question')
                            <p class="capture__error" id="home-ask-error" role="alert">{{ $message }}</p>
                        @enderror
                        <button class="button button--primary" type="submit">{{ __('Ask') }}</button>
                    </form>
                </section>

            </x-slot:aside>
        @endif
    </x-page>
@endsection
