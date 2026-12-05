<?php

use App\Eval\EvalFixtureLoader;
use App\Eval\QuestionType;
use App\Graph\Ontology;
use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Graph\GraphSchema;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelRole;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Decode one JSON file of the extraction eval set.
 *
 * @return array<int|string, mixed>
 */
function extractionSetFile(string $path): array
{
    return json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
}

it('holds extraction fixture notes with unique UUIDs that are not in the main fixture', function () {
    $ids = array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
    $main = array_column(extractionSetFile(EvalFixtureLoader::DEFAULT_PATH), 'id');

    expect($ids)->not->toBeEmpty()
        ->and(array_unique($ids))->toHaveCount(count($ids))
        ->and(array_intersect($ids, $main))->toBe([]);

    foreach (extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES) as $note) {
        expect(Str::isUuid($note['id']))->toBeTrue()
            ->and($note['author'])->toBe(EvalFixtureLoader::OWNER_KEY)
            ->and(NoteVisibility::tryFrom($note['visibility']))->not->toBeNull()
            ->and(Carbon::parse($note['created_at'])->isPast())->toBeTrue()
            ->and(trim($note['text']))->not->toBe('');
    }
});

it('holds fuzzy recall, temporal and path questions that expect extraction fixture notes and ontology facts', function () {
    $questions = extractionSetFile(EvalFixtureLoader::EXTRACTION_QUESTIONS);
    $noteIds = array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
    $mainQuestionIds = array_column(extractionSetFile('evals/questions.json'), 'id');
    $ontology = app(Ontology::class);

    expect(array_values(array_unique(array_column($questions, 'type'))))->toEqualCanonicalizing([QuestionType::FuzzyRecall->value, QuestionType::Temporal->value, QuestionType::Path->value])
        ->and(array_intersect(array_column($questions, 'id'), $mainQuestionIds))->toBe([]);

    foreach ($questions as $question) {
        expect(trim($question['question']))->not->toBe('')
            ->and(trim($question['expected_answer']))->not->toBe('')
            ->and($question['expected_note_ids'])->not->toBeEmpty()
            ->and(array_diff($question['expected_note_ids'], $noteIds))->toBe([])
            ->and($question['expected_facts'])->not->toBeEmpty();

        foreach ($question['expected_facts'] as $fact) {
            $ontology->assertRelationship($fact['type'], $fact['subject']['label'], $fact['object']['label']);
        }
    }
});

