<?php

namespace App\Querying;

/**
 * One source an answer cites: a node, an edge (fact) or a note that a tool call returned in that answer.
 */
final readonly class Citation
{
    public const string KIND_NODE = 'node';

    public const string KIND_EDGE = 'edge';

    public const string KIND_NOTE = 'note';

    public const string ENRICHMENT = 'enrichment';

    /**
     * @param string $kind node, edge or note
     * @param string $id the id of the node, edge or note
     * @param string $label what to show for it: the node name, "from TYPE to" for an edge, the excerpt of a note
     * @param string $origin user or enrichment
     * @param string|null $type the ontology label of a node (Person, Artist, ...), null for edges and notes
     * @param string|null $source the external database an enrichment edge came from (Discogs, TMDB, MusicBrainz), null otherwise
     */
    public function __construct(
        public string $kind,
        public string $id,
        public string $label,
        public string $origin,
        public ?string $type = null,
        public ?string $source = null,
    ) {
    }

    /**
     * Whether the cited item was added by enrichment rather than by the user.
     */
    public function fromEnrichment(): bool
    {
        return $this->origin === self::ENRICHMENT;
    }
}
