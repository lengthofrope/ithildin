<?php

namespace App\ModelProviders;

use App\Models\EmbeddingSwitch;
use App\Models\ProviderModel;
use App\Models\Realm;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The model settings per scope (the defaults and each realm) and role, as the settings screen shows them.
 */
final readonly class ModelSettingsOverview
{
    /**
     * Create the overview from its realms and entries keyed by scope ("defaults" or the realm id) and role value.
     *
     * @param  list<Realm>  $realms
     * @param  array<string, array<string, array{model: ?ProviderModel, inherited: bool, selectable: Collection<int, ProviderModel>, leaves: string, switch: ?EmbeddingSwitch}>>  $entries
     */
    public function __construct(public array $realms, private array $entries)
    {
    }

    /**
     * The key of the scope for the realm, or of the defaults without one.
     */
    public static function scopeKey(?Realm $realm): string
    {
        return $realm === null ? 'defaults' : (string) $realm->id;
    }

    /**
     * The entry for the role in the realm, or in the defaults without one: the resolved model (null when none would be handed out), whether it is inherited from the default, the models that may be selected, the notice on what leaves this machine, and the realm's open or failed embedding switch for the embeddings role.
     *
     * @return array{model: ?ProviderModel, inherited: bool, selectable: Collection<int, ProviderModel>, leaves: string, switch: ?EmbeddingSwitch}
     *
     * @throws InvalidArgumentException for a realm that is not in the overview
     */
    public function for(?Realm $realm, ModelRole $role): array
    {
        return $this->entries[self::scopeKey($realm)][$role->value]
            ?? throw new InvalidArgumentException("Realm \"{$realm?->name}\" is not in the overview.");
    }
}
