<?php

declare(strict_types=1);

use App\Enums\DomainEventType;
use App\Events\ConstituentCreated;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\EmailAddress;
use DonorOS\Webhooks\Actions\AttemptDeliveryAction;
use DonorOS\Webhooks\Actions\ManageEndpointsAction;
use DonorOS\Webhooks\Actions\QueueDeliveriesAction;
use DonorOS\Webhooks\Actions\RetryDeliveryAction;
use DonorOS\Webhooks\Database\Factories\WebhookEndpointFactory;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Jobs\DeliverWebhook;
use DonorOS\Webhooks\Listeners\QueueWebhookDeliveries;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use DonorOS\Webhooks\Services\Signer;
use DonorOS\Webhooks\Testing\FakeHostResolver;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * From an event to a request: who is sent it, what the request carries,
 * how it is signed, and what becomes of a request that fails.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->hosts = FakeHostResolver::install();
});

it('sends an event to an endpoint that subscribed to it, signed with the endpoint\'s secret', function () {
    Http::fake(['hooks.example.org/*' => Http::response('', 204)]);
    WebhookEndpoint::factory()->create();
    $donor = Constituent::factory()->create();

    $gift = recordGift($donor, 5_000);

    $delivery = WebhookDelivery::query()->sole();

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($delivery, $gift, $donor): bool {
        $body = json_decode($request->body(), true);

        expect($request->method())->toBe('POST')
            ->and($request->url())->toBe('https://hooks.example.org/donoros')
            ->and($request->header('Content-Type'))->toBe(['application/json'])
            ->and($request->header('User-Agent'))->toBe(['DonorOS-Webhooks/1.0.0'])
            ->and($request->header('X-DonorOS-Event'))->toBe(['gift.posted'])
            ->and($request->header('X-DonorOS-Delivery'))->toBe([$delivery->uuid])
            ->and($request->header('X-DonorOS-Timestamp'))->toBe(['1797069600'])
            ->and($request->header('X-DonorOS-Signature'))->toBe([
                'v1='.hash_hmac('sha256', '1797069600.'.$request->body(), WebhookEndpointFactory::SECRET),
            ])
            ->and($body)->toMatchArray([
                'id' => $delivery->uuid,
                'event' => 'gift.posted',
                'created_at' => '2026-12-12T10:00:00Z',
                'test' => false,
            ])
            ->and($body['data'])->toMatchArray([
                'gift_id' => $gift->id,
                'constituent_id' => $donor->id,
                'amount_cents' => 5_000,
                'currency' => 'USD',
            ])
            ->and($body)->not->toHaveKey('constituent');

        return true;
    });

    expect($delivery)
        ->event->toBe('gift.posted')
        ->is_test->toBeFalse()
        ->status->toBe(DeliveryStatus::Delivered)
        ->attempts->toBe(1)
        ->response_status->toBe(204)
        ->duration_ms->toBeInt()
        ->error->toBeNull()
        ->next_attempt_at->toBeNull()
        ->and($delivery->delivered_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');
});

it('signs with HMAC-SHA256 over the timestamp, a full stop, and the body', function () {
    expect(app(Signer::class)->sign(WebhookEndpointFactory::SECRET, 1_797_069_600, '{"event":"gift.posted"}'))
        ->toBe('v1=859032aa9168759b666081c0ff19482d7b6039a4985a8eb8ff6eb7075c599a44');
});

it('signs with the new secret once the secret is rotated', function () {
    Http::fake();
    $endpoint = WebhookEndpoint::factory()->create();
    $rotated = app(ManageEndpointsAction::class)->rotateSecret($endpoint)->secret;

    recordGift(Constituent::factory()->create(), 5_000);

    Http::assertSent(function (Request $request) use ($rotated): bool {
        $signed = '1797069600.'.$request->body();

        return $request->header('X-DonorOS-Signature') === ['v1='.hash_hmac('sha256', $signed, $rotated)]
            && $request->header('X-DonorOS-Signature') !== ['v1='.hash_hmac('sha256', $signed, WebhookEndpointFactory::SECRET)];
    });
});

