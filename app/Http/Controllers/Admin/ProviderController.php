<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\ModelProviders\DataLocation;
use App\ModelProviders\DriverRegistry;
use App\ModelProviders\ProviderAdministration;
use App\ModelProviders\ProviderChangeRefused;
use App\ModelProviders\ProviderTester;
use App\Models\ModelProvider;
use App\Models\ProviderCheck;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Global admins list, create, change, enable, test and delete model providers.
 */
class ProviderController extends Controller
{
    use RequiresGlobalAdmin;

    /**
     * @param ProviderAdministration $administration the rules for changing providers
     * @param ProviderTester $tester checks a provider's connection and a sample call
     * @param DriverRegistry $drivers the registered driver names
     */
    public function __construct(
        private readonly ProviderAdministration $administration,
        private readonly ProviderTester $tester,
        private readonly DriverRegistry $drivers,
    ) {
    }

    /**
     * List the providers with their models and last check.
     *
     * @throws AuthorizationException
     */
    public function index(Request $request): View
    {
        $this->authorizeGlobalAdmin($request);

        $providers = ModelProvider::query()->with('models')->orderBy('name')->get();
        $latest = ProviderCheck::query()
            ->whereIn('id', ProviderCheck::query()->selectRaw('max(id)')->groupBy('model_provider_id'))
            ->get()
            ->keyBy('model_provider_id');
        $checks = $providers->mapWithKeys(fn (ModelProvider $provider) => [$provider->id => $latest->get($provider->id)]);

        return view('admin.providers.index', ['providers' => $providers, 'checks' => $checks]);
    }

    /**
     * Show the empty provider form.
     *
     * @throws AuthorizationException
     */
    public function create(Request $request): View
    {
        $this->authorizeGlobalAdmin($request);

        return view('admin.providers.form', $this->formData(new ModelProvider(['data_location' => DataLocation::Eu])));
    }

    /**
     * Create a provider; it starts disabled.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $provider = $this->administration->create($request->user(), $request->all());

        return redirect()->route('admin.providers.index')->with('status', "provider-created:{$provider->name}");
    }

    /**
     * Show the provider form with its models.
     *
     * @throws AuthorizationException
     */
    public function edit(Request $request, ModelProvider $provider): View
    {
        $this->authorizeGlobalAdmin($request);

        return view('admin.providers.form', $this->formData($provider->load('models')));
    }

    /**
     * Change the provider; a blank key keeps the stored one.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function update(Request $request, ModelProvider $provider): RedirectResponse
    {
        $this->administration->update($request->user(), $provider, $request->all());

        return redirect()->route('admin.providers.index')->with('status', 'provider-updated');
    }

    /**
     * Delete a provider, or show why it is in use.
     *
     * @throws AuthorizationException
     */
    public function destroy(Request $request, ModelProvider $provider): RedirectResponse
    {
        return $this->guarded(fn () => $this->administration->delete($request->user(), $provider), 'provider-deleted');
    }

    /**
     * Make the provider's models selectable.
     *
     * @throws AuthorizationException
     */
    public function enable(Request $request, ModelProvider $provider): RedirectResponse
    {
        return $this->guarded(fn () => $this->administration->enable($request->user(), $provider), 'provider-enabled');
    }

    /**
     * Stop offering the provider's models, unless one is a role default.
     *
     * @throws AuthorizationException
     */
    public function disable(Request $request, ModelProvider $provider): RedirectResponse
    {
        return $this->guarded(fn () => $this->administration->disable($request->user(), $provider), 'provider-disabled');
    }

    /**
     * Test the connection and a sample call; the result is recorded and shown as the last check.
     *
     * @throws AuthorizationException
     */
    public function test(Request $request, ModelProvider $provider): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);
        $this->tester->test($provider);

        return redirect()->route('admin.providers.index')->with('status', 'provider-tested');
    }

    /**
     * Run a change and redirect to the list, or back with the refusal as an error.
     *
     * @param  callable(): void  $change
     */
    private function guarded(callable $change, string $status): RedirectResponse
    {
        try {
            $change();
        } catch (ProviderChangeRefused $refused) {
            return redirect()->route('admin.providers.index')->withErrors(['provider' => $refused->getMessage()]);
        }

        return redirect()->route('admin.providers.index')->with('status', $status);
    }

    /**
     * The data the provider form needs.
     *
     * @return array<string, mixed>
     */
    private function formData(ModelProvider $provider): array
    {
        return ['provider' => $provider, 'drivers' => $this->drivers->names(), 'locations' => DataLocation::cases()];
    }
}
