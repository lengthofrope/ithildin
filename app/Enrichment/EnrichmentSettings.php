<?php

namespace App\Enrichment;

use App\Models\EnrichmentSetting;
use App\Models\EnrichmentSourceRecord;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Switches enrichment on and off, globally and per source, and keeps the source keys encrypted; only global admins may change anything.
 */
class EnrichmentSettings
{
    /**
     * Switch enrichment on globally.
     *
     * @throws AuthorizationException
     */
    public function enable(User $actor): void
    {
        $this->authorize($actor);
        $this->setting()->update(['enabled' => true]);
    }

    /**
     * Switch enrichment off globally; queued lookups then send nothing.
     *
     * @throws AuthorizationException
     */
    public function disable(User $actor): void
    {
        $this->authorize($actor);
        $this->setting()->update(['enabled' => false]);
    }

    /**
     * Enable the source once it has what it needs to send a request.
     *
     * @throws AuthorizationException
     * @throws EnrichmentSourceUnusable when the source lacks its key or the contact
     */
    public function enableSource(User $actor, EnrichmentSource $source): void
    {
        $this->authorize($actor);
        $record = $this->record($source);

        if ($source->needsKey() && ! $record->hasKey()) {
            throw EnrichmentSourceUnusable::missingKey($source);
        }

        if ($source->needsContact() && $this->contact() === null) {
            throw EnrichmentSourceUnusable::missingContact($source);
        }

        $record->update(['enabled' => true]);
    }

    /**
     * Disable the source; its existing facts stay.
     *
     * @throws AuthorizationException
     */
    public function disableSource(User $actor, EnrichmentSource $source): void
    {
        $this->authorize($actor);
        $this->record($source)->update(['enabled' => false]);
    }

    /**
     * Store the key encrypted; a blank key keeps the stored one.
     *
     * @throws AuthorizationException
     */
    public function setKey(User $actor, EnrichmentSource $source, ?string $key): void
    {
        $this->authorize($actor);

        if ($key === null || trim($key) === '') {
            return;
        }

        $this->record($source)->update(['api_key' => trim($key)]);
    }

    /**
     * Clear the stored key; a source that needs a key is disabled too, since it cannot send a request without it.
     *
     * @throws AuthorizationException
     */
    public function removeKey(User $actor, EnrichmentSource $source): void
    {
        $this->authorize($actor);
        $this->record($source)->update($source->needsKey() ? ['api_key' => null, 'enabled' => false] : ['api_key' => null]);
    }

    /**
     * Whether enrichment is switched on globally.
     */
    public function isEnabled(): bool
    {
        return $this->setting()->enabled;
    }

    /**
     * Whether a lookup at the source may be sent: enrichment and the source are on and the source has its key or contact.
     */
    public function isActive(EnrichmentSource $source): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $record = $this->record($source);

        return $record->enabled
            && (! $source->needsKey() || $record->hasKey())
            && (! $source->needsContact() || $this->contact() !== null);
    }

    /**
     * The stored settings of the source.
     */
    public function record(EnrichmentSource $source): EnrichmentSourceRecord
    {
        return EnrichmentSourceRecord::query()->where('source', $source->value)->firstOrFail();
    }

    /**
     * The user agent sent with every request: the application name and version, plus the contact when one is configured.
     */
    public function userAgent(): string
    {
        $agent = (string) config('ithildin.enrichment.user_agent');
        $contact = $this->contact();

        return $contact === null ? $agent : "{$agent} ( {$contact} )";
    }

    /**
     * The configured contact, or null when blank.
     */
    private function contact(): ?string
    {
        $contact = config('ithildin.enrichment.contact');

        return is_string($contact) && trim($contact) !== '' ? trim($contact) : null;
    }

    /**
     * The single global setting row.
     */
    private function setting(): EnrichmentSetting
    {
        return EnrichmentSetting::query()->firstOrFail();
    }

    /**
     * Refuse anyone but a global admin.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $actor): void
    {
        if (! $actor->is_global_admin) {
            throw new AuthorizationException('Only global admins may change the enrichment settings.');
        }
    }
}
