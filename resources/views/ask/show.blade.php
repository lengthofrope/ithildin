@extends('layouts.app')

@section('title', __('Ask').' · '.config('app.name'))

@section('content')
    <x-page :title="__('Ask')" :lede="$realm ? $realm->name.($location ? ' · '.$location : '') : null">
        @if ($realm === null)
            <x-empty>{{ __('Choose a realm to ask a question.') }}</x-empty>
        @else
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

            @if ($turns !== [])
                <ol class="ask__turns">
                    @foreach (array_reverse($turns) as $turn)
                        <li class="ask__item" @if ($loop->first) id="ask-latest" @endif>
                            <details class="ask__turn" @if ($loop->first) open @endif>
                                <summary class="ask__question">{{ $turn['question'] }}</summary>
                                <section class="ask__answer" aria-label="{{ __('Answer') }}">
                                    @if ($turn['mode'] === 'fallback')
                                        <p class="ask__notice" role="status">
                                            {{ __('Answered by the fixed search pipeline') }}@if ($reason = \App\Querying\FallbackReason::tryFrom((string) $turn['fallback_reason'])): {{ __($reason->description()) }}@endif
                                        </p>
                                    @endif
                                    <p class="ask__text">{{ $turn['answer'] }}</p>
                                    @if ($turn['citations'] === [])
                                        <p class="ask__hint">{{ __('No cited sources') }}</p>
                                    @else
                                        <details class="ask__sources">
                                            <summary class="ask__sources-title">{{ __('Sources') }} ({{ count($turn['citations']) }})</summary>
                                            <ul class="ask__source-list">
                                                @foreach ($turn['citations'] as $citation)
                                                    <li class="ask__source">
                                                        @php
                                                            $href = match (true) {
                                                                $citation['kind'] === 'note' => route('notes.show', $citation['id']),
                                                                $citation['kind'] === 'node' && $citation['type'] === 'Person' => route('graph.people.show', $citation['id']),
                                                                default => null,
                                                            };
                                                        @endphp
                                                        @if ($href)
                                                            <a href="{{ $href }}"><span class="ask__kind">{{ __($citation['kind']) }}</span> <span>{{ \Illuminate\Support\Str::limit($citation['label'], 140) }}</span></a>
                                                        @else
                                                            <span><span class="ask__kind">{{ __($citation['kind']) }}</span> <span>{{ \Illuminate\Support\Str::limit($citation['label'], 140) }}</span></span>
                                                        @endif
                                                        @if ($citation['origin'] === 'enrichment')
                                                            <span class="ask__enrichment">{{ __('Added by enrichment') }}@if (! empty($citation['source'])), {{ __('from :source', ['source' => $citation['source']]) }}@endif</span>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                    @if ($turn['tool_log'] !== [])
                                        <details class="ask__knows">
                                            <summary>{{ __('How Ithildin knows') }}</summary>
                                            <ul>
                                                @foreach ($turn['tool_log'] as $call)
                                                    <li>{{ $call['name'] }}: {{ __(':nodes entities, :edges facts, :notes notes', ['nodes' => $call['nodes'], 'edges' => $call['edges'], 'notes' => $call['notes']]) }}@if ($call['error']) ({{ $call['error'] }})@endif</li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </section>
                            </details>
                        </li>
                    @endforeach
                </ol>
                <form method="POST" action="{{ route('ask.clear') }}">
                    @csrf
                    @method('DELETE')
                    <button class="button" type="submit">{{ __('Clear history') }}</button>
                </form>
            @endif

            @if ($failed)
                <x-empty class="ask__state" role="status">{{ __('Could not answer') }}</x-empty>
            @elseif ($turns === [])
                <section class="ask__suggestions" aria-labelledby="ask-suggestions-title">
                    <h2 class="ask__sources-title" id="ask-suggestions-title">{{ __('Questions to try') }}</h2>
                    <ul class="ask__hints">
                        <li>{{ __('Who did I meet last month?') }}</li>
                        <li>{{ __('What did I note about my last trip?') }}</li>
                        <li>{{ __('How are these two people connected?') }}</li>
                    </ul>
                </section>
            @endif
        @endif
    </x-page>
@endsection
