<?php

namespace App\ModelProviders;

use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates, changes and deletes model providers and their models for global admins, keeping keys encrypted and providers in use intact.
 */
class ProviderAdministration
{
    /**
     * Create the administration on top of the registered drivers and the usage check.
     */
    public function __construct(private readonly DriverRegistry $drivers, private readonly ProviderUsage $usage)
    {
    }

    /**
     * Create a disabled provider from the validated attributes.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function create(User $actor, array $attributes): ModelProvider
    {
        $this->authorize($actor);
        $valid = $this->validateProvider($attributes);

        return ModelProvider::query()->create([
            ...$this->providerFields($valid),
            'api_key' => $this->filled($valid['api_key'] ?? null),
            'enabled' => false,
        ]);
    }

    /**
     * Update the provider from the validated attributes: a blank key keeps the stored key, remove_key clears it.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function update(User $actor, ModelProvider $provider, array $attributes): ModelProvider
    {
        $this->authorize($actor);
        $valid = $this->validateProvider($attributes, $provider);
        $fields = $this->providerFields($valid);
        $key = $this->filled($valid['api_key'] ?? null);

        if ((bool) ($valid['remove_key'] ?? false)) {
            $fields['api_key'] = null;
        } elseif ($key !== null) {
            $fields['api_key'] = $key;
        }

        $provider->update($fields);

        return $provider;
    }

    /**
     * Delete a provider that was never used, with its models and checks.
     *
     * @throws AuthorizationException
     * @throws ProviderChangeRefused when the provider is in use
     */
    public function delete(User $actor, ModelProvider $provider): void
    {
        $this->authorize($actor);
        $reasons = $this->usage->reasons($provider);

        if ($reasons !== []) {
            throw ProviderChangeRefused::because("\"{$provider->name}\" is in use and can only be disabled:", $reasons);
        }

        $provider->delete();
    }

    /**
     * Refuse anyone but a global admin.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $actor): void
    {
        if (! $actor->is_global_admin) {
            throw new AuthorizationException('Only global admins may manage model providers.');
        }
    }

    /**
     * Validate the provider attributes; the name must be unique apart from the provider itself.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateProvider(array $attributes, ?ModelProvider $provider = null): array
    {
        return Validator::make($attributes, [
            'name' => ['required', 'string', 'max:255', Rule::unique('model_providers', 'name')->ignore($provider?->id)],
            'driver' => ['required', 'string', Rule::in($this->drivers->names())],
            'base_url' => ['required', 'url:http,https', 'max:255'],
            'data_location' => ['required', Rule::enum(DataLocation::class)],
            'forwards_upstream' => ['sometimes', 'boolean'],
            'api_key' => ['nullable', 'string', 'max:2000'],
            'remove_key' => ['sometimes', 'boolean'],
        ])->validate();
    }

    /**
     * The provider columns taken from validated attributes, keys excluded.
     *
     * @param  array<string, mixed>  $valid
     * @return array<string, mixed>
     */
    private function providerFields(array $valid): array
    {
        return [
            'name' => $valid['name'],
            'driver' => $valid['driver'],
            'base_url' => $valid['base_url'],
            'data_location' => $valid['data_location'],
            'forwards_upstream' => (bool) ($valid['forwards_upstream'] ?? false),
        ];
    }

    /**
     * The value when it is a non-blank string, else null.
     */
    private function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
