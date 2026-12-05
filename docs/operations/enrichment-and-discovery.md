# Enrichment

Enrichment adds what Discogs, TMDB and MusicBrainz know about a work or artist that already carries an external id (`discogs:249504`, `tmdb:movie/550`, `musicbrainz:{MBID}`): labels, artists, directors, main cast and genres, one hop deep. Only the external id leaves the machine; never note text, names of people or other facts. Enrichment is the only outbound traffic besides opted-in model providers and is **off by default**, globally and per source.

## Keys, contact and switches

Everything is set by a global admin on **Admin > Model providers** (the Defaults tab, Enrichment panel):

- **Global switch.** While it is off, nothing is queued and a job that was already queued marks its enrichment `skipped` (`inactive`) without sending anything.
- **Per source** a checkbox. A source can only be switched on when it is usable:
  - **Discogs** needs a personal access token (Discogs > Settings > Developers).
  - **TMDB** needs an API read access token (TMDB > Settings > API).
  - **MusicBrainz** needs no key, but asks for a contact in the user agent: set `ENRICHMENT_CONTACT` in `.env` (an e-mail address or URL), then `make restart`. Removing it later switches MusicBrainz off in effect.
- **Keys** are stored encrypted and never shown again ("Key saved, ends in ••••abcd"); a blank key field keeps the stored key, the remove-key checkbox deletes it. A source whose key was removed is skipped like a switched-off source.
- **What goes out** shows per source the host, the request shapes, the user agent (`Ithildin/0.1 ( contact )`) and whether a key header is sent. Every request appears under the recent calls on the same screen, with source, operation, duration and failure.

Rate limits are kept locally per source (`ithildin.enrichment.rate`: Discogs 55 per 60 s, TMDB 40 per 10 s, MusicBrainz 1 per s) and answers are cached for `ithildin.enrichment.cache_days` (30) days, shared across realms.

## When enrichment runs

Every reviewed write to the graph (an approved extraction item, a written import batch, a manual entry) announces the nodes it touched. For each `Work` or `Artist` among them that enrichment did not create, one enrichment is queued per active source whose id the node carries and whose lookup the source supports (Discogs and TMDB enrich works only; MusicBrainz works and artists). An entity merged away is queued under its survivor. A later write that adds another external id queues that source only; writing the same entity again queues nothing. Entities added by enrichment are never enriched themselves.

## The worker

The `queue` service listens on `default,enrichment`; each enrichment runs as an `EnrichEntity` job on the `enrichment` queue:

- A timeout, an unreachable source, a 5xx or a 429 is retried after `ithildin.enrichment.backoff` (30, 120 and 600 seconds; a 429 waits its `Retry-After` instead). After the fourth attempt the enrichment is `failed` with the reason and the graph is unchanged.
- An unknown id (404) gives `not_found`; a refused key (401, 403), a malformed id or an unusable answer gives `failed`; neither is retried.
- A spent local rate budget puts the job back until the budget allows a request; that wait does not count as an attempt.
- A job for an enrichment that another job is already running, or that is finished, exits without a request.

After changing the worker command, run `make rebuild` (or `make restart` when only `.env` changed).

## Queueing a realm by hand

```sh
make enrich REALM=3
make enrich REALM=3 RETRY=1
```

`ithildin:enrich {realm}` (`make enrich`) queues every eligible entity of the realm that has no enrichment for that source and id yet, for example after switching enrichment on for an existing install or after adding a key. With `--retry` (`RETRY=1`) it also queues the realm's `failed` and `skipped` enrichments again with their attempts reset. It prints how many were queued and re-queued, and fails for an unknown realm or while enrichment is switched off globally.

## Discovery

```sh
make discover
make discover REALM=3
```

`ithildin:discover {--realm=}` (`make discover`) recomputes, per realm, the "you might both like" suggestions and the interest clusters from open, non-withdrawn user edges; enrichment edges never feed them. A realm's suggestions and clusters are replaced in one transaction, so a failure in a realm leaves its old rows untouched, is printed, makes the command exit with a failure and does not stop the other realms. The scheduler runs it for every realm daily at 04:00 (after the backup at 03:00 and the duplicate check at 03:30). Viewers only see suggestions and clusters whose basis edges they may see.
