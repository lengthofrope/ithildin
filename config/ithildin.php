<?php

return [

    'global_tables' => [
        'users',
        'realms',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
        'recovery_codes',
        'webauthn_credentials',
        'trusted_devices',
        'model_providers',
        'provider_models',
        'model_role_defaults',
        'provider_checks',
        'realm_links',
        'same_as_proposals',
        'enrichment_settings',
        'enrichment_sources',
    ],

    'login_lockout_seconds' => 300,

    'backups' => [
        'disk' => 'backups',
        'key' => env('BACKUP_KEY'),
        'retention_days' => max(1, (int) (env('BACKUP_RETENTION_DAYS') ?: 14)),
    ],

    'neo4j' => [
        'uri' => env('NEO4J_URI', 'bolt://neo4j:7687'),
        'username' => env('NEO4J_USERNAME', 'neo4j'),
        'password' => env('NEO4J_PASSWORD'),
        'timeout' => (float) env('NEO4J_TIMEOUT', 3),
    ],

    'chunking' => [
        'size' => 1500,
        'overlap' => 200,
    ],

    'ollama' => [
        'base_url' => env('OLLAMA_BASE_URL', 'http://ollama:11434'),
        'timeout' => (int) env('OLLAMA_TIMEOUT', 120),
        'embedding_model' => env('OLLAMA_EMBEDDING_MODEL', 'nomic-embed-text'),
        'embedding_dimensions' => (int) env('OLLAMA_EMBEDDING_DIMENSIONS', 768),
        'document_prefix' => 'search_document: ',
        'query_prefix' => 'search_query: ',
        'chat_model' => env('OLLAMA_CHAT_MODEL', 'qwen3:4b'),
        'chat_context_size' => (int) env('OLLAMA_CHAT_CONTEXT_SIZE', 8192),
    ],

    'extraction' => [
        'timeout' => 2 * (int) env('OLLAMA_TIMEOUT', 120) + 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Word import
    |--------------------------------------------------------------------------
    |
    | Chunks longer than max_chars are split on paragraph, then sentence
    | boundaries. Changing max_chars re-chunks documents, so the row hashes of
    | an already imported document no longer match: importing it again adds
    | new notes. Undo the old batch first.
    |
    */

    'word_import' => [
        'max_chars' => (int) env('WORD_IMPORT_MAX_CHARS', 2000),
    ],

    'retrieval' => [
        'top_k' => 5,
        'min_similarity' => 0.5,
        'fallback_context_size' => 8192,
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity resolution
    |--------------------------------------------------------------------------
    |
    | Relational terms in a note resolve through the family edges of the
    | author's linked person. Direction "in" follows an edge that ends at that
    | person ("dad": the parent points at the author), "out" one that starts
    | there and "both" either way. A term counts after "my"; with "bare" it
    | also counts on its own ("dad"), unless a possessive, a determiner or a
    | word ending in 's comes right before it ("his dad", "Lisa's dad").
    |
    */

    'resolution' => [
        'relations' => [
            'sister' => ['type' => 'SIBLING_OF', 'direction' => 'both'],
            'brother' => ['type' => 'SIBLING_OF', 'direction' => 'both'],
            'sibling' => ['type' => 'SIBLING_OF', 'direction' => 'both'],
            'dad' => ['type' => 'PARENT_OF', 'direction' => 'in', 'bare' => true],
            'mum' => ['type' => 'PARENT_OF', 'direction' => 'in', 'bare' => true],
            'father' => ['type' => 'PARENT_OF', 'direction' => 'in'],
            'mother' => ['type' => 'PARENT_OF', 'direction' => 'in'],
            'parent' => ['type' => 'PARENT_OF', 'direction' => 'in'],
            'son' => ['type' => 'PARENT_OF', 'direction' => 'out'],
            'daughter' => ['type' => 'PARENT_OF', 'direction' => 'out'],
            'child' => ['type' => 'PARENT_OF', 'direction' => 'out'],
            'kid' => ['type' => 'PARENT_OF', 'direction' => 'out'],
            'partner' => ['type' => 'PARTNER_OF', 'direction' => 'both'],
            'wife' => ['type' => 'PARTNER_OF', 'direction' => 'both'],
            'husband' => ['type' => 'PARTNER_OF', 'direction' => 'both'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Duplicate check
    |--------------------------------------------------------------------------
    |
    | The daily duplicate check lists relationship types with fewer valid
    | edges than the threshold in a realm, as hints at typos or near synonyms.
    |
    */

    'duplicates' => [
        'rare_type_threshold' => (int) env('DUPLICATES_RARE_TYPE_THRESHOLD', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Model providers
    |--------------------------------------------------------------------------
    |
    | Request timeout in seconds for the drivers of external providers
    | (openai_compatible, anthropic). Local Ollama keeps ollama.timeout.
    |
    */

    'providers' => [
        'timeout' => (int) env('MODEL_PROVIDER_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent
    |--------------------------------------------------------------------------
    |
    | The agent loop stops after max_steps tool steps without an answer and
    | lets the fixed pipeline answer. history_turns is how many earlier Ask
    | turns of the session go along with a question; a tool result longer
    | than max_tool_result_chars is cut with a truncation note.
    |
    */

    'agent' => [
        'max_steps' => 6,
        'history_turns' => 10,
        'max_tool_result_chars' => 6000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Enrichment
    |--------------------------------------------------------------------------
    |
    | Outbound lookups by external id at Discogs, TMDB and MusicBrainz. The
    | contact (an e-mail address or URL) is appended to the user agent and
    | leaves the machine with every request; MusicBrainz cannot be enabled
    | without it. timeout is in seconds, cached responses live cache_days,
    | max_cast caps the cast taken from TMDB and max_related the related
    | entities of one lookup. backoff lists the seconds between retries of a
    | failed lookup. rate is the local budget per source: attempts per
    | seconds, kept below each API's published limit (Discogs 60 per minute
    | with a token, TMDB around 50 per second, MusicBrainz 1 per second).
    |
    */

    'enrichment' => [
        'user_agent' => 'Ithildin/0.1',
        'contact' => env('ENRICHMENT_CONTACT'),
        'timeout' => 10,
        'cache_days' => 30,
        'max_cast' => 5,
        'max_related' => 25,
        'backoff' => [30, 120, 600],
        'rate' => [
            'discogs' => ['attempts' => 55, 'seconds' => 60],
            'tmdb' => ['attempts' => 40, 'seconds' => 10],
            'musicbrainz' => ['attempts' => 1, 'seconds' => 1],
        ],
    ],

];
