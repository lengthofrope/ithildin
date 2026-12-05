<?php

namespace App\RealmLinks;

use RuntimeException;

/**
 * Thrown when a realm link, unlink or SAME_AS decision breaks a rule: a realm linked to itself, a pair already linked, a link that is no longer active or a proposal already decided.
 */
class RealmLinkRefused extends RuntimeException
{
}
