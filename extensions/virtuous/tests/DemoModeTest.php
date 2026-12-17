<?php

declare(strict_types=1);

use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Virtuous\Testing\FakeVirtuous;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo reaches no other server. With the extension enabled there,
 * and a key set, it offers no source: a visitor could point one anywhere.
 */

it('offers no source on a demo, whatever key is set', function () {
    Http::fake();
    config(['donoros-virtuous.api_key' => FakeVirtuous::API_KEY]);
    $sources = app(ImportSourceManager::class);

    expect(app(ExtensionRegistry::class)->isEnabled('virtuous'))->toBeTrue()
        ->and($sources->keys())->not->toContain('virtuous')
        ->and($sources->available())->toBe([]);

    Http::assertNothingSent();
});
