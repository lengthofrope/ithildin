<?php

namespace App\Graph;

use DateTimeInterface;

/**
 * Closing every open SAME_AS edge of a realm link at a moment, on behalf of the amendment that unlinked the realms.
 */
final readonly class SameAsClosure
{
    /**
     * @param int $realmId the link's first realm, which the edges carry as `realm_id`
     * @param int $realmLinkId the realm link whose edges to close
     * @param DateTimeInterface $validTo when the edges stop holding
     * @param int $amendmentId the amendment that unlinked the realms
     */
    public function __construct(
        public int $realmId,
        public int $realmLinkId,
        public DateTimeInterface $validTo,
        public int $amendmentId,
    ) {
    }
}
