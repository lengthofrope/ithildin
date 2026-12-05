<?php

use App\Extraction\ExtractionStatus;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create();
    $this->user = ReviewScreens::member($this->realm);
});

it('links Review in the navigation with the number of open extractions as a badge', function () {
    ReviewScreens::extraction($this->user, $this->realm);
    ReviewScreens::extraction($this->user, $this->realm);
    ReviewScreens::extraction($this->user, $this->realm, ExtractionStatus::Reviewed);

    $page = $this->actingAs($this->user)->get('/account/data')->assertOk();

    $page->assertSee('href="'.route('review.index').'"', false);
    $page->assertSee('<span class="shell__badge" aria-label="2 open">2</span>', false);
});

it('shows no badge when nothing is open', function () {
    $this->actingAs($this->user)->get('/account/data')->assertOk()->assertDontSee('shell__badge');
});

it('does not count extractions the user may not review', function () {
    ReviewScreens::extraction(ReviewScreens::member($this->realm), $this->realm);

    $this->actingAs($this->user)->get('/account/data')->assertDontSee('shell__badge');
});
