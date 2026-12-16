<?php

declare(strict_types=1);

use Tests\Fixtures\Demo\BootsInDemoMode;
use Tests\Fixtures\Payments\DemoGatewayHarness;
use Tests\Fixtures\Payments\GatewayConformance;
use Tests\Fixtures\Payments\GatewayHarness;

uses(BootsInDemoMode::class);

/*
 * The demo gateway takes no payment, and is held to what every gateway is:
 * its events are verified, recorded once, and applied through the same
 * actions.
 */

GatewayConformance::describe('The demo gateway', fn (): GatewayHarness => new DemoGatewayHarness);
