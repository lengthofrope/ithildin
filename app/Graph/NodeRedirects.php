<?php

namespace App\Graph;

use App\Models\NodeRedirect;

/**
 * Reads where merged nodes of a realm live on: a removed node id resolves to its survivor, through every later merge of that survivor.
 */
class NodeRedirects
{
    /**
     * Every redirect of the realm, read in one query.
     */
    public function of(int $realmId): RealmRedirects
    {
        return new RealmRedirects($realmId, NodeRedirect::query()->where('realm_id', $realmId)->pluck('to_id', 'from_id')->all());
    }

    /**
     * The survivor of every given id that was merged away, keyed by the given id; ids that were never merged are left out.
     *
     * @param list<string> $ids
     * @return array<string, string>
     *
     * @throws GraphWriteRefused when the redirects of the realm form a loop
     */
    public function resolve(int $realmId, array $ids): array
    {
        return $this->of($realmId)->resolve($ids);
    }
}
