<?php

declare(strict_types=1);

use App\Enums\DomainEventType;
use App\Events\GiftPosted;
use App\Models\Constituent;
use App\Models\EmailAddress;
use DonorOS\Webhooks\Actions\Data\EndpointData;
use DonorOS\Webhooks\Actions\ManageEndpointsAction;
use DonorOS\Webhooks\Actions\QueueDeliveriesAction;
use DonorOS\Webhooks\Actions\RetryDeliveryAction;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Testing\FakeHostResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->hosts = FakeHostResolver::install();
});

/*
 * The rules of RFC 002 the extension is held to: it writes to no table but
 * its own, and it reaches the core only through the public seams.
 */

it('writes to no table but its own', function () {
    $this->travelTo('2026-12-12 10:00:00');
    Http::fake(['*' => Http::sequence()->push('', 500)->whenEmpty(Http::response('', 200))]);

    // What the core does first is the core's own work.
    $donor = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id]);
    $gift = recordGift($donor, 5_000);

    $written = [];
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        $changes = preg_match(
            '/^\s*(?:insert\s+into|update|delete\s+from|truncate(?:\s+table)?|alter\s+table|create\s+table|drop\s+table)\s+["`]?(\w+)/i',
            $query->sql,
            $match,
        );

        if ($changes === 1) {
            $written[] = $match[1];
        }
    });

    // Everything the extension does, from an endpoint's first day to its last.
    $endpoints = app(ManageEndpointsAction::class);
    $endpoint = $endpoints->create(new EndpointData('Automation', 'https://hooks.example.org/donoros', DomainEventType::cases(), includesContact: true));
    event(GiftPosted::from($gift));
    $endpoints->update($endpoint, new EndpointData('Chat', 'https://chat.example.org/incoming', [DomainEventType::GiftPosted]));
    $endpoints->rotateSecret($endpoint);
    $endpoints->pause($endpoint);
    $endpoints->resume($endpoint);
    app(QueueDeliveriesAction::class)->test($endpoint);
    app(RetryDeliveryAction::class)->handle(WebhookDelivery::factory()->failed()->create(['endpoint_id' => $endpoint->id]));
    $this->travel(31)->days();
    event(GiftPosted::from($gift));
    $endpoints->delete($endpoint);

    expect(Http::recorded())->toHaveCount(5)
        ->and(count($written))->toBeGreaterThan(15)
        ->and(array_values(array_unique($written)))->each->toStartWith('ext_webhooks_');
});

it('names every table in its migrations with its own prefix', function () {
    $migrations = glob(__DIR__.'/../database/migrations/*.php') ?: [];

    $tables = collect($migrations)->flatMap(function (string $file): array {
        preg_match_all('/(?:Schema::\w+|->constrained|->on)\(\s*[\'"]([^\'"]+)[\'"]/', (string) file_get_contents($file), $matches);

        return $matches[1];
    });

    expect($migrations)->toHaveCount(2)
        ->and($tables->unique()->values()->all())->toBe(['ext_webhooks_endpoints', 'ext_webhooks_deliveries']);
});

arch('the extension declares strict types')
    ->expect('DonorOS\Webhooks')
    ->toUseStrictTypes();

arch('the extension\'s classes are final')
    ->expect('DonorOS\Webhooks')
    ->classes()
    ->toBeFinal();

arch('the extension reaches the core only through its public seams')
    ->expect('DonorOS\Webhooks')
    ->not->toUse([
        'App\Actions',
        'App\Console',
        'App\Filament\Clusters',
        'App\Filament\Forms',
        'App\Filament\Resources',
        'App\Filament\Widgets',
        'App\Http',
        'App\Jobs',
        'App\Livewire',
        'App\Mail',
        'App\Notifications',
        'App\Policies',
        'App\Services',
    ]);
