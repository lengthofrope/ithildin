<?php

namespace App\RealmLinks;

use App\Models\RealmLink;

/**
 * Tells the graph write path whether a realm link joins two realms, so it can allow a SAME_AS edge between them.
 */
class ActiveRealmLinks
{
    /**
     * Whether the link joins the first realm to the second in id order, and, when asked, is still active.
     */
    public function joins(int $realmLinkId, int $realmId, int $linkedRealmId, bool $activeOnly = true): bool
    {
        return RealmLink::query()
            ->whereKey($realmLinkId)
            ->where('realm_a_id', $realmId)
            ->where('realm_b_id', $linkedRealmId)
            ->when($activeOnly, fn ($query) => $query->whereNull('unlinked_at'))
            ->exists();
    }
}
