<?php

namespace App\Graph;

use App\Notes\NoteVisibility;
use DateTimeInterface;

/**
 * A reviewed SAME_AS edge from a node of a link's first realm to the node of its second realm that describes the same thing, on behalf of a recorded amendment.
 */
final readonly class SameAsLink
{
    /**
     * @param int $realmId the link's first realm, where the edge starts and whose id it carries as `realm_id`
     * @param int $linkedRealmId the link's second realm, where the edge ends, carried as `linked_realm_id`
     * @param int $realmLinkId the realm link the edge belongs to
     * @param string $fromId the node in the first realm
     * @param string $toId the node in the second realm
     * @param int $authorId the global admin who approved the edge
     * @param DateTimeInterface $validFrom when the edge starts to hold
     * @param int $amendmentId the amendment that approved the edge
     * @param bool $replay a rebuild replaying the amendment: a missing node is skipped and the link need no longer be active
     */
    public function __construct(
        public int $realmId,
        public int $linkedRealmId,
        public int $realmLinkId,
        public string $fromId,
        public string $toId,
        public int $authorId,
        public DateTimeInterface $validFrom,
        public int $amendmentId,
        public bool $replay = false,
    ) {
    }

    /**
     * The provenance the edge carries: the realm link as source, the approving admin as author, shared.
     */
    public function provenance(): Provenance
    {
        return new Provenance(authorId: $this->authorId, visibility: NoteVisibility::Shared, validFrom: $this->validFrom, realmLinkId: $this->realmLinkId);
    }
}
