<?php

namespace Tests;

use App\ModelProviders\DriverRegistry;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeModelDriver;

/**
 * Base test case for the feature tests, booting the Laravel application without a frontend build, outgoing HTTP or real model drivers.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Disable Vite, fail on stray HTTP requests and resolve every model driver to one fake driver.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        $this->fakeModelDrivers();
    }

    /**
     * The fake driver that answers every model call in this test.
     */
    protected function fakeModels(): FakeModelDriver
    {
        return $this->app->make(FakeModelDriver::class);
    }

    /**
     * Replace the driver registry with one that maps every registered driver name to a shared fake driver.
     */
    private function fakeModelDrivers(): void
    {
        $this->app->instance(FakeModelDriver::class, new FakeModelDriver());

        $names = $this->app->make(DriverRegistry::class)->names();

        $this->app->instance(DriverRegistry::class, new DriverRegistry(
            $this->app,
            array_fill_keys($names, FakeModelDriver::class),
        ));
    }
}