it('scripts one valid reply for every extraction fixture note', function () {
    $replies = extractionSetFile('tests/Fixtures/eval/extraction-responses.json');

    expect(array_keys($replies))->toEqualCanonicalizing(array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id'));
});

/**
 * Script the fake extraction client with one reply per extraction fixture note, in file order; the owner is linked to their person first and an id written as "@Name" becomes the id of the node of that name in the realm, or null when there is none.
 */
function scriptExtractionReplies(): void
{
    test()->loader->linkOwner(test()->owner, test()->realm);

    $replies = extractionSetFile('tests/Fixtures/eval/extraction-responses.json');
    $ids = array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
    $nodeIds = [];

    foreach (test()->graph()->run('MATCH (n {realm_id: $realm}) WHERE n.name IS NOT NULL RETURN n.name AS name, n.id AS id', ['realm' => test()->realm->id]) as $row) {
        $nodeIds['@'.$row->get('name')] = $row->get('id');
    }

    $encode = function (array $reply) use ($nodeIds): string {
        foreach ($reply['nodes'] as &$node) {
            if (is_string($node['id'] ?? null) && str_starts_with($node['id'], '@')) {
                $node['id'] = $nodeIds[$node['id']] ?? null;
            }
        }

        return json_encode($reply);
    };

    test()->fakeModels()->replyWith(...array_map(fn (string $id): string => $encode($replies[$id]), $ids));
}

describe('extracting the fixture notes', function () {
    beforeEach(function () {
        app(GraphSchema::class)->apply();
        $this->owner = User::factory()->globalAdmin()->create();
        $this->loader = app(EvalFixtureLoader::class);
        $this->realm = $this->loader->load($this->owner);
    });

    it('writes the facts of every approved proposal into the Eval realm only', function () {
        $other = Realm::factory()->create();
        scriptExtractionReplies();

        $this->loader->extract($this->owner, $this->realm);

        $facts = [];
        foreach ($this->graph()->run('MATCH (a {realm_id: $realm})-[r]->(b {realm_id: $realm}) WHERE NOT type(r) = "MENTIONED_IN" RETURN coalesce(a.name, a.title) AS a, type(r) AS type, coalesce(b.name, b.title) AS b, r.valid_from AS valid_from, r.status AS status, r.origin AS origin', ['realm' => $this->realm->id]) as $row) {
            $facts[] = [$row->get('a'), $row->get('type'), $row->get('b')];
        }

        foreach (extractionSetFile(EvalFixtureLoader::EXTRACTION_QUESTIONS) as $question) {
            foreach ($question['expected_facts'] as $fact) {
                expect($facts)->toContain([$fact['subject']['name'], $fact['type'], $fact['object']['name']]);
            }
        }

        $row = $this->graph()->run('MATCH ()-[r:WORKS_AT]->() RETURN toString(r.valid_from) AS valid_from, r.status AS status, r.origin AS origin, r.source_note_id AS note')->first();
        expect(substr((string) $row->get('valid_from'), 0, 10))->toBe('2021-09-01')
            ->and($row->get('status'))->toBe('approved')
            ->and($row->get('origin'))->toBe('user')
            ->and($row->get('note'))->toBe('0e7a1000-0000-4000-8000-000000000103')
            ->and(evalGraphCounts($other->id))->toBe(['nodes' => 0, 'edges' => 0]);
    });

    it('approves every proposal and marks each extraction reviewed', function () {
        scriptExtractionReplies();

        $this->loader->extract($this->owner, $this->realm);

        expect(Extraction::count())->toBe(count(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES)))
            ->and(Extraction::where('status', ExtractionStatus::Reviewed->value)->count())->toBe(count(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES)))
            ->and(ExtractionItem::where('status', '!=', ExtractionItemStatus::Approved->value)->count())->toBe(0);
    });

    it('extracts nothing twice', function () {
        scriptExtractionReplies();
        $this->loader->extract($this->owner, $this->realm);
        $before = evalGraphCounts($this->realm->id);

        $this->loader->extract($this->owner, $this->realm);

        expect(Extraction::count())->toBe(count(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES)))
            ->and(evalGraphCounts($this->realm->id))->toBe($before)
            ->and($this->fakeModels()->chatRequests())->toHaveCount(count(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES)));
    });

    it('stops before touching anything when no extraction model is configured', function () {
        ModelRoleDefault::where('role', ModelRole::Extraction)->delete();

        expect(fn () => $this->loader->extract($this->owner, $this->realm))->toThrow(ModelNotConfigured::class)
            ->and(Extraction::count())->toBe(0)
            ->and(Note::where('realm_id', $this->realm->id)->count())->toBe(count(extractionSetFile(EvalFixtureLoader::DEFAULT_PATH)));
    });

    it('refuses an owner who is not a global admin', function () {
        expect(fn () => $this->loader->extract(User::factory()->create(), $this->realm))->toThrow(AuthorizationException::class)
            ->and(Extraction::count())->toBe(0);
    });

    it('fails with the reason when a fixture note cannot be extracted', function () {
        $this->fakeModels()->replyWith('not json', 'still not json');

        expect(fn () => $this->loader->extract($this->owner, $this->realm))->toThrow(RuntimeException::class)
            ->and($this->graph()->run('MATCH ()-[r {realm_id: $realm}]->() WHERE NOT type(r) = "MENTIONED_IN" RETURN count(r) AS total', ['realm' => $this->realm->id])->first()->get('total'))->toBe(0);
    });

    it('extracts a note again on the next run when its earlier extraction failed', function () {
        $this->fakeModels()->replyWith('not json', 'still not json');
        expect(fn () => $this->loader->extract($this->owner, $this->realm))->toThrow(RuntimeException::class);

        scriptExtractionReplies();
        $this->loader->extract($this->owner, $this->realm);

        expect(Extraction::where('status', ExtractionStatus::Reviewed->value)->count())->toBe(count(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES)))
            ->and(Extraction::where('status', ExtractionStatus::Failed->value)->count())->toBe(0);
    });

    it('keeps load() accepting a realm that already holds the extraction notes', function () {
        scriptExtractionReplies();
        $this->loader->extract($this->owner, $this->realm);

        expect($this->loader->load($this->owner)->id)->toBe($this->realm->id);
    });
});
