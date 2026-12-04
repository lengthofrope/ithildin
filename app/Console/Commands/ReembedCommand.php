<?php

namespace App\Console\Commands;

use App\ModelProviders\ModelClientFactory;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Notes\RealmEmbedder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Re-embeds the notes of every realm whose embeddings client resolves to a given provider model.
 */
class ReembedCommand extends Command
{
    protected $signature = 'ithildin:reembed {model : Provider model name or id}';

    protected $description = 'Re-embed the notes of the realms that use an embeddings model';

    /**
     * Find the realms on the model and embed their notes again.
     */
    public function handle(ModelClientFactory $models, RealmEmbedder $embedder): int
    {
        $model = ProviderModel::query()
            ->when(ctype_digit((string) $this->argument('model')), fn ($query) => $query->whereKey($this->argument('model')), fn ($query) => $query->where('name', $this->argument('model')))
            ->first();

        if ($model === null) {
            $this->error("No provider model matches {$this->argument('model')}.");

            return self::FAILURE;
        }

        $failed = 0;
        $matched = 0;

        foreach (Realm::query()->orderBy('id')->get() as $realm) {
            if ($this->resolvedModelId($models, $realm) !== $model->id) {
                continue;
            }

            $matched++;
            $result = $embedder->embed($realm);
            $failed += $result['failed'];
            $this->line("{$realm->name}: {$result['embedded']} re-embedded, {$result['failed']} failed");
        }

        if ($matched === 0) {
            $this->warn("No realm resolves its embeddings to {$model->name}.");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The id of the model the realm's embeddings client resolves to, or null when it resolves to none.
     */
    private function resolvedModelId(ModelClientFactory $models, Realm $realm): ?int
    {
        try {
            return $models->embeddings($realm)->model()->id;
        } catch (Throwable) {
            return null;
        }
    }
}
