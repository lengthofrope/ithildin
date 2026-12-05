<?php

namespace App\Graph;

/**
 * Every node redirect of one realm in memory: resolves merged node ids to their survivors without asking the database again.
 */
class RealmRedirects
{
    private const MAX_HOPS = 50;

    /**
     * @param int $realmId the realm the redirects belong to
     * @param array<string, string> $targets the survivor each merged id points at directly, keyed by merged id
     */
    public function __construct(
        private readonly int $realmId,
        private readonly array $targets,
    ) {
    }

    /**
     * The survivor of every given id that was merged away, keyed by the given id, following chains of later merges; ids that were never merged are left out.
     *
     * @param list<string> $ids
     * @return array<string, string>
     *
     * @throws GraphWriteRefused when the redirects of the realm form a loop
     */
    public function resolve(array $ids): array
    {
        $resolved = [];

        foreach (array_unique($ids) as $id) {
            $survivor = $id;

            for ($hop = 0; isset($this->targets[$survivor]); $hop++) {
                if ($hop === self::MAX_HOPS) {
                    throw new GraphWriteRefused('The node redirects of realm '.$this->realmId.' form a loop.');
                }

                $survivor = $this->targets[$survivor];
            }

            if ($survivor !== $id) {
                $resolved[$id] = $survivor;
            }
        }

        return $resolved;
    }
}
