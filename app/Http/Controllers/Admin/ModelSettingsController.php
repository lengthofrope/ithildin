<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\WhatGoesOut;
use App\ModelProviders\EmbeddingSwitches;
use App\ModelProviders\Exceptions\EmbeddingSwitchRefused;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\Exceptions\ModelSettingRefused;
use App\ModelProviders\ModelRole;
use App\ModelProviders\ModelSettings;
use App\ModelProviders\TokensPerSecond;
use App\ModelProviders\TokensPerSecondRefused;
use App\Models\EmbeddingSwitch;
use App\Models\EnrichmentCall;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;
use App\Models\Realm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Global admins choose the model per role as a default and per realm, see recent model calls and measure the local model's speed.
 */
class ModelSettingsController extends Controller
{
    use RequiresGlobalAdmin;

    private const RECENT_CALLS = 50;

    /**
     * @param ModelSettings $settings the rules for choosing models per role and realm
     * @param EmbeddingSwitches $switches starts and retries embedding switches
     * @param TokensPerSecond $speed measures the local query model's speed
     * @param EnrichmentSettings $enrichment the enrichment switches and keys shown in the Enrichment panel
     * @param WhatGoesOut $whatGoesOut the notice of what each enrichment source receives
     */
    public function __construct(
        private readonly ModelSettings $settings,
        private readonly EmbeddingSwitches $switches,
        private readonly TokensPerSecond $speed,
        private readonly EnrichmentSettings $enrichment,
        private readonly WhatGoesOut $whatGoesOut,
    ) {
    }

    /**
     * Show the settings of the chosen scope ("defaults" or a realm id), the Ollama card and the recent calls.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException for a realm scope that does not exist
     */
    public function show(Request $request): View
    {
        $this->authorizeGlobalAdmin($request);

        $overview = $this->settings->overview();
        $scope = $this->scopeRealm($request->query('scope'));
        $ollama = $this->ollamaProvider();

        return view('admin.models.show', [
            'overview' => $overview,
            'realm' => $scope,
            'roles' => ModelRole::cases(),
            'ollama' => $ollama,
            'measurement' => $ollama === null ? null : ProviderCheck::query()
                ->where('model_provider_id', $ollama->id)
                ->where('kind', ProviderCheck::KIND_TOKENS_PER_SECOND)
                ->latest('id')
                ->first(),
            'calls' => $this->recentCalls(),
            'realmNames' => Realm::query()->pluck('name', 'id'),
            'enrichmentEnabled' => $this->enrichment->isEnabled(),
            'enrichmentSources' => $this->enrichmentSources(),
            'enrichmentContact' => config('ithildin.enrichment.contact'),
        ]);
    }

