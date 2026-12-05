<?php

namespace App\Console\Commands;

use App\Extraction\EmbedEntityNames;
use App\Models\Realm;
use Illuminate\Console\Command;
use Throwable;

/**
 * Backfills the name embeddings of the entity nodes of one realm or of every realm.
 */
class EmbedEntitiesCommand extends Command
{
    protected $signature = 'ithildin:embed-entities {realm? : Realm id; every realm when omitted}';

    protected $description = 'Embed the names and aliases of entity nodes whose text or embeddings model changed';

    /**
     * Run the name embedding of each realm in turn, reporting the count per realm and going on after a failing realm.
     */
    public function handle(): int
    {
        $realm = $this->argument('realm');

        if ($realm !== null && ! ctype_digit((string) $realm)) {
            $this->error('The realm must be a numeric id.');

            return self::FAILURE;
        }

        $realms = Realm::query()->orderBy('id')
            ->when($this->argument('realm') !== null, fn ($query) => $query->whereKey($this->argument('realm')))
            ->get();

        if ($realms->isEmpty()) {
            $this->error('No realm matches.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($realms as $realm) {
            try {
                $embedded = $this->laravel->call([new EmbedEntityNames($realm->id), 'handle']);
                $this->line("{$realm->name}: {$embedded} names embedded");
            } catch (Throwable $failure) {
                $failed++;
                $this->error("{$realm->name}: {$failure->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
