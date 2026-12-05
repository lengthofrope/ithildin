<?php

namespace App\Enrichment;

/**
 * An external database that enrichment can look entities up in by their external id.
 */
enum EnrichmentSource: string
{
    case Discogs = 'discogs';
    case Tmdb = 'tmdb';
    case MusicBrainz = 'musicbrainz';

    /**
     * The name of the source as shown to people.
     */
    public function label(): string
    {
        return match ($this) {
            self::Discogs => 'Discogs',
            self::Tmdb => 'TMDB',
            self::MusicBrainz => 'MusicBrainz',
        };
    }

    /**
     * Whether the source only answers with a key: a Discogs personal access token or a TMDB read access token.
     */
    public function needsKey(): bool
    {
        return $this !== self::MusicBrainz;
    }

    /**
     * Whether the source requires a contact in the user agent.
     */
    public function needsContact(): bool
    {
        return $this === self::MusicBrainz;
    }

    /**
     * The host every request to the source goes to.
     */
    public function host(): string
    {
        return match ($this) {
            self::Discogs => 'api.discogs.com',
            self::Tmdb => 'api.themoviedb.org',
            self::MusicBrainz => 'musicbrainz.org',
        };
    }

    /**
     * The pattern every external id of the source matches in full: digits for Discogs and TMDB, a UUID for MusicBrainz.
     */
    public function idPattern(): string
    {
        return match ($this) {
            self::Discogs, self::Tmdb => '/\A[0-9]+\z/',
            self::MusicBrainz => '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
        };
    }

    /**
     * What the source adds to the graph, for the settings panel.
     */
    public function description(): string
    {
        return match ($this) {
            self::Discogs => 'Releases with a Discogs id get their label (RELEASED), artists (MADE) and genres and styles (HAS_GENRE).',
            self::Tmdb => 'Films and series with a TMDB id get their director or creators (MADE), main cast (APPEARS_IN) and genres (HAS_GENRE).',
            self::MusicBrainz => 'Recordings and releases with a MusicBrainz id get their artists (MADE), label (RELEASED) and genres (HAS_GENRE); artists get their genres (HAS_GENRE).',
        };
    }
}
