<?php

namespace App\Imports;

use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Models\Realm;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Saves import mappings as presets of a realm and applies them to later uploads.
 */
class ImportPresets
{
    /**
     * @param RealmAccess $access the rule for who may write in which realm
     */
    public function __construct(private readonly RealmAccess $access)
    {
    }

    /**
     * Store the mapping under the name, replacing the preset of that name in the realm.
     *
     * @throws AuthorizationException when the user may not write in the realm
     */
    public function save(User $user, Realm $realm, string $name, ImportMapping $mapping): ImportPreset
    {
        if (! $this->access->mayWrite($user, $realm)) {
            throw new AuthorizationException('You may not save import presets in this realm.');
        }

        return ImportPreset::updateOrCreate(
            ['realm_id' => $realm->id, 'name' => $name],
            ['mapping' => $mapping->toArray(), 'creator_id' => $user->id],
        );
    }

    /**
     * Link the preset to the batch and return its mapping, provided the file has every column the mapping reads.
     *
     * @throws InvalidImportMapping when the preset is of another realm or the file lacks columns, naming them
     */
    public function apply(ImportPreset $preset, ImportBatch $batch): ImportMapping
    {
        if ($preset->realm_id !== $batch->realm_id) {
            throw new InvalidImportMapping('The preset belongs to another realm.');
        }

        $mapping = ImportMapping::fromArray($preset->mapping);
        $headers = array_keys($batch->rows()->orderBy('row_number')->value('data') ?? []);
        $missing = array_values(array_diff($mapping->usedColumns(), $headers));

        if ($missing !== []) {
            throw new InvalidImportMapping('The file lacks the columns '.implode(', ', $missing).'.');
        }

        $batch->update(['import_preset_id' => $preset->id, 'mapping' => null]);

        return $mapping;
    }
}
