<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\Models\ProviderModel;
use App\Models\Realm;

/**
 * Tells an admin, per role, which data leaves this machine and where it goes, for the model the factory would hand out.
 */
class LeavesThisMachine
{
    /**
     * Create the notice on top of the factory's model resolution.
     */
    public function __construct(private readonly ModelClientFactory $factory)
    {
    }

    /**
     * The notice for the role in the realm, or for the defaults when no realm is given: "Nothing." when the model is local or no model would be handed out.
     */
    public function forRole(?Realm $realm, ModelRole $role): string
    {
        return $this->describe($realm, $role, $this->dataOf($role));
    }

    /**
     * The notice for a mapping suggestion of a structured import, which runs on the realm's extraction model.
     */
    public function forImportSuggestion(Realm $realm): string
    {
        return $this->describe($realm, ModelRole::Extraction, 'Column headers, up to 10 sample rows and candidate node names');
    }

    /**
     * The notice for the data in the realm's model of the role: "Nothing." when the model is local or unconfigured.
     */
    private function describe(?Realm $realm, ModelRole $role, string $data): string
    {
        try {
            $model = $this->factory->model($role, $realm);
        } catch (ModelNotConfigured) {
            return 'Nothing.';
        }

        if ($model->provider->data_location === DataLocation::Local) {
            return 'Nothing.';
        }

        return $this->destination($model, $data).$this->upstream($model);
    }

    /**
     * The data the role sends to its model.
     */
    private function dataOf(ModelRole $role): string
    {
        return match ($role) {
            ModelRole::Embeddings => 'Note text and questions',
            ModelRole::Extraction => 'Note text and candidate names',
            ModelRole::Query => 'Questions, facts and note excerpts from tools',
        };
    }

    /**
     * The sentence naming the data, the provider and its location.
     */
    private function destination(ProviderModel $model, string $data): string
    {
        $location = strtoupper($model->provider->data_location->value);

        return "{$data} go to {$model->provider->name} in the {$location}.";
    }

    /**
     * The sentence about forwarding to an upstream model host, empty when the provider answers itself.
     */
    private function upstream(ProviderModel $model): string
    {
        if (! $model->provider->forwards_upstream) {
            return '';
        }

        return " {$model->provider->name} forwards each request to an upstream model host, whose data policy applies.";
    }
}
