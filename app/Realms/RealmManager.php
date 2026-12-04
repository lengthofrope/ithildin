<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates and renames realms; only global admins may do either.
 */
class RealmManager
{
    /**
     * @param MembershipManager $memberships the single path for creating memberships
     */
    public function __construct(private readonly MembershipManager $memberships)
    {
    }

    /**
     * Create a realm and make the acting global admin its realm admin.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws ValidationException when the name is blank or already taken
     */
    public function create(User $actor, string $name): Realm
    {
        $this->authorize($actor);
        $name = $this->validatedName($name);

        return DB::transaction(function () use ($actor, $name): Realm {
            $realm = Realm::create(['name' => $name]);

            $this->memberships->add($actor, $realm, RealmRole::RealmAdmin);

            return $realm;
        });
    }

    /**
     * Rename a realm.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws ValidationException when the name is blank or used by another realm
     */
    public function rename(User $actor, Realm $realm, string $name): Realm
    {
        $this->authorize($actor);

        $realm->update(['name' => $this->validatedName($name, $realm)]);

        return $realm;
    }

    /**
     * Ensure the actor is a global admin.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $actor): void
    {
        if (! $actor->is_global_admin) {
            throw new AuthorizationException('Only a global admin can manage realms.');
        }
    }

    /**
     * Validate and return the trimmed realm name, ignoring the given realm in the uniqueness check.
     *
     * @throws ValidationException
     */
    private function validatedName(string $name, ?Realm $ignore = null): string
    {
        $name = trim($name);

        Validator::make(['name' => $name], [
            'name' => ['required', 'string', 'max:255', Rule::unique('realms', 'name')->ignore($ignore?->id)],
        ])->validate();

        return $name;
    }
}
