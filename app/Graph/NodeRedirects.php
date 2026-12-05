<?php

namespace App\Graph;

use App\Models\NodeRedirect;

/**
 * Reads where merged nodes of a realm live on: a removed node id resolves to its survivor, through every later merge of that survivor.
 */
class NodeRedirects
{
    private const MAX_HOPS = 50;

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
        $resolved = [];
        $current = array_combine($ids, $ids);

        for ($hop = 0; $current !== []; $hop++) {
            if ($hop === self::MAX_HOPS) {
                throw new GraphWriteRefused('The node redirects of realm '.$realmId.' form a loop.');
            }

            $next = NodeRedirect::query()->where('realm_id', $realmId)->whereIn('from_id', array_values(array_unique($current)))->pluck('to_id', 'from_id')->all();
            $moved = [];

            foreach ($current as $original => $id) {
                if (isset($next[$id])) {
                    $resolved[$original] = $next[$id];
                    $moved[$original] = $next[$id];
                }
            }

            $current = $moved;
        }

        return $resolved;
    }
}
