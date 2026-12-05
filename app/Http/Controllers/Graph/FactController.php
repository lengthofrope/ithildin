<?php

namespace App\Http\Controllers\Graph;

use App\Graph\ManualEntry;
use App\Graph\Ontology;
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
 * Adds a generic fact between two new nodes of the ontology by hand.
 */
class FactController extends Controller
{
    use ResolvesWritableRealm;

    /**
     * @param ManualEntry $entry the write path for hand-entered people and facts
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(
        private readonly ManualEntry $entry,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * Validate the form and add the fact.
     *
     * @throws ValidationException when a label or the relationship is not allowed by the ontology
     */
    public function store(Request $request): RedirectResponse
    {
        $realm = $this->writableRealm($request, $this->resolver, $this->access);
        $labels = array_values(array_diff($this->ontology->labels(), ['Note']));
        $data = $request->validateWithBag('addFact', [
            'subject_label' => ['required', Rule::in($labels)],
            'subject_name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:64'],
            'object_label' => ['required', Rule::in($labels)],
            'object_name' => ['required', 'string', 'max:255'],
            'visibility' => ['nullable', Rule::enum(NoteVisibility::class)],
        ]);

        try {
            $this->entry->addFact(
                $request->user(),
                $realm,
                ['label' => $data['subject_label'], 'name' => trim($data['subject_name'])],
                $data['type'],
                ['label' => $data['object_label'], 'name' => trim($data['object_name'])],
                NoteVisibility::from($data['visibility'] ?? NoteVisibility::Shared->value),
            );
        } catch (UnknownOntologyType $exception) {
            throw ValidationException::withMessages(['type' => $exception->getMessage()])->errorBag('addFact');
        }

        return redirect()->route('graph.people')->with('status', __('Fact added.'));
    }
}
