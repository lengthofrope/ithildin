<?php

namespace App\Enrichment;

/**
 * Tells an admin, per enrichment source, exactly what leaves this machine: the host, the request shapes, the user agent and the key header.
 */
class WhatGoesOut
{
    /**
     * Create the notice on top of the enrichment settings.
     */
    public function __construct(private readonly EnrichmentSettings $settings)
    {
    }

    /**
     * The notice for the source: "Nothing: switched off." when no request may be sent.
     */
    public function forSource(EnrichmentSource $source): string
    {
        if (! $this->settings->isActive($source)) {
            return 'Nothing: switched off.';
        }

        $sentences = [
            'Requests to '.$source->host().': '.implode(', ', $this->requestShapes($source)).'.',
            'User agent: '.$this->settings->userAgent().'.',
        ];

        if ($source->needsKey()) {
            $sentences[] = "Your {$source->label()} key goes in the Authorization header.";
        }

        $sentences[] = 'Never note text, names of people or other facts.';

        return implode(' ', $sentences);
    }

    /**
     * The requests the source receives, with placeholders for the external id.
     *
     * @return list<string>
     */
    private function requestShapes(EnrichmentSource $source): array
    {
        return match ($source) {
            EnrichmentSource::Discogs => [
                'GET api.discogs.com/releases/{Discogs release id}',
            ],
            EnrichmentSource::Tmdb => [
                'GET api.themoviedb.org/3/movie/{TMDB film id}?append_to_response=credits',
                'GET api.themoviedb.org/3/tv/{TMDB series id}?append_to_response=credits',
            ],
            EnrichmentSource::MusicBrainz => [
                'GET musicbrainz.org/ws/2/recording/{MusicBrainz recording id}?inc=artist-credits+releases+genres&fmt=json',
                'GET musicbrainz.org/ws/2/release/{MusicBrainz release id}?inc=artist-credits+labels+genres&fmt=json',
                'GET musicbrainz.org/ws/2/release/{MusicBrainz release id}?inc=labels&fmt=json',
                'GET musicbrainz.org/ws/2/artist/{MusicBrainz artist id}?inc=genres&fmt=json',
            ],
        };
    }
}
