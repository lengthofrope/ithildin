<?php

namespace App\ModelProviders;

use RuntimeException;

/**
 * Thrown when the tokens-per-second measurement is asked for a model that does not run on the local Ollama driver.
 */
class TokensPerSecondRefused extends RuntimeException
{
}