it('sends the request to the address that was checked, and follows no redirect', function () {
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']);
    });
    Queue::fake();
    $this->hosts->point('hooks.example.org', ['93.184.216.34', '93.184.216.35']);
    $delivery = WebhookDelivery::factory()->create();

    app(AttemptDeliveryAction::class)->handle($delivery, 1);

    Http::assertSentCount(1);

    expect($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.org:443:93.184.216.34,93.184.216.35'])
        ->and($options['allow_redirects'])->toBeFalse()
        ->and($options['timeout'])->toBe(10)
        ->and($options['connect_timeout'])->toBe(5)
        ->and($delivery->refresh())
        ->status->toBe(DeliveryStatus::Pending)
        ->response_status->toBe(302)
        ->error->toBe('The receiver answered 302.');
});

it('sends each event only to the active endpoints that subscribed to it', function () {
    Http::fake();
    WebhookEndpoint::factory()->create(['url' => 'https://gifts.example.org/hook']);
    WebhookEndpoint::factory()->subscribedTo([DomainEventType::ConstituentCreated])->create(['url' => 'https://people.example.org/hook']);
    WebhookEndpoint::factory()->subscribedTo([DomainEventType::GiftPosted, DomainEventType::ConstituentCreated])->create(['url' => 'https://both.example.org/hook']);
    WebhookEndpoint::factory()->paused()->create(['url' => 'https://paused.example.org/hook']);
    $donor = Constituent::factory()->create();

    recordGift($donor, 5_000);
    event(ConstituentCreated::from($donor));

    $sent = collect(Http::recorded())
        ->map(fn (array $pair): string => $pair[0]->header('X-DonorOS-Event')[0].' → '.parse_url($pair[0]->url(), PHP_URL_HOST))
        ->sort()
        ->values()
        ->all();

    expect($sent)->toBe([
        'constituent.created → both.example.org',
        'constituent.created → people.example.org',
        'gift.posted → both.example.org',
        'gift.posted → gifts.example.org',
    ])->and(WebhookDelivery::query()->count())->toBe(4);
});

it('names the constituent only for an endpoint that asked, and never keeps the name', function () {
    Http::fake();
    WebhookEndpoint::factory()->withContact()->create(['url' => 'https://named.example.org/hook']);
    WebhookEndpoint::factory()->create(['url' => 'https://plain.example.org/hook']);
    $donor = Constituent::factory()->create(['display_name' => 'Ada Lovelace']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => 'ada@example.org']);

    recordGift($donor, 5_000);

    $bodies = collect(Http::recorded())->mapWithKeys(fn (array $pair): array => [
        parse_url($pair[0]->url(), PHP_URL_HOST) => json_decode($pair[0]->body(), true),
    ]);

    expect($bodies['named.example.org']['constituent'])->toBe([
        'id' => $donor->id,
        'type' => 'individual',
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.org',
    ])->and($bodies['plain.example.org'])->not->toHaveKey('constituent');

    expect(json_encode(DB::table('ext_webhooks_deliveries')->get()))
        ->not->toContain('Ada Lovelace')
        ->not->toContain('ada@example.org');
});

