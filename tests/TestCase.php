<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Fixtures\FakeStripe;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pages render without a compiled Vite manifest.
        $this->withoutVite();

        // No test reaches Stripe. One that expects a request prepares its answer.
        FakeStripe::install();
    }
}
