<?php

namespace App\Eval;

use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\MembershipManager;
use App\Realms\RealmManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Loads the eval fixture notes into the realm "Eval", creating the realm when it is missing and inserting only notes that are not there yet.
 */
class EvalFixtureLoader
{
    public const REALM_NAME = 'Eval';

    public const DEFAULT_PATH = 'evals/fixtures/notes.json';

    public const EXTRACTION_NOTES = 'docs/eval/extraction-notes.json';

    public const EXTRACTION_QUESTIONS = 'docs/eval/extraction-questions.json';

    public const OWNER_KEY = 'owner';

    /**
     * @param  RealmManager  $realms  creates the realm with the owner as realm admin
     * @param  MembershipManager  $memberships  adds the owner to a realm that already exists
     * @param  EvalGraphFixtures  $graph  loads the graph fixtures
     */
    public function __construct(
        private readonly RealmManager $realms,
        private readonly MembershipManager $memberships,
        private readonly EvalGraphFixtures $graph,
    ) {}

    /**
     * Ensure the realm "Eval" holds every fixture note, written by the owner, and return the realm.
     *
     * @throws AuthorizationException when the owner is not a global admin
     * @throws \JsonException when the fixture file is not valid JSON
     * @throws InvalidArgumentException when a fixture note names an author key other than the owner, its id already exists in another realm, or an existing realm "Eval" holds a note that is not in the fixture
     */
    public function load(User $owner, string $path = self::DEFAULT_PATH): Realm
    {
        if (! $owner->is_global_admin) {
            throw new AuthorizationException('Only a global admin can load the eval fixture.');
        }

        $fixtures = json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixtures as $fixture) {
            if ($fixture['author'] !== self::OWNER_KEY) {
                throw new InvalidArgumentException("Fixture note {$fixture['id']} has unknown author key \"{$fixture['author']}\".");
            }
        }

        return DB::transaction(function () use ($owner, $fixtures): Realm {
            $realm = $this->realm($owner, array_column($fixtures, 'id'));

            $elsewhere = Note::whereKey(array_column($fixtures, 'id'))->where('realm_id', '!=', $realm->id)->pluck('id')->all();
            if ($elsewhere !== []) {
                throw new InvalidArgumentException('Fixture notes already exist in another realm: '.implode(', ', $elsewhere));
            }

            $existing = Note::whereKey(array_column($fixtures, 'id'))->pluck('id')->all();

            foreach ($fixtures as $fixture) {
                if (in_array($fixture['id'], $existing, true)) {
                    continue;
                }

                Note::create([
                    'id' => $fixture['id'],
                    'realm_id' => $realm->id,
                    'author_id' => $owner->id,
                    'text' => $fixture['text'],
                    'visibility' => $fixture['visibility'],
                    'origin' => NoteOrigin::Capture,
                    'created_at' => Carbon::parse($fixture['created_at']),
                ]);
            }

            return $realm;
        });
    }

    /**
     * Load the graph fixtures (collection import, people, relations and likes) into the realm, adding only what is not there yet.
     *
     * @throws AuthorizationException when the owner is not a global admin
     * @throws \JsonException when a graph fixture file is not valid JSON
     */
    public function loadGraph(User $owner, Realm $realm): void
    {
        if (! $owner->is_global_admin) {
            throw new AuthorizationException('Only a global admin can load the eval fixture.');
        }

        $this->graph->load($owner, $realm);
    }

    /**
     * Return the realm "Eval" with the owner as a member, creating the realm when it is missing.
     *
     * @param  list<string>  $fixtureIds  the ids of the fixture notes; an existing realm holding any other note is refused, except the manual notes the graph fixtures enter
     *
     * @throws InvalidArgumentException when the existing realm holds a note that is not in the fixture
     */
    private function realm(User $owner, array $fixtureIds): Realm
    {
        $realm = Realm::where('name', self::REALM_NAME)->first();

        if ($realm === null) {
            return $this->realms->create($owner, self::REALM_NAME);
        }

        $foreign = Note::where('realm_id', $realm->id)->whereKeyNot($fixtureIds)->where('origin', '!=', NoteOrigin::Manual->value)->pluck('id')->all();
        if ($foreign !== []) {
            throw new InvalidArgumentException('The realm "'.self::REALM_NAME.'" holds notes that are not in the fixture: '.implode(', ', $foreign).'. Notes are immutable; rename that realm so the next run starts a fresh one.');
        }

        if (! RealmMembership::where('realm_id', $realm->id)->where('user_id', $owner->id)->exists()) {
            $this->memberships->add($owner, $realm, RealmRole::RealmAdmin);
        }

        return $realm;
    }
}
