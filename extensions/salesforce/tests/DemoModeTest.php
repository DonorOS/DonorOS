<?php

declare(strict_types=1);

use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Salesforce\Testing\FakeSalesforce;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Demo\BootsInDemoMode;

uses(BootsInDemoMode::class);

/*
 * A public demo reaches no other server. With the extension enabled there,
 * and its settings made, it offers no source: a visitor could point one anywhere.
 */

it('offers no source on a demo, whatever is set', function () {
    Http::fake();
    config([
        'donoros-salesforce.url' => FakeSalesforce::URL,
        'donoros-salesforce.client_id' => FakeSalesforce::CLIENT_ID,
        'donoros-salesforce.client_secret' => FakeSalesforce::CLIENT_SECRET,
    ]);
    $sources = app(ImportSourceManager::class);

    expect(app(ExtensionRegistry::class)->isEnabled('salesforce'))->toBeTrue()
        ->and($sources->keys())->not->toContain('salesforce')
        ->and($sources->available())->toBe([]);

    Http::assertNothingSent();
});
