<?php

declare(strict_types=1);

use Tests\Fixtures\Payments\GatewayConformance;
use Tests\Fixtures\Payments\GatewayHarness;
use Tests\Fixtures\Payments\NorthwindHarness;
use Tests\Fixtures\Payments\StripeHarness;

/*
 * Every payment gateway passes one suite. Stripe is the core's driver, and
 * Northwind Pay stands for a driver that an extension registers. The demo
 * gateway is held to the same suite in tests/Feature/Demo, where the
 * application boots as a demo. An extension's driver runs it from its own
 * tests.
 */

GatewayConformance::describe('Stripe', fn (): GatewayHarness => new StripeHarness);

GatewayConformance::describe('Northwind Pay', fn (): GatewayHarness => new NorthwindHarness);
