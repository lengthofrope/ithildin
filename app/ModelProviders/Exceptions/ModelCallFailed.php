<?php

namespace App\ModelProviders\Exceptions;

use RuntimeException;

/**
 * A call to a model did not produce a usable result, for example because the provider could not be reached.
 */
class ModelCallFailed extends RuntimeException
{
}
