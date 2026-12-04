<?php

use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/**
 * Return the code an authenticator app shows for the secret, the given number of time steps from now.
 */
function totpCode(string $secret, int $stepsFromNow = 0): string
{
    $google2fa = new Google2FA();

    return $google2fa->oathTotp($secret, $google2fa->getTimestamp() + $stepsFromNow);
}
