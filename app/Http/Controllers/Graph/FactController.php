<?php

namespace App\Http\Controllers\Graph;

use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\Ontology;
use App\Graph\PeopleDirectory;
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
 * Adds a generic fact by hand; each end is a new node of the ontology or a visible person picked by id.
 */
class FactController extends Controller
{
    use ResolvesWritableRealm;

    /**
     * @param ManualEntry $entry the write path for hand-entered people and facts
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param Ontology $ontology the only reader of the ontology config
     * @param PeopleDirectory $people the visible people a fact end may be picked from
     */
    public function __construct(
        private readonly ManualEntry $entry,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly Ontology $ontology,
        private readonly PeopleDirectory $people,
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
        $personIds = array_column($this->people->people($request->user(), $realm), 'id');
        $data = $request->validateWithBag('addFact', [
            'subject_id' => ['nullable', 'string', Rule::in($personIds)],
            'subject_label' => ['required_without:subject_id', 'nullable', Rule::in($labels)],
            'subject_name' => ['required_without:subject_id', 'nullable', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:64'],
            'object_id' => ['nullable', 'string', Rule::in($personIds)],
            'object_label' => ['required_without:object_id', 'nullable', Rule::in($labels)],
            'object_name' => ['required_without:object_id', 'nullable', 'string', 'max:255'],
            'visibility' => ['nullable', Rule::enum(NoteVisibility::class)],
        ]);

        try {
            $this->entry->addFact(
                $request->user(),
                $realm,
                $this->end($data, 'subject'),
                $data['type'],
                $this->end($data, 'object'),
                NoteVisibility::from($data['visibility'] ?? NoteVisibility::Shared->value),
            );
        } catch (GraphWriteRefused $exception) {
            throw ValidationException::withMessages(['subject_id' => $exception->getMessage()])->errorBag('addFact');
        } catch (UnknownOntologyType $exception) {
            throw ValidationException::withMessages(['type' => $exception->getMessage()])->errorBag('addFact');
        }

        return redirect()->route('graph.people')->with('status', __('Fact added.'));
    }

    /**
     * One end of the fact: the picked person's id, or a new node of the chosen kind and name.
     *
     * @param array<string, mixed> $data the validated form input
     * @return string|array{label: string, name: string}
     */
    private function end(array $data, string $side): string|array
    {
        return ($data["{$side}_id"] ?? null) ?: ['label' => $data["{$side}_label"], 'name' => trim($data["{$side}_name"])];
    }
}
