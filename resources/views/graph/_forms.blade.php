@php
    $old = fn (string $bag, string $key, mixed $default = null) => $errors->hasBag($bag) ? old($key, $default) : $default;
@endphp
<div class="graph__forms">
    <section class="graph__form-card" aria-labelledby="graph-person-title">
        <h2 class="capture__title" id="graph-person-title">{{ __('Add a person') }}</h2>
        <form class="graph__form" method="POST" action="{{ route('graph.people.store') }}">
            @csrf
            <label class="capture__label" for="person-name">{{ __('Name') }}</label>
            <input class="capture__text" id="person-name" name="name" type="text" value="{{ $old('addPerson', 'name') }}" required>
            @if ($errors->addPerson->has('name'))<p class="capture__error" role="alert">{{ $errors->addPerson->first('name') }}</p>@endif

            <label class="capture__label" for="person-aliases">{{ __('Aliases (comma separated)') }}</label>
            <input class="capture__text" id="person-aliases" name="aliases" type="text" value="{{ $old('addPerson', 'aliases') }}">
            @if ($errors->addPerson->has('aliases'))<p class="capture__error" role="alert">{{ $errors->addPerson->first('aliases') }}</p>@endif

            <label class="capture__label" for="person-birth-year">{{ __('Birth year') }}</label>
            <input class="capture__text" id="person-birth-year" name="birth_year" type="number" value="{{ $old('addPerson', 'birth_year') }}">
            @if ($errors->addPerson->has('birth_year'))<p class="capture__error" role="alert">{{ $errors->addPerson->first('birth_year') }}</p>@endif

            @include('graph._visibility', ['bag' => 'addPerson', 'id' => 'person-visibility'])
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
                    <option value="{{ $person['id'] }}" @selected($old('addRelation', 'person_id') === $person['id'])>{{ $person['name'] }}</option>
                @endforeach
            </select>
            @if ($errors->addRelation->has('person_id'))<p class="capture__error" role="alert">{{ $errors->addRelation->first('person_id') }}</p>@endif

            <label class="capture__label" for="relation-type">{{ __('Relation') }}</label>
            <select class="capture__text" id="relation-type" name="type" required>
                @foreach (['PARENT_OF' => 'is the parent of', 'PARTNER_OF' => 'is the partner of', 'SIBLING_OF' => 'is the sibling of'] as $type => $phrase)
                    <option value="{{ $type }}" @selected($old('addRelation', 'type') === $type)>{{ __($phrase) }}</option>
                @endforeach
            </select>
            @if ($errors->addRelation->has('type'))<p class="capture__error" role="alert">{{ $errors->addRelation->first('type') }}</p>@endif

            <label class="capture__label" for="relation-other">{{ __('Other person') }}</label>
            <select class="capture__text" id="relation-other" name="other_person_id">
                <option value="">{{ __('A new person') }}</option>
                @foreach ($people as $person)
                    <option value="{{ $person['id'] }}" @selected($old('addRelation', 'other_person_id') === $person['id'])>{{ $person['name'] }}</option>
                @endforeach
            </select>
            @if ($errors->addRelation->has('other_person_id'))<p class="capture__error" role="alert">{{ $errors->addRelation->first('other_person_id') }}</p>@endif

            <label class="capture__label" for="relation-other-name">{{ __('Name of the new person') }}</label>
            <input class="capture__text" id="relation-other-name" name="other_name" type="text" value="{{ $old('addRelation', 'other_name') }}">
            @if ($errors->addRelation->has('other_name'))<p class="capture__error" role="alert">{{ $errors->addRelation->first('other_name') }}</p>@endif

            @include('graph._visibility', ['bag' => 'addRelation', 'id' => 'relation-visibility'])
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
                    <option value="{{ $label }}" @selected($old('addFact', 'subject_label') === $label)>{{ $label }}</option>
                @endforeach
            </select>
            @if ($errors->addFact->has('subject_label'))<p class="capture__error" role="alert">{{ $errors->addFact->first('subject_label') }}</p>@endif

            <label class="capture__label" for="fact-subject-name">{{ __('Subject name') }}</label>
            <input class="capture__text" id="fact-subject-name" name="subject_name" type="text" value="{{ $old('addFact', 'subject_name') }}" required>
            @if ($errors->addFact->has('subject_name'))<p class="capture__error" role="alert">{{ $errors->addFact->first('subject_name') }}</p>@endif

            <label class="capture__label" for="fact-type">{{ __('Relation') }}</label>
            <select class="capture__text" id="fact-type" name="type" required>
                @foreach ($factTypes as $type => $pairs)
                    <option value="{{ $type }}" @selected($old('addFact', 'type') === $type)>{{ $type }} ({{ implode('; ', $pairs) }})</option>
                @endforeach
            </select>
            @if ($errors->addFact->has('type'))<p class="capture__error" role="alert">{{ $errors->addFact->first('type') }}</p>@endif

            <label class="capture__label" for="fact-object-label">{{ __('Object kind') }}</label>
            <select class="capture__text" id="fact-object-label" name="object_label" required>
                @foreach ($labels as $label)
                    <option value="{{ $label }}" @selected($old('addFact', 'object_label') === $label)>{{ $label }}</option>
                @endforeach
            </select>
            @if ($errors->addFact->has('object_label'))<p class="capture__error" role="alert">{{ $errors->addFact->first('object_label') }}</p>@endif

            <label class="capture__label" for="fact-object-name">{{ __('Object name') }}</label>
            <input class="capture__text" id="fact-object-name" name="object_name" type="text" value="{{ $old('addFact', 'object_name') }}" required>
            @if ($errors->addFact->has('object_name'))<p class="capture__error" role="alert">{{ $errors->addFact->first('object_name') }}</p>@endif

            @include('graph._visibility', ['bag' => 'addFact', 'id' => 'fact-visibility'])
            <button class="button button--primary" type="submit">{{ __('Add fact') }}</button>
        </form>
    </section>
</div>
