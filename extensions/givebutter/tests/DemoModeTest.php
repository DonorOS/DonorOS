<?php

declare(strict_types=1);

use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Givebutter\Testing\FakeGivebutter;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo reaches no other server. With the extension enabled there,
 * and a key set, it offers no source: a visitor could point one anywhere.
 */

it('offers no source on a demo, whatever key is set', function () {
    Http::fake();
    config(['donoros-givebutter.api_key' => FakeGivebutter::API_KEY]);
    $sources = app(ImportSourceManager::class);

    expect(app(ExtensionRegistry::class)->isEnabled('givebutter'))->toBeTrue()
        ->and($sources->keys())->not->toContain('givebutter')
        ->and($sources->available())->toBe([]);

    Http::assertNothingSent();
});
