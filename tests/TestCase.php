<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Base test case for the feature tests, booting the Laravel application without a frontend build.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Disable Vite so views render without a built manifest in public/build.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }
}
