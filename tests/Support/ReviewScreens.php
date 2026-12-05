<?php

namespace Tests\Support;

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;

/**
 * Builders for the review screen tests: members, notes with extractions and their items.
 */
class ReviewScreens
{
    /**
     * A member with the role in the realm, made active there.
     */
    public static function member(Realm $realm, RealmRole $role = RealmRole::Contributor): User
    {
        $user = User::factory()->create();
        app(MembershipManager::class)->add($user, $realm, $role);
        app(ActiveRealmSwitcher::class)->switch($user, $realm);

        return $user->refresh();
    }

    /**
     * A note of the author with an extraction in the status.
     */
    public static function extraction(User $author, Realm $realm, ExtractionStatus $status = ExtractionStatus::Proposed, string $text = 'A note', ?string $error = null, NoteVisibility $visibility = NoteVisibility::Shared): Extraction
    {
        $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'text' => $text, 'visibility' => $visibility, 'origin' => NoteOrigin::Capture]);

        return Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => $status, 'error' => $error]);
    }

    /**
     * Add the items of "Bas likes Björk" (two nodes and the edge) to the extraction.
     */
    public static function likes(Extraction $extraction, ?array $match = null): Extraction
    {
        $items = [
            ['kind' => 'node', 'key' => 'me', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Bas']]],
            ['kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk']], 'suggested_match' => $match, 'confidence' => 0.9],
            ['kind' => 'edge', 'key' => 'me-LIKES->bjork', 'proposal' => ['from' => 'me', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => null], 'confidence' => 0.8],
        ];

        foreach ($items as $item) {
            $extraction->items()->create(['realm_id' => $extraction->realm_id, 'status' => ExtractionItemStatus::Proposed, ...$item]);
        }

        return $extraction;
    }
}
