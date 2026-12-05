<?php

namespace App\Http\Controllers\Graph;

use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\UnknownOntologyType;
use App\Http\Controllers\Controller;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds a family relation between an existing person and another person, existing or new, by hand.
 */
class RelationController extends Controller
{
    use ResolvesWritableRealm;

    private const TYPES = ['PARENT_OF', 'PARTNER_OF', 'SIBLING_OF'];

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
     * Validate the form and add the relation.
     *
     * @throws ValidationException when the input is invalid or a chosen person is not visible
     */
    public function store(Request $request): RedirectResponse
    {
        $realm = $this->writableRealm($request, $this->resolver, $this->access);
        $data = $request->validateWithBag('addRelation', [
            'person_id' => ['required', 'string', 'max:64'],
            'type' => ['required', Rule::in(self::TYPES)],
            'other_person_id' => ['nullable', 'string', 'max:64', 'required_without:other_name', 'different:person_id'],
            'other_name' => ['nullable', 'string', 'max:255', 'required_without:other_person_id'],
            'visibility' => ['nullable', Rule::enum(NoteVisibility::class)],
        ]);

        $other = ($data['other_person_id'] ?? null) ?: ['label' => 'Person', 'name' => trim($data['other_name'])];

        try {
            $this->entry->addFact(
                $request->user(),
                $realm,
                $data['person_id'],
                $data['type'],
                $other,
                NoteVisibility::from($data['visibility'] ?? NoteVisibility::Shared->value),
            );
        } catch (GraphWriteRefused|UnknownOntologyType) {
            throw ValidationException::withMessages(['person_id' => __('Choose a person from the list.')])->errorBag('addRelation');
        }

        return redirect()->route('graph.people')->with('status', __('Relation added.'));
    }
}
