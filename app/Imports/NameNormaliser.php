<?php

namespace App\Imports;

use Normalizer;

/**
 * Reduces a name to the form entities are matched by: lowercase, trimmed, whitespace collapsed, diacritics stripped.
 */
class NameNormaliser
{
    private const TRANSLITERATIONS = ['ð' => 'd', 'þ' => 'th', 'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss', 'ł' => 'l', 'đ' => 'd', 'ı' => 'i'];

    /**
     * Return the normalised form of the name.
     */
    public function normalise(string $name): string
    {
        $lower = mb_strtolower(trim($name));
        $decomposed = Normalizer::normalize($lower, Normalizer::FORM_D);
        $stripped = preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $lower : $decomposed);

        return preg_replace('/\s+/u', ' ', strtr($stripped, self::TRANSLITERATIONS));
    }
}