it('sends nothing for work that is rolled back', function () {
    Http::fake();
    WebhookEndpoint::factory()->create();
    $donor = Constituent::factory()->create();

    try {
        DB::transaction(function () use ($donor): void {
            recordGift($donor, 5_000);

            throw new RuntimeException('The work around the gift failed.');
        });
    } catch (RuntimeException) {
        // The gift is gone with the transaction.
    }

    Http::assertNothingSent();
    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('hears an event on the queue, so the action that raised it waits for nothing', function () {
    Queue::fake();
    Http::fake();
    WebhookEndpoint::factory()->create();

    recordGift(Constituent::factory()->create(), 5_000);

    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === QueueWebhookDeliveries::class);
    Http::assertNothingSent();
    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('queues the next attempt when one fails', function (Closure $answer, ?int $status, string $error) {
    Queue::fake();
    Http::fake(['*' => $answer()]);
    $delivery = WebhookDelivery::factory()->create();

    (new DeliverWebhook($delivery, 1))->handle(app(AttemptDeliveryAction::class));

    expect($delivery->refresh())
        ->status->toBe(DeliveryStatus::Pending)
        ->attempts->toBe(1)
        ->response_status->toBe($status)
        ->delivered_at->toBeNull()
        ->and($delivery->error)->toStartWith($error)
        ->and($delivery->next_attempt_at?->toDateTimeString())->toBe('2026-12-12 10:01:00');

    Queue::assertPushed(
        DeliverWebhook::class,
        fn (DeliverWebhook $job): bool => $job->delivery->is($delivery) && $job->attempt === 2 && $job->delay === 60,
    );
})->with([
    'a server error' => [fn () => Http::response('Something broke', 500), 500, 'The receiver answered 500.'],
    'a refusal' => [fn () => Http::response('', 403), 403, 'The receiver answered 403.'],
    'no connection' => [fn () => Http::failedConnection('Connection refused'), null, 'The receiver could not be reached. Connection refused'],
]);

it('waits longer after each failure, and gives up after the sixth', function () {
    Queue::fake();
    Http::fake(['*' => Http::response('', 500)]);
    $delivery = WebhookDelivery::factory()->create();
    $attempts = app(AttemptDeliveryAction::class);

    $waits = array_map(fn (int $attempt): ?int => $attempts->handle($delivery, $attempt), range(1, 6));

    expect($waits)->toBe([60, 300, 1_500, 7_500, 21_600, null])
        ->and($delivery->refresh())
        ->status->toBe(DeliveryStatus::Failed)
        ->attempts->toBe(6)
        ->response_status->toBe(500)
        ->error->toBe('The receiver answered 500.')
        ->next_attempt_at->toBeNull();

    Http::assertSentCount(6);
});

it('makes each attempt once, however many jobs ask for it', function () {
    Queue::fake();
    Http::fake(['*' => Http::response('', 500)]);
    $delivery = WebhookDelivery::factory()->create();
    $attempts = app(AttemptDeliveryAction::class);

    expect($attempts->handle($delivery, 1))->toBe(60)
        ->and($attempts->handle($delivery, 1))->toBeNull()
        ->and($attempts->handle($delivery, 3))->toBeNull();

    Http::assertSentCount(1);
    expect($delivery->refresh()->attempts)->toBe(1);
});

it('keeps nothing of what the receiver answered but its status', function () {
    Queue::fake();
    Http::fake(['*' => Http::response('The receiver said a great deal', 500, ['X-Receiver' => 'talkative'])]);
    $delivery = WebhookDelivery::factory()->create();

    app(AttemptDeliveryAction::class)->handle($delivery, 1);

    expect(json_encode(DB::table('ext_webhooks_deliveries')->get()))
        ->not->toContain('a great deal')
        ->not->toContain('talkative');
});

it('sends nothing, and does not try again, once the address leads somewhere private', function () {
    Queue::fake();
    Http::fake();
    $delivery = WebhookDelivery::factory()->create();
    $this->hosts->point('hooks.example.org', ['10.0.0.5']);

    (new DeliverWebhook($delivery, 1))->handle(app(AttemptDeliveryAction::class));

    Http::assertNothingSent();
    Queue::assertNothingPushed();

    expect($delivery->refresh())
        ->status->toBe(DeliveryStatus::Failed)
        ->attempts->toBe(1)
        ->error->toBe('The host hooks.example.org is on a private or reserved network, which DonorOS does not send to.')
        ->next_attempt_at->toBeNull();
});

it('does not send what was waiting when its endpoint is paused', function () {
    Queue::fake();
    Http::fake();
    $delivery = WebhookDelivery::factory()->create();
    app(ManageEndpointsAction::class)->pause($delivery->endpoint);

    (new DeliverWebhook($delivery, 1))->handle(app(AttemptDeliveryAction::class));

    Http::assertNothingSent();
    Queue::assertNothingPushed();

    expect($delivery->refresh())
        ->status->toBe(DeliveryStatus::Failed)
        ->error->toBe('The endpoint was paused before this could be sent.');
});

it('records an attempt whose job stopped before it finished, and queues the next', function () {
    Queue::fake();
    $delivery = WebhookDelivery::factory()->create();
    // The job claimed the attempt and was killed before it recorded a result.
    $delivery->forceFill(['attempts' => 1, 'last_attempt_at' => now()])->save();

    (new DeliverWebhook($delivery, 1))->failed(new RuntimeException('The worker was stopped.'));

    expect($delivery->refresh())
        ->status->toBe(DeliveryStatus::Pending)
        ->attempts->toBe(1)
        ->error->toBe('The attempt stopped before it finished.')
        ->and($delivery->next_attempt_at?->toDateTimeString())->toBe('2026-12-12 10:01:00');

    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job): bool => $job->attempt === 2 && $job->delay === 60);
});

it('leaves a recorded attempt as it stands when its job is reported failed', function () {
    Queue::fake();
    $delivery = WebhookDelivery::factory()->delivered()->create();

    (new DeliverWebhook($delivery, 1))->failed(new RuntimeException('The worker was stopped.'));

    Queue::assertNothingPushed();
    expect($delivery->refresh())->status->toBe(DeliveryStatus::Delivered)->error->toBeNull();
});

it('sends a failed delivery again by hand, under the identifier it had', function () {
    Http::fake(['*' => Http::response('', 200)]);
    $delivery = WebhookDelivery::factory()->failed()->create();
    $uuid = $delivery->uuid;

    app(RetryDeliveryAction::class)->handle($delivery);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->header('X-DonorOS-Delivery') === [$uuid]);

    expect($delivery->refresh())
        ->uuid->toBe($uuid)
        ->status->toBe(DeliveryStatus::Delivered)
        ->attempts->toBe(7)
        ->response_status->toBe(200)
        ->error->toBeNull();
});

