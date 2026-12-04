<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelNotConfigured;
use Illuminate\Contracts\Container\Container;

/**
 * Maps the driver names stored on providers to the driver classes that speak their API.
 */
class DriverRegistry
{
    /**
     * Create the registry for the given driver classes, keyed by driver name.
     *
     * @param  array<string, class-string<ModelDriver>>  $drivers
     */
    public function __construct(private readonly Container $container, private readonly array $drivers)
    {
    }

    /**
     * The driver for the name.
     *
     * @throws ModelNotConfigured
     */
    public function driver(string $name): ModelDriver
    {
        if (! isset($this->drivers[$name])) {
            throw ModelNotConfigured::unknownDriver($name);
        }

        return $this->container->make($this->drivers[$name]);
    }

    /**
     * The names of the registered drivers.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->drivers);
    }
}
