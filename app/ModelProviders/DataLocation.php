<?php

namespace App\ModelProviders;

/**
 * Where the data sent to a provider ends up.
 */
enum DataLocation: string
{
    case Local = 'local';
    case Eu = 'eu';
    case Us = 'us';
}
