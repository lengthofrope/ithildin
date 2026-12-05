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
        try {
            $model = $this->factory->model($role, $realm);
        } catch (ModelNotConfigured) {
            return 'Nothing.';
        }

        if ($model->provider->data_location === DataLocation::Local) {
            return 'Nothing.';
        }

        return $this->destination($model, $role).$this->upstream($model);
    }

    /**
     * The sentence naming the data of the role, the provider and its location.
     */
    private function destination(ProviderModel $model, ModelRole $role): string
    {
        $data = match ($role) {
            ModelRole::Embeddings => 'Note text and questions',
            ModelRole::Extraction => 'Note text and candidate names',
            ModelRole::Query => 'Questions, facts and note excerpts from tools',
        };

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
