@extends('layouts.app')

@section('title', __('Ontology').' · '.config('app.name'))

@section('content')
    <x-page class="admin-ontology page--stack" :title="__('Ontology')" :lede="__('Types the extraction model proposed that are not in the ontology yet. Approving one adds it for every realm; rejecting it drops the proposals that used it.')">
        @if (session('status') === 'type-approved')
            <p class="account__notice" role="status">{{ __('Type approved and added to the ontology.') }}</p>
        @elseif (session('status') === 'type-rejected')
            <p class="account__notice" role="status">{{ __('Type rejected.') }}</p>
        @endif

        @error('proposal')
            <p class="form__error" role="alert">{{ $message }}</p>
        @enderror

        @if ($proposals->isEmpty())
            <x-empty :title="__('No proposed types are waiting')">{{ __('Node labels and relationship types appear here when the extraction model proposes one that is not in the ontology yet.') }}</x-empty>
        @else
            <ul class="account__list">
                @foreach ($proposals as $entry)
                    @php($proposal = $entry['proposal'])
                    <li class="account__item account__item--stack">
                        <h2 class="account__subtitle">{{ $proposal->name }} <span class="form__hint">{{ $proposal->kind === 'label' ? __('Node label') : __('Relationship type') }} · {{ $proposal->realm?->name }}</span></h2>
                        @if ($proposal->description)
                            <p>{{ $proposal->description }}</p>
                        @endif
                        @if ($entry['examples'] !== [])
                            <p class="form__hint">{{ __('Proposed as') }}: {{ implode('; ', $entry['examples']) }}</p>
                        @endif
                        @if ($entry['noteText'] !== null)
                            <blockquote class="admin-ontology__note">{{ \Illuminate\Support\Str::limit($entry['noteText'], 300) }}</blockquote>
                        @else
                            <p class="form__hint">{{ __('The note is private; its text is not shown.') }}</p>
                        @endif

                        <form class="form" method="POST" action="{{ route('admin.ontology.approve', $proposal) }}">
                            @csrf
                            <div class="form__field">
                                <label class="form__label" for="type-description-{{ $proposal->id }}">{{ __('Description') }}</label>
                                <input class="form__input" id="type-description-{{ $proposal->id }}" name="description" type="text" maxlength="500" value="{{ old('description', $proposal->description) }}" required>
                                @error('description')
                                    <p class="form__error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                            @if ($proposal->kind === 'relationship')
                                @foreach (['from' => __('Starts at'), 'to' => __('Ends at')] as $side => $legend)
                                    <fieldset class="form__field">
                                        <legend class="form__label">{{ $legend }}</legend>
                                        @foreach ($labels as $label)
                                            <label class="form__check">
                                                <input type="checkbox" name="{{ $side }}[]" value="{{ $label }}" @checked(in_array($label, $entry[$side], true))>
                                                {{ $label }}
                                            </label>
                                        @endforeach
                                    </fieldset>
                                @endforeach
                            @endif
                            <button class="button button--primary" type="submit">{{ __('Approve') }}</button>
                        </form>
                        <form method="POST" action="{{ route('admin.ontology.reject', $proposal) }}">
                            @csrf
                            <button class="button" type="submit">{{ __('Reject') }}</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-page>
@endsection
