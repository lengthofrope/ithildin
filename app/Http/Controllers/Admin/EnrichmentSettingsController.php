<?php

namespace App\Http\Controllers\Admin;

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentSourceUnusable;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Global admins switch enrichment and its sources on and off and manage the source keys from the Admin-Models screen.
 */
class EnrichmentSettingsController extends Controller
{
    use RequiresGlobalAdmin;

    /**
     * @param EnrichmentSettings $settings the rules for switching enrichment and keeping keys
     */
    public function __construct(private readonly EnrichmentSettings $settings)
    {
    }

    /**
     * Switch enrichment on or off globally.
     *
     * @throws AuthorizationException
     */
    public function update(Request $request): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);

        $request->boolean('enabled')
            ? $this->settings->enable($request->user())
            : $this->settings->disable($request->user());

        return $this->back()->with('status', 'enrichment-updated');
    }

    /**
     * Save the key (blank keeps the stored one), remove it when asked, and switch the source on or off; enabling a source that cannot send is refused.
     *
     * @throws AuthorizationException
     */
    public function updateSource(Request $request, EnrichmentSource $source): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);

        try {
            $this->applySource($request, $source);
        } catch (EnrichmentSourceUnusable $refused) {
            return $this->back()->withErrors(['enrichment' => $refused->getMessage()]);
        }

        return $this->back()->with('status', 'enrichment-updated');
    }

    /**
     * Apply the key and switch changes of the request for the source.
     *
     * @throws AuthorizationException
     * @throws EnrichmentSourceUnusable
     */
    private function applySource(Request $request, EnrichmentSource $source): void
    {
        $user = $request->user();

        if ($request->boolean('remove_key')) {
            $this->settings->removeKey($user, $source);
        } else {
            $this->settings->setKey($user, $source, is_string($request->input('api_key')) ? $request->input('api_key') : null);
        }

        if (! $request->has('enabled')) {
            return;
        }

        $request->boolean('enabled')
            ? $this->settings->enableSource($user, $source)
            : $this->settings->disableSource($user, $source);
    }

    /**
     * Go back to the Admin-Models screen.
     */
    private function back(): RedirectResponse
    {
        return redirect()->route('admin.models.show');
    }
}
