<div class="graph__forms">
    <section class="graph__form-card" aria-labelledby="graph-person-title">
        <h2 class="capture__title" id="graph-person-title">{{ __('Add a person') }}</h2>
        <form class="graph__form" method="POST" action="{{ route('graph.people.store') }}">
            @csrf
            <label class="capture__label" for="person-name">{{ __('Name') }}</label>
            <input class="capture__text" id="person-name" name="name" type="text" value="{{ old('name') }}" required>
            @error('name')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="person-aliases">{{ __('Aliases (comma separated)') }}</label>
            <input class="capture__text" id="person-aliases" name="aliases" type="text" value="{{ old('aliases') }}">
            @error('aliases')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="person-birth-year">{{ __('Birth year') }}</label>
            <input class="capture__text" id="person-birth-year" name="birth_year" type="number" value="{{ old('birth_year') }}">
            @error('birth_year')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            @include('graph._visibility', ['id' => 'person-visibility'])
            <button class="button button--primary" type="submit">{{ __('Add person') }}</button>
        </form>
    </section>

    <section class="graph__form-card" aria-labelledby="graph-relation-title">
        <h2 class="capture__title" id="graph-relation-title">{{ __('Add a relation') }}</h2>
        <form class="graph__form" method="POST" action="{{ route('graph.relations.store') }}">
            @csrf
            <label class="capture__label" for="relation-person">{{ __('Person') }}</label>
            <select class="capture__text" id="relation-person" name="person_id" required>
                <option value="">{{ __('Choose a person') }}</option>
                @foreach ($people as $person)
                    <option value="{{ $person['id'] }}" @selected(old('person_id') === $person['id'])>{{ $person['name'] }}</option>
                @endforeach
            </select>
            @error('person_id')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="relation-type">{{ __('Relation') }}</label>
            <select class="capture__text" id="relation-type" name="type" required>
                @foreach (['PARENT_OF' => 'is the parent of', 'PARTNER_OF' => 'is the partner of', 'SIBLING_OF' => 'is the sibling of'] as $type => $phrase)
                    <option value="{{ $type }}" @selected(old('type') === $type)>{{ __($phrase) }}</option>
                @endforeach
            </select>
            @error('type')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="relation-other">{{ __('Other person') }}</label>
            <select class="capture__text" id="relation-other" name="other_person_id">
                <option value="">{{ __('A new person') }}</option>
                @foreach ($people as $person)
                    <option value="{{ $person['id'] }}" @selected(old('other_person_id') === $person['id'])>{{ $person['name'] }}</option>
                @endforeach
            </select>
            @error('other_person_id')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="relation-other-name">{{ __('Name of the new person') }}</label>
            <input class="capture__text" id="relation-other-name" name="other_name" type="text" value="{{ old('other_name') }}">
            @error('other_name')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            @include('graph._visibility', ['id' => 'relation-visibility'])
            <button class="button button--primary" type="submit">{{ __('Add relation') }}</button>
        </form>
    </section>

    <section class="graph__form-card" aria-labelledby="graph-fact-title">
        <h2 class="capture__title" id="graph-fact-title">{{ __('Add a fact') }}</h2>
        <form class="graph__form" method="POST" action="{{ route('graph.facts.store') }}">
            @csrf
            <label class="capture__label" for="fact-subject-label">{{ __('Subject kind') }}</label>
            <select class="capture__text" id="fact-subject-label" name="subject_label" required>
                @foreach ($labels as $label)
                    <option value="{{ $label }}" @selected(old('subject_label') === $label)>{{ $label }}</option>
                @endforeach
            </select>
            @error('subject_label')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="fact-subject-name">{{ __('Subject name') }}</label>
            <input class="capture__text" id="fact-subject-name" name="subject_name" type="text" value="{{ old('subject_name') }}" required>
            @error('subject_name')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="fact-type">{{ __('Relation') }}</label>
            <select class="capture__text" id="fact-type" name="type" required>
                @foreach ($factTypes as $type => $pairs)
                    <option value="{{ $type }}" @selected(old('type') === $type)>{{ $type }} ({{ implode('; ', $pairs) }})</option>
                @endforeach
            </select>
            @error('type')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="fact-object-label">{{ __('Object kind') }}</label>
            <select class="capture__text" id="fact-object-label" name="object_label" required>
                @foreach ($labels as $label)
                    <option value="{{ $label }}" @selected(old('object_label') === $label)>{{ $label }}</option>
                @endforeach
            </select>
            @error('object_label')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            <label class="capture__label" for="fact-object-name">{{ __('Object name') }}</label>
            <input class="capture__text" id="fact-object-name" name="object_name" type="text" value="{{ old('object_name') }}" required>
            @error('object_name')<p class="capture__error" role="alert">{{ $message }}</p>@enderror

            @include('graph._visibility', ['id' => 'fact-visibility'])
            <button class="button button--primary" type="submit">{{ __('Add fact') }}</button>
        </form>
    </section>
</div>
