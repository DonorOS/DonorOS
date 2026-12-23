<?php

declare(strict_types=1);

use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\NeonCrm\Testing\FakeNeonCrm;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo reaches no other server. With the extension enabled there,
 * and a key set, it offers no source: a visitor could point one anywhere.
 */

it('offers no source on a demo, whatever key is set', function () {
    Http::fake();
    config(['donoros-neon-crm.org_id' => FakeNeonCrm::ORG_ID, 'donoros-neon-crm.api_key' => FakeNeonCrm::API_KEY]);
    $sources = app(ImportSourceManager::class);

    expect(app(ExtensionRegistry::class)->isEnabled('neon_crm'))->toBeTrue()
        ->and($sources->keys())->not->toContain('neon_crm')
        ->and($sources->available())->toBe([]);

    Http::assertNothingSent();
});
