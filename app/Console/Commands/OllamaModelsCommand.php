<?php

namespace App\Console\Commands;

use App\Models\ProviderModel;
use Illuminate\Console\Command;

/**
 * Prints the names of the models offered by enabled providers on the ollama driver, so `make models` can pull them.
 */
class OllamaModelsCommand extends Command
{
    protected $signature = 'ithildin:ollama-models';

    protected $description = 'Print the model names of the enabled Ollama providers, one per line';

    /**
     * Print each distinct model name once, in the order the models were added.
     */
    public function handle(): int
    {
        ProviderModel::query()
            ->whereHas('provider', fn ($query) => $query->where('driver', 'ollama')->where('enabled', true))
            ->orderBy('id')
            ->pluck('name')
            ->unique()
            ->each(fn (string $name) => $this->line($name));

        return self::SUCCESS;
    }
}
