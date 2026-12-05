<?php

namespace App\Console\Commands;

use App\Graph\DuplicateCheck;
use App\Models\Realm;
use Illuminate\Console\Command;
use Throwable;

/**
 * Stores merge candidates for one realm or for every realm.
 */
class DuplicateCheckCommand extends Command
{
    protected $signature = 'ithildin:duplicate-check {realm? : Realm id; every realm when omitted}';

    protected $description = 'Find nodes that look like duplicates and store them as merge candidates';

    /**
     * Run the check for each realm in turn, reporting the new pairs per realm and going on after a failing realm.
     */
    public function handle(DuplicateCheck $check): int
    {
        $realm = $this->argument('realm');

        if ($realm !== null && ! ctype_digit((string) $realm)) {
            $this->error('The realm must be a numeric id.');

            return self::FAILURE;
        }

        $realms = Realm::query()->orderBy('id')
            ->when($realm !== null, fn ($query) => $query->whereKey($realm))
            ->get();

        if ($realms->isEmpty()) {
            $this->error('No realm matches.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($realms as $realm) {
            try {
                $this->line("{$realm->name}: {$check->run($realm)} new merge candidates");
            } catch (Throwable $failure) {
                $failed++;
                $this->error("{$realm->name}: {$failure->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
