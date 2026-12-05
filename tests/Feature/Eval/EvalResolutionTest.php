<?php

use App\Eval\EvalFixtureLoader;
use App\Eval\EvalGraphFixtures;
use App\Eval\QuestionType;
use App\Graph\GraphSchema;
use App\Models\ExtractionItem;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Decode one JSON file of the eval set.
 *
 * @return array<int|string, mixed>
 */
function resolutionSetFile(string $path): array
{
    return json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
}

describe('the resolution fixtures', function () {
    it('adds notes that say "dad", "my sister" and "I used to live in"', function () {
        $text = implode("\n", array_column(resolutionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'text'));

        expect($text)->toContain('Dad')->toContain('my sister')->toContain('I used to live in');
    });

    it('adds a father to the graph fixtures through a PARENT_OF relation', function () {
        $facts = resolutionSetFile(EvalGraphFixtures::DIRECTORY.'/facts.json');
        $relations = array_map(fn (array $fact): array => [$fact['subject']['name'], $fact['type'], $fact['object']['name']], $facts['relations']);

        expect(array_column($facts['people'], 'name'))->toContain('Jan')
            ->and($relations)->toContain(['Jan', 'PARENT_OF', 'Me']);
    });

    it('adds Path and Temporal questions that expect the new notes', function () {
        $questions = resolutionSetFile(EvalFixtureLoader::EXTRACTION_QUESTIONS);
        $noteIds = array_column(resolutionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
        $resolution = array_filter($questions, fn (array $question): bool => in_array($question['type'], [QuestionType::Path->value, QuestionType::Temporal->value], true) && Str::startsWith($question['id'], 'x') && (int) substr($question['id'], 1) >= 5);

        expect(array_column($resolution, 'type'))->toContain(QuestionType::Path->value, QuestionType::Temporal->value);

        foreach ($resolution as $question) {
            expect(array_diff($question['expected_note_ids'], $noteIds))->toBe([]);
        }
    });
});

describe('extracting with resolution', function () {
    beforeEach(function () {
        Storage::fake('local');
        app(GraphSchema::class)->apply();
        $this->owner = User::factory()->globalAdmin()->create();
        $this->loader = app(EvalFixtureLoader::class);
        $this->realm = $this->loader->load($this->owner);
        $this->loader->loadGraph($this->owner, $this->realm);
    });

    /**
     * The ids of the nodes of the realm with the name.
     *
     * @return list<string>
     */
    function resolutionNodeIds(string $name): array
    {
        $ids = [];

        foreach (test()->graph()->run('MATCH (n {realm_id: $realm}) WHERE n.name = $name RETURN n.id AS id', ['realm' => test()->realm->id, 'name' => $name]) as $row) {
            $ids[] = $row->get('id');
        }

        return $ids;
    }

    it('links the owner to the existing "Me" instead of adding a second one', function () {
        $this->loader->linkOwner($this->owner, $this->realm);

        $membership = RealmMembership::where('realm_id', $this->realm->id)->where('user_id', $this->owner->id)->sole();

        expect(resolutionNodeIds('Me'))->toHaveCount(1)
            ->and($membership->person_node_id)->toBe(resolutionNodeIds('Me')[0]);
    });

    it('offers the father, the sister and the author as candidates and adds no duplicates', function () {
        scriptExtractionReplies();

        $this->loader->extract($this->owner, $this->realm);

        foreach (['Jan', 'Ilse', 'Me', 'Bonobo', 'Jazz'] as $name) {
            expect(resolutionNodeIds($name))->toHaveCount(1, "{$name} was duplicated");
        }

        $requests = json_encode($this->fakeModels()->chatRequests());
        expect($requests)->toContain(resolutionNodeIds('Jan')[0])->toContain(resolutionNodeIds('Ilse')[0]);
        expect(ExtractionItem::where('duplicate_of_existing', true)->count())->toBe(0);
    });

    it('closes the earlier home when a later note moves the owner', function () {
        scriptExtractionReplies();

        $this->loader->extract($this->owner, $this->realm);

        $homes = [];
        foreach ($this->graph()->run('MATCH (:Person {name: "Me", realm_id: $realm})-[r:LIVES_IN]->(p:Place) RETURN p.name AS place, toString(r.valid_from) AS valid_from, toString(r.valid_to) AS valid_to', ['realm' => $this->realm->id]) as $row) {
            $homes[$row->get('place')] = [substr((string) $row->get('valid_from'), 0, 7), $row->get('valid_to') === null ? null : substr((string) $row->get('valid_to'), 0, 7)];
        }

        expect($homes)->toEqualCanonicalizing(['Utrecht' => ['2019-08', '2021-01'], 'Antwerp' => ['2021-01', '2023-06'], 'Ghent' => ['2023-06', null]]);
    });
});
