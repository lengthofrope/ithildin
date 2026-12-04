<?php

namespace App\Eval;

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\RealmManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Loads the eval fixture notes into the realm "Eval", creating the realm when it is missing and inserting only notes that are not there yet.
 */
class EvalFixtureLoader
{
    public const REALM_NAME = 'Eval';

    public const DEFAULT_PATH = 'evals/fixtures/notes.json';

    /**
     * @param RealmManager $realms creates the realm with the owner as realm admin
     */
    public function __construct(private readonly RealmManager $realms)
    {
    }

    /**
     * Ensure the realm "Eval" holds every fixture note, written by the owner, and return the realm.
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException when the owner is not a global admin
     * @throws \JsonException when the fixture file is not valid JSON
     */
    public function load(User $owner, string $path = self::DEFAULT_PATH): Realm
    {
        $fixtures = json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($owner, $fixtures): Realm {
            $realm = Realm::where('name', self::REALM_NAME)->first()
                ?? $this->realms->create($owner, self::REALM_NAME);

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
}
