<?php

namespace App\Eval;

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\Extractor;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\MemberAdministration;
use App\Realms\MembershipManager;
use App\Realms\RealmManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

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
     * @param  ModelClientFactory  $models  checks that an extraction model is available
     * @param  Extractor  $extractor  proposes the facts of a fixture note
     * @param  ExtractionReview  $review  approves the proposals
     * @param  MemberAdministration  $administration  links the owner to their person node
     */
    public function __construct(
        private readonly RealmManager $realms,
        private readonly MembershipManager $memberships,
        private readonly EvalGraphFixtures $graph,
        private readonly ModelClientFactory $models,
        private readonly Extractor $extractor,
        private readonly ExtractionReview $review,
        private readonly MemberAdministration $administration,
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
            $extractionIds = array_column(json_decode(file_get_contents(base_path(self::EXTRACTION_NOTES)), true, flags: JSON_THROW_ON_ERROR), 'id');
            $realm = $this->realm($owner, [...array_column($fixtures, 'id'), ...$extractionIds]);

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
     * Run the extraction fixture notes of the realm through the extractor and approve every proposal as the owner; notes with a reviewed extraction are skipped, so a second run changes nothing, an open one is approved and a note whose extraction failed is extracted again and its failed extraction superseded.
     *
     * @return int the number of approved items; a proposed node that matched an existing node is linked to it first, as a reviewer would, so only unmatched nodes are created
     *
     * @throws AuthorizationException when the owner is not a global admin
     * @throws \App\ModelProviders\Exceptions\ModelNotConfigured when the realm has no extraction model, before any note is inserted
     * @throws \App\ModelProviders\Exceptions\ModelCapabilityMissing when the extraction model lacks its capability
     * @throws \JsonException when the fixture file is not valid JSON
     * @throws InvalidArgumentException when a note names an author key other than the owner or already exists in another realm
     * @throws RuntimeException when the extractor fails a note, naming the note and the reason
     */
    public function extract(User $owner, Realm $realm, string $path = self::EXTRACTION_NOTES): int
    {
        if (! $owner->is_global_admin) {
            throw new AuthorizationException('Only a global admin can load the eval fixture.');
        }

        $fixtures = $this->fixtures($path);
        $this->models->chat(ModelRole::Extraction, $realm);

        $this->linkOwner($owner, $realm);

        $notes = DB::transaction(fn (): array => $this->insertNotes($owner, $realm, $fixtures));
        $approved = 0;

        foreach ($notes as $note) {
            if (Extraction::where('note_id', $note->id)->where('status', ExtractionStatus::Reviewed->value)->exists()) {
                continue;
            }

            Extraction::where('note_id', $note->id)->where('status', ExtractionStatus::Failed->value)->update(['status' => ExtractionStatus::Superseded->value]);

            $extraction = Extraction::where('note_id', $note->id)->where('status', ExtractionStatus::Proposed->value)->latest('id')->first()
                ?? $this->extractor->extract($note);

            if ($extraction->status !== ExtractionStatus::Proposed) {
                throw new RuntimeException("Extraction of fixture note {$note->id} ended as {$extraction->status->value}: {$extraction->error}");
            }

            $approved += $this->linkSuggested($owner, $extraction);
            $approved += $this->review->approveAll($owner, $extraction);
        }

        return $approved;
    }

    /**
     * Link the owner's membership to the person "Me" so that "I", "dad" and "my sister" resolve during extraction; a membership that is already linked keeps its link, and the person is entered by hand when the realm has none.
     *
     * @throws AuthorizationException when the owner is not a global admin
     */
    public function linkOwner(User $owner, Realm $realm): void
    {
        if (! $owner->is_global_admin) {
            throw new AuthorizationException('Only a global admin can load the eval fixture.');
        }

        $membership = RealmMembership::where('realm_id', $realm->id)->where('user_id', $owner->id)->firstOrFail();

        if ($membership->person_node_id !== null) {
            return;
        }

        $this->administration->linkPerson($owner, $membership, $this->graph->ownerPersonId($owner, $realm));
    }

    /**
     * Link every open node proposal that has a suggested existing node and no ambiguous options to that node.
     *
     * @return int the number of linked items
     */
    private function linkSuggested(User $owner, Extraction $extraction): int
    {
        $linked = 0;

        foreach ($extraction->items()->where('kind', 'node')->where('status', ExtractionItemStatus::Proposed->value)->orderBy('id')->get() as $item) {
            if ($item->suggested_match === null || $item->options) {
                continue;
            }

            $this->review->link($owner, $item);
            $linked++;
        }

        return $linked;
    }

    /**
     * Decode the extraction fixture notes and refuse an unknown author key.
     *
     * @return list<array<string, mixed>>
     *
     * @throws \JsonException
     * @throws InvalidArgumentException
     */
    private function fixtures(string $path): array
    {
        $fixtures = json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixtures as $fixture) {
            if ($fixture['author'] !== self::OWNER_KEY) {
                throw new InvalidArgumentException("Fixture note {$fixture['id']} has unknown author key \"{$fixture['author']}\".");
            }
        }

        return $fixtures;
    }

    /**
     * Insert the fixture notes that are missing from the realm and return every fixture note of the realm in file order.
     *
     * @param  list<array<string, mixed>>  $fixtures
     * @return list<Note>
     *
     * @throws InvalidArgumentException when a fixture note exists in another realm
     */
    private function insertNotes(User $owner, Realm $realm, array $fixtures): array
    {
        $ids = array_column($fixtures, 'id');
        $elsewhere = Note::whereKey($ids)->where('realm_id', '!=', $realm->id)->pluck('id')->all();
        if ($elsewhere !== []) {
            throw new InvalidArgumentException('Fixture notes already exist in another realm: '.implode(', ', $elsewhere));
        }

        $existing = Note::whereKey($ids)->pluck('id')->all();

        return array_map(fn (array $fixture): Note => in_array($fixture['id'], $existing, true)
            ? Note::findOrFail($fixture['id'])
            : Note::create([
                'id' => $fixture['id'],
                'realm_id' => $realm->id,
                'author_id' => $owner->id,
                'text' => $fixture['text'],
                'visibility' => $fixture['visibility'],
                'origin' => NoteOrigin::Capture,
                'created_at' => Carbon::parse($fixture['created_at']),
            ]), $fixtures);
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
