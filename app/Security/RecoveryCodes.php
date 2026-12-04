<?php

namespace App\Security;

use App\Models\RecoveryCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Generates a user's single-use recovery codes, of which only hashes are stored, and accepts each of them once
 * as the second step.
 */
class RecoveryCodes
{
    public const int COUNT = 10;

    /**
     * Characters a code is made of: lower case letters and digits without the easily confused 0, o, 1, l and i.
     */
    private const string ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const int LENGTH = 10;

    /**
     * Replace all of the user's recovery codes with new ones.
     *
     * @return list<string> the new codes in plain text, to show to the user once; they are not stored
     */
    public function generate(User $user): array
    {
        $codes = [];

        while (count($codes) < self::COUNT) {
            $codes[$this->randomCode()] = true;
        }

        $codes = array_keys($codes);

        DB::transaction(function () use ($user, $codes) {
            RecoveryCode::query()->where('user_id', $user->getKey())->delete();

            foreach ($codes as $code) {
                RecoveryCode::query()->create(['user_id' => $user->getKey(), 'code_hash' => Hash::make($code)]);
            }
        });

        return array_map(fn (string $code) => substr($code, 0, 5).'-'.substr($code, 5), $codes);
    }

    /**
     * Accept one of the user's unused recovery codes as the second step and delete it, so it works only once;
     * letter case, whitespace and hyphens in the typed code are ignored.
     *
     * @return bool whether the code matched an unused code of the user and this call used it up
     */
    public function use(User $user, string $code): bool
    {
        $code = $this->normalise($code);

        if (strlen($code) !== self::LENGTH) {
            return false;
        }

        $match = RecoveryCode::query()
            ->where('user_id', $user->getKey())
            ->get()
            ->first(fn (RecoveryCode $recoveryCode) => Hash::check($code, $recoveryCode->code_hash));

        return $match !== null && RecoveryCode::query()->whereKey($match->getKey())->delete() === 1;
    }

    /**
     * Return how many unused recovery codes the user has left.
     */
    public function remaining(User $user): int
    {
        return RecoveryCode::query()->where('user_id', $user->getKey())->count();
    }

    /**
     * Reduce a typed code to the form that was hashed: lower case without whitespace or hyphens.
     */
    private function normalise(string $code): string
    {
        return strtolower((string) preg_replace('/[\s-]+/', '', $code));
    }

    /**
     * Build one random code of LENGTH characters from ALPHABET.
     */
    private function randomCode(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
