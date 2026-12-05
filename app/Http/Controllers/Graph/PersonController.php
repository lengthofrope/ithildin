<?php

namespace App\Http\Controllers\Graph;

use App\Graph\ManualEntry;
use App\Http\Controllers\Controller;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Adds a person to the graph of the active realm by hand.
 */
class PersonController extends Controller
{
    use ResolvesWritableRealm;

    /**
     * @param ManualEntry $entry the write path for hand-entered people and facts
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     */
    public function __construct(
        private readonly ManualEntry $entry,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * Validate the form and add the person.
     */
    public function store(Request $request): RedirectResponse
    {
        $realm = $this->writableRealm($request, $this->resolver, $this->access);
        $data = $request->validateWithBag('addPerson', [
            'name' => ['required', 'string', 'max:255'],
            'aliases' => ['nullable', 'string', 'max:1000'],
            'birth_year' => ['nullable', 'integer', 'min:1', 'max:'.now()->year],
            'visibility' => ['nullable', Rule::enum(NoteVisibility::class)],
        ]);

        $aliases = array_values(array_filter(array_map('trim', explode(',', $data['aliases'] ?? '')), fn (string $alias) => $alias !== ''));

        $this->entry->addPerson(
            $request->user(),
            $realm,
            trim($data['name']),
            $aliases,
            isset($data['birth_year']) ? (int) $data['birth_year'] : null,
            NoteVisibility::from($data['visibility'] ?? NoteVisibility::Shared->value),
        );

        return redirect()->route('graph.people')->with('status', __(':name added.', ['name' => trim($data['name'])]));
    }
}
