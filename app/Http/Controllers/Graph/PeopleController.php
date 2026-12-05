<?php

namespace App\Http\Controllers\Graph;

use App\Graph\Ontology;
use App\Graph\PeopleDirectory;
use App\Graph\UnknownOntologyType;
use App\Http\Controllers\Controller;
use App\Realms\ActiveRealmResolver;
use App\Realms\PersonLinks;
use App\Realms\RealmAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows the people of the active realm with their relations and, for writers, the forms to add people and facts.
 */
class PeopleController extends Controller
{
    private const AUTOMATIC_TYPES = ['MENTIONED_IN', 'SAME_AS'];

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param PeopleDirectory $directory reads the people the user may see
     * @param Ontology $ontology the only reader of the ontology config
     * @param PersonLinks $personLinks tells which person nodes are members
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly PeopleDirectory $directory,
        private readonly Ontology $ontology,
        private readonly PersonLinks $personLinks,
    ) {
    }

    /**
     * Show the directory and the entry forms.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);
        $labels = array_values(array_diff($this->ontology->labels(), ['Note']));
        $people = $realm ? $this->directory->people($user, $realm) : [];

        return view('graph.people', [
            'realm' => $realm,
            'people' => $people,
            'memberNames' => $realm ? $this->personLinks->memberNames($realm) : [],
            'mayWrite' => $realm !== null && $this->access->mayWrite($user, $realm),
            'labels' => $labels,
            'factTypes' => $this->factTypes($labels),
        ]);
    }

    /**
     * The relationship types a hand-entered fact may use, each with the label pairs the ontology allows.
     *
     * @param list<string> $labels
     * @return array<string, list<string>>
     */
    private function factTypes(array $labels): array
    {
        $types = [];

        foreach (array_diff($this->ontology->relationshipTypes(), self::AUTOMATIC_TYPES) as $type) {
            foreach ($labels as $from) {
                foreach ($labels as $to) {
                    if ($this->allows($type, $from, $to)) {
                        $types[$type][] = "{$from} to {$to}";
                    }
                }
            }
        }

        return $types;
    }

    /**
     * Whether the ontology allows the relationship between the two labels.
     */
    private function allows(string $type, string $from, string $to): bool
    {
        try {
            $this->ontology->assertRelationship($type, $from, $to);
        } catch (UnknownOntologyType) {
            return false;
        }

        return true;
    }
}
