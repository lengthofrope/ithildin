<?php

namespace App\ModelProviders;

/**
 * What a text is embedded for, which decides the prefix an embedding model expects.
 */
enum EmbeddingPurpose
{
    case Document;
    case Query;
}
