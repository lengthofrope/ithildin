<?php

namespace Tests\Fixtures\NoteQueryAudit;

use App\Models\Note;

/**
 * Fixture: reads notes without the permission filter, which the audit must report.
 */
class LeakyReader
{
    /**
     * Every note of the realm, filter bypassed.
     *
     * @return list<string>
     */
    public function ids(int $realmId): array
    {
        return Note::query()->where('realm_id', $realmId)->pluck('id')->all();
    }
}