    /**
     * Choose the model for the role in the posted scope; an empty model clears a realm's override.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException for a realm scope or a model that does not exist
     */
    public function updateRole(Request $request, ModelRole $role): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);

        $realm = $this->scopeRealm($request->input('scope'));
        $model = $request->filled('model_id') ? ProviderModel::query()->findOrFail($request->integer('model_id')) : null;
        $back = redirect()->route('admin.models.show', ['scope' => $realm?->id ?? 'defaults']);

        try {
            $this->apply($request, $role, $realm, $model);
        } catch (ModelSettingRefused|EmbeddingSwitchRefused|InvalidArgumentException $refused) {
            return $back->withErrors(['model' => $refused->getMessage()]);
        }

        return $back->with('status', 'model-updated');
    }

    /**
     * Allow the realm only local models, or lift that restriction.
     *
     * @throws AuthorizationException
     */
    public function updateLocalOnly(Request $request, Realm $realm): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);

        $back = redirect()->route('admin.models.show', ['scope' => $realm->id]);

        try {
            $this->settings->setLocalOnly($request->user(), $realm, $request->boolean('local_only'));
        } catch (ModelSettingRefused $refused) {
            return $back->withErrors(['local_only' => $refused->getMessage()]);
        }

        return $back->with('status', 'model-updated');
    }

    /**
     * Time the default query model and record the result.
     *
     * @throws AuthorizationException
     */
    public function measure(Request $request): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);

        $back = redirect()->route('admin.models.show');

        try {
            $this->speed->measure();
        } catch (TokensPerSecondRefused|ModelNotConfigured $refused) {
            return $back->withErrors(['tokens_per_second' => $refused->getMessage()]);
        }

        return $back->with('status', 'model-measured');
    }

    /**
     * Queue a failed embedding switch again.
     *
     * @throws AuthorizationException
     */
    public function retrySwitch(Request $request, int $switch): RedirectResponse
    {
        $this->authorizeGlobalAdmin($request);

        $switch = EmbeddingSwitch::query()->findOrFail($switch);
        $back = redirect()->route('admin.models.show', ['scope' => $switch->realm_id]);

        try {
            $this->switches->retry($switch);
        } catch (EmbeddingSwitchRefused $refused) {
            return $back->withErrors(['model' => $refused->getMessage()]);
        }

        return $back->with('status', 'switch-retried');
    }

    /**
     * Write the choice as the default without a realm, or as the realm's setting.
     *
     * @throws AuthorizationException
     * @throws ModelSettingRefused
     * @throws EmbeddingSwitchRefused
     * @throws InvalidArgumentException when the defaults get no model
     */
    private function apply(Request $request, ModelRole $role, ?Realm $realm, ?ProviderModel $model): void
    {
        if ($realm !== null) {
            $this->settings->setForRealm($request->user(), $realm, $role, $model);

            return;
        }

        if ($model === null) {
            throw new InvalidArgumentException('Choose a model for the default.');
        }

        $this->settings->setDefault($request->user(), $role, $model);
    }

    /**
     * The panel data per enrichment source: the stored record, the masked key and what goes out.
     *
     * @return list<array{source: EnrichmentSource, record: \App\Models\EnrichmentSourceRecord, masked: ?string, goesOut: string}>
     */
    private function enrichmentSources(): array
    {
        return array_map(function (EnrichmentSource $source): array {
            $record = $this->enrichment->record($source);

            return [
                'source' => $source,
                'record' => $record,
                'masked' => $record->maskedKey(),
                'goesOut' => $this->whatGoesOut->forSource($source),
            ];
        }, EnrichmentSource::cases());
    }

    /**
     * The latest model calls and enrichment calls merged by time, newest first, as display rows.
     *
     * @return Collection<int, array{at: \Illuminate\Support\Carbon, realm_id: int, role: string, provider: string, model: string, duration_ms: int, succeeded: bool, error_class: ?string}>
     */
    private function recentCalls(): Collection
    {
        $models = ModelCall::query()->with(['provider', 'providerModel'])->latest('id')->limit(self::RECENT_CALLS)->get()
            ->map(fn (ModelCall $call): array => [
                'at' => $call->created_at,
                'realm_id' => $call->realm_id,
                'role' => $call->role->value,
                'provider' => $call->provider->name,
                'model' => $call->providerModel->name,
                'duration_ms' => $call->duration_ms,
                'succeeded' => $call->succeeded,
                'error_class' => $call->error_class,
            ]);

        $enrichment = EnrichmentCall::query()->latest('id')->limit(self::RECENT_CALLS)->get()
            ->map(fn (EnrichmentCall $call): array => [
                'at' => $call->created_at,
                'realm_id' => $call->realm_id,
                'role' => 'Enrichment',
                'provider' => $call->source->label(),
                'model' => ucfirst($call->operation).' lookup',
                'duration_ms' => $call->duration_ms,
                'succeeded' => $call->succeeded,
                'error_class' => $call->error_class,
            ]);

        return $models->concat($enrichment)->sortByDesc('at')->take(self::RECENT_CALLS)->values();
    }

    /**
     * The Ollama provider the speed measurement times: the default query model's provider when it runs on Ollama, else the first Ollama provider.
     */
    private function ollamaProvider(): ?ModelProvider
    {
        $provider = ModelRoleDefault::query()->where('role', ModelRole::Query)->first()?->providerModel?->provider;

        return $provider?->driver === 'ollama'
            ? $provider
            : ModelProvider::query()->where('driver', 'ollama')->orderBy('id')->first();
    }

    /**
     * The realm of a numeric scope, or null for the defaults and any other scope.
     *
     * @throws ModelNotFoundException when no realm has the scope's id
     */
    private function scopeRealm(mixed $scope): ?Realm
    {
        return is_numeric($scope) ? Realm::query()->findOrFail((int) $scope) : null;
    }
}
