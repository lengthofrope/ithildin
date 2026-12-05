<?php

use App\Models\Realm;
use App\Models\User;
use App\Querying\AskHistory;
use App\Querying\Citation;
use App\Querying\QueryAnswer;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $this->member->refresh();
});

/**
 * Put one answer with the given citations in the session history of the realm.
 *
 * @param array<int, Citation> $citations
 */
function askAnswerWith(array $citations): void
{
    app(AskHistory::class)->record(test()->realm, 'Who released Dummy?', new QueryAnswer('Go Beat released it.', $citations, QueryAnswer::MODE_AGENT, null, []));
}

it('names the source next to the enrichment mark of an enrichment citation', function (string $source) {
    $this->actingAs($this->member);
    askAnswerWith([new Citation(Citation::KIND_EDGE, 'e-1', 'from RELEASED to', Citation::ENRICHMENT, source: $source)]);

    $this->get('/ask')->assertOk()->assertSeeText('Added by enrichment')->assertSeeText('from '.$source);
})->with(['Discogs', 'TMDB', 'MusicBrainz']);

it('shows no source for a citation the user made', function () {
    $this->actingAs($this->member);
    askAnswerWith([new Citation(Citation::KIND_NODE, 'p-1', 'Anna', 'user', 'Person')]);

    $this->get('/ask')->assertOk()->assertDontSeeText('Added by enrichment')->assertDontSeeText('from Discogs');
});
