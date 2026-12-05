<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\ModelProviders\ProviderAdministration;
use App\ModelProviders\ProviderChangeRefused;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Global admins add, change and delete the models of a provider.
 */
class ProviderModelController extends Controller
{
    /**
     * @param ProviderAdministration $administration the rules for changing providers and models
     */
    public function __construct(private readonly ProviderAdministration $administration)
    {
    }

    /**
     * Add a model to the provider.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function store(Request $request, ModelProvider $provider): RedirectResponse
    {
        $this->administration->addModel($request->user(), $provider, $request->all());

        return $this->back($provider);
    }

    /**
     * Change a model; unchecked capabilities are cleared.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function update(Request $request, ModelProvider $provider, ProviderModel $model): RedirectResponse
    {
        $this->administration->updateModel($request->user(), $model, $request->all());

        return $this->back($provider);
    }

    /**
     * Delete a model, or show why it is in use.
     *
     * @throws AuthorizationException
     */
    public function destroy(Request $request, ModelProvider $provider, ProviderModel $model): RedirectResponse
    {
        try {
            $this->administration->deleteModel($request->user(), $model);
        } catch (ProviderChangeRefused $refused) {
            return $this->back($provider)->withErrors(['model' => $refused->getMessage()]);
        }

        return $this->back($provider);
    }

    /**
     * Back to the provider form.
     */
    private function back(ModelProvider $provider): RedirectResponse
    {
        return redirect()->route('admin.providers.edit', $provider);
    }
}
