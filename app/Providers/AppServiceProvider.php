<?php

namespace App\Providers;

use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentSources;
use App\Enrichment\QueueEnrichment;
use App\Enrichment\Sources\DiscogsClient;
use App\Enrichment\Sources\MusicBrainzClient;
use App\Enrichment\Sources\TmdbClient;
use App\Extraction\ExtractionPolicy;
use App\Graph\EntitiesWritten;
use App\Graph\Neo4jConnection;
use App\Health\ServiceHealthCheck;
use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\AnthropicDriver;
use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\Models\Extraction;
use App\View\Composers\NavigationComposer;
use App\View\Composers\RealmSwitcherComposer;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the application's own services and listeners.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Neo4jConnection::class, fn () => new Neo4jConnection(
            (string) config('ithildin.neo4j.uri'),
            (string) config('ithildin.neo4j.username'),
            (string) config('ithildin.neo4j.password'),
            (float) config('ithildin.neo4j.timeout'),
        ));

        $this->app->singleton(DriverRegistry::class, fn ($app) => new DriverRegistry($app, [
            'ollama' => OllamaDriver::class,
            'openai_compatible' => OpenAiCompatibleDriver::class,
            'anthropic' => AnthropicDriver::class,
        ]));

        $this->app->singleton(EnrichmentSources::class, fn ($app) => new EnrichmentSources($app, [
            EnrichmentSource::Discogs->value => DiscogsClient::class,
            EnrichmentSource::Tmdb->value => TmdbClient::class,
            EnrichmentSource::MusicBrainz->value => MusicBrainzClient::class,
        ]));

        $this->app->when(OllamaDriver::class)->needs('$timeoutSeconds')->giveConfig('ithildin.ollama.timeout');
        $this->app->when([OpenAiCompatibleDriver::class, AnthropicDriver::class])->needs('$timeoutSeconds')->giveConfig('ithildin.providers.timeout');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(DiagnosingHealth::class, ServiceHealthCheck::class);
        Event::listen(EntitiesWritten::class, QueueEnrichment::class);
        Gate::policy(Extraction::class, ExtractionPolicy::class);
        View::composer('layouts.partials.realm-switcher', RealmSwitcherComposer::class);
        View::composer(['layouts.partials.navigation', 'layouts.partials.tabbar', 'menu'], NavigationComposer::class);
    }
}
