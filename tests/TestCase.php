<?php

namespace Tests;

use App\Support\Ssl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Saving an https monitor queues a certificate check, and the test queue
        // runs jobs inline; never open a real TLS connection from the suite.
        // Tests that exercise SSL expiry bind their own fake over this one.
        $this->app->instance(Ssl::class, new class extends Ssl
        {
            public function expiresAt(string $url): ?CarbonImmutable
            {
                return null;
            }
        });
    }
}