it('makes one more attempt, and no more, when a delivery sent again by hand fails', function () {
    Http::fake(['*' => Http::response('', 500)]);
    $delivery = WebhookDelivery::factory()->failed()->create();

    app(RetryDeliveryAction::class)->handle($delivery);

    Http::assertSentCount(1);

    expect($delivery->refresh())
        ->status->toBe(DeliveryStatus::Failed)
        ->attempts->toBe(7)
        ->next_attempt_at->toBeNull();
});

it('sends again only a delivery that failed', function (Closure $delivery) {
    Queue::fake();

    expect(fn () => app(RetryDeliveryAction::class)->handle($delivery()))
        ->toThrow(InvariantViolationException::class, 'Only a delivery that failed can be sent again.');

    Queue::assertNothingPushed();
})->with([
    'one that was delivered' => [fn () => WebhookDelivery::factory()->delivered()->create()],
    'one that is still waiting' => [fn () => WebhookDelivery::factory()->create()],
]);

it('sends a test event to an endpoint, paused or not', function (Closure $endpoint) {
    Http::fake();

    $delivery = app(QueueDeliveriesAction::class)->test($endpoint());

    Http::assertSent(function (Request $request) use ($delivery): bool {
        $body = json_decode($request->body(), true);

        return $request->header('X-DonorOS-Event') === ['webhook.test']
            && $body['id'] === $delivery->uuid
            && $body['event'] === 'webhook.test'
            && $body['test'] === true
            && $body['data'] === ['message' => 'A test event from DonorOS.'];
    });

    expect($delivery->refresh())
        ->event->toBe('webhook.test')
        ->is_test->toBeTrue()
        ->status->toBe(DeliveryStatus::Delivered);
})->with([
    'active' => [fn () => WebhookEndpoint::factory()->create()],
    'paused' => [fn () => WebhookEndpoint::factory()->paused()->create()],
    'subscribed to something else' => [fn () => WebhookEndpoint::factory()->subscribedTo([DomainEventType::ReceiptVoided])->create()],
]);

it('drops deliveries older than the log keeps, once a day', function () {
    Http::fake();
    $endpoint = WebhookEndpoint::factory()->subscribedTo([DomainEventType::ConstituentCreated])->create();
    $donor = Constituent::factory()->create();
    $old = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id, 'created_at' => now()->subDays(31)]);
    $recent = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id, 'created_at' => now()->subDays(28)]);

    recordGift($donor, 5_000);

    expect(WebhookDelivery::query()->pluck('id')->all())->toBe([$recent->id]);

    $older = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id, 'created_at' => now()->subDays(40)]);

    recordGift($donor, 5_000);

    expect(WebhookDelivery::query()->whereKey($older->id)->exists())->toBeTrue();

    $this->travel(25)->hours();
    recordGift($donor, 5_000);

    expect(WebhookDelivery::query()->whereKey($older->id)->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->whereKey($recent->id)->exists())->toBeTrue();
});

it('prunes the log every day on the scheduler, whether or not an event is raised', function () {
    $endpoint = WebhookEndpoint::factory()->create();
    $old = WebhookDelivery::factory()->failed()->create(['endpoint_id' => $endpoint->id, 'created_at' => now()->subDays(31)]);
    $recent = WebhookDelivery::factory()->delivered()->create(['endpoint_id' => $endpoint->id, 'created_at' => now()->subDays(29)]);

    $task = collect(app(Schedule::class)->events())
        ->sole(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'webhooks:prune'));

    expect($task->expression)->toBe('30 3 * * *');

    $this->artisan('webhooks:prune')
        ->expectsOutputToContain('1 delivery was dropped.')
        ->assertSuccessful();

    expect(WebhookDelivery::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(WebhookDelivery::query()->whereKey($old->id)->exists())->toBeFalse();
});
