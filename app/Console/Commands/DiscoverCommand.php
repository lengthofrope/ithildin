<?php

namespace App\Console\Commands;

use App\Discovery\Discovery;
use App\Models\Realm;
use Illuminate\Console\Command;
use Throwable;

/**
 * Recomputes discovery suggestions and interest clusters for one realm or for every realm.
 */
class DiscoverCommand extends Command
{
    protected $signature = 'ithildin:discover {--realm= : Realm id; every realm when omitted}';

    protected $description = 'Recompute the discovery suggestions and interest clusters of the realms';

    /**
     * Run discovery per realm, keeping the old rows of a failing realm and going on with the next one.
     */
    public function handle(Discovery $discovery): int
    {
        $realmId = $this->option('realm');

        if ($realmId !== null && ! ctype_digit((string) $realmId)) {
            $this->error('The realm must be a numeric id.');

            return self::FAILURE;
        }

        $realms = Realm::query()->orderBy('id')
            ->when($realmId !== null, fn ($query) => $query->whereKey($realmId))
            ->get();

        if ($realms->isEmpty()) {
            $this->error('No realm matches.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($realms as $realm) {
            try {
                $result = $discovery->run($realm);
                $this->line("{$realm->name}: {$result['suggestions']} suggestions, {$result['clusters']} clusters");
            } catch (Throwable $failure) {
                $failed++;
                $this->error("{$realm->name}: {$failure->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
