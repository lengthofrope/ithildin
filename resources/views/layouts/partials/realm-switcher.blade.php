@auth
    @if ($switchableRealms->isNotEmpty())
        <form class="realm-switch" method="POST" action="{{ route('realm.switch') }}" data-realm-switch-form>
            @csrf
            <label class="realm-switch__label" for="realm-switch-select">{{ __('Realm') }}</label>
            <select class="realm-switch__select" id="realm-switch-select" name="realm_id" data-realm-switch-select>
                @foreach ($switchableRealms as $realm)
                    <option value="{{ $realm->id }}" @selected($realm->id === $activeRealmId)>{{ $realm->name }}</option>
                @endforeach
            </select>
            <button class="button realm-switch__submit" type="submit" data-realm-switch-submit>{{ __('Switch') }}</button>
        </form>
    @endif
@endauth
