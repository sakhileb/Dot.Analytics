<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // EA-6 (Q-05): a test never reaches a real server (a platform's address, the AI provider). One that needs the network says
        // what it expects with Http::fake().
        Http::preventStrayRequests();

        // The shared sign-in package's own suite tests the package's DEFAULT deep-link policy. This platform narrows
        // that policy (config/dotsso.php) to its own pages, so the package suite is run against the defaults.
        if (str_starts_with(static::class, 'Dot\\SsoClient\\Tests\\')) {
            config(['dotsso.deep_link' => [
                'allow' => ['#^/#'],
                'deny' => ['#^/(sso|login|register|logout|forgot-password|reset-password|auth|oauth|two-factor-challenge|user/confirm)(/|\\?|$)#i'],
            ]]);
        }
    }
}
