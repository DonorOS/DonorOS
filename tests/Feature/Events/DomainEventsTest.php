<?php

declare(strict_types=1);

use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Constituents\MergeConstituentsAction;
use App\Actions\Constituents\UpdateConstituentAction;
use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Gifts\CloseGiftBatchAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\PostGiftBatchAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\ReissueReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Contracts\Events\DomainEvent;
use App\Enums\DeliveryMethod;
use App\Enums\DomainEventType;
use App\Enums\GiftStatus;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Events\GiftPosted;
use App\Exceptions\InvariantViolationException;
use App\Mcp\Resources\OrganizationResource;
use App\Mcp\Servers\DonorOsServer;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\McpAuditLog;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Models\User;
use App\Services\Receipts\ReceiptDocumentService;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Passport\Passport;
use Tests\Fixtures\StripeEvents;

/*
 * The core tells extensions what it has done through domain events. Each is
 * raised by the action that made the change, and only once that change is
 * committed.
 */

/**
 * Listen for every domain event from now on. The collection fills as
 * events are dispatched.
 *
 * @return Collection<int, DomainEvent>
 */
function domainEvents(): Collection
{
    $seen = new Collection;

    Event::listen(DomainEvent::class, function (DomainEvent $event) use ($seen): void {
        $seen->push($event);
    });

    return $seen;
}

/**
 * What was raised, as each event's type and payload.
 *
 * @param  Collection<int, DomainEvent>  $seen
 * @return list<array{DomainEventType, array<string, mixed>}>
 */
function raised(Collection $seen): array
{
    return $seen->map(fn (DomainEvent $event): array => [$event->type(), $event->payload()])->values()->all();
}

/**
 * The receipt for one gift, issued for email.
 */
function issueReceiptFor(Gift $gift): Receipt
{
    return app(IssueReceiptAction::class)->handle(app(ReceiptDocumentService::class)->forGift($gift), DeliveryMethod::Email);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

/*
 * Each case arranges what it needs, calls `$listen` to start listening, does
 * one thing through a core action, and returns the events that one thing
 * should raise, in order.
 */
dataset('core actions', [
    'a gift recorded on its own' => [function (Closure $listen): array {
        $donor = Constituent::factory()->create();
        $listen();

        $gift = recordGift($donor, 12_500, isAnonymous: true);

        return [[DomainEventType::GiftPosted, [
            'gift_id' => $gift->id,
            'constituent_id' => $donor->id,
            'amount_cents' => 12_500,
            'currency' => 'USD',
            'gift_date' => '2026-03-15',
            'payment_method' => 'check',
            'is_anonymous' => true,
            'batch_id' => null,
            'pledge_id' => null,
            'recurring_plan_id' => null,
            'giving_page_id' => null,
            'replaces_gift_id' => null,
            'processor' => null,
        ]]];
    }],
    'a gift keyed into a batch' => [function (Closure $listen): array {
        $batch = GiftBatch::factory()->create();
        $listen();

        recordGift(Constituent::factory()->create(), 5_000, batch: $batch);

        return [];
    }],
    'a batch that is closed' => [function (Closure $listen): array {
        $batch = GiftBatch::factory()->create(['deposit_date' => '2026-12-11']);
        recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
        recordGift(Constituent::factory()->create(), 15_000, batch: $batch);
        $listen();

        app(CloseGiftBatchAction::class)->handle($batch);

        return [[DomainEventType::BatchClosed, [
            'batch_id' => $batch->id,
            'gift_count' => 2,
            'total_cents' => 25_000,
            'currency' => 'USD',
            'deposit_date' => '2026-12-11',
        ]]];
    }],
    'a batch that is posted' => [function (Closure $listen): array {
        $batch = GiftBatch::factory()->create();
        $first = recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
        $second = recordGift(Constituent::factory()->create(), 15_000, batch: $batch);
        $listen();

        app(PostGiftBatchAction::class)->handle($batch);

        return [
            [DomainEventType::GiftPosted, GiftPosted::from($first->refresh())->payload()],
            [DomainEventType::GiftPosted, GiftPosted::from($second->refresh())->payload()],
            [DomainEventType::BatchPosted, [
                'batch_id' => $batch->id,
                'gift_count' => 2,
                'total_cents' => 25_000,
                'currency' => 'USD',
                'deposit_date' => null,
            ]],
        ];
    }],
    'a refund of part of a gift' => [function (Closure $listen): array {
        $gift = recordGift(Constituent::factory()->create(), 10_000);
        $listen();

        $reversal = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2026-12-01');

        return [[DomainEventType::GiftReversed, [
            'gift_id' => $reversal->id,
            'reverses_gift_id' => $gift->id,
            'constituent_id' => $gift->donor_id,
            'amount_cents' => -4_000,
            'currency' => 'USD',
            'gift_date' => '2026-12-01',
            'reason' => 'refund',
            'processor' => null,
        ]]];
    }],
    'a gift that is adjusted' => [function (Closure $listen): array {
        $gift = recordGift(Constituent::factory()->create(), 10_000);
        $listen();

        $replacement = app(AdjustGiftAction::class)->handle($gift, ['amountCents' => 12_000]);
        $reversal = $gift->reversals()->sole();

        return [
            [DomainEventType::GiftReversed, [
                'gift_id' => $reversal->id,
                'reverses_gift_id' => $gift->id,
                'constituent_id' => $gift->donor_id,
                'amount_cents' => -10_000,
                'currency' => 'USD',
                'gift_date' => '2026-03-15',
                'reason' => 'entry_error',
                'processor' => null,
            ]],
            [DomainEventType::GiftPosted, [
                ...GiftPosted::from($gift)->payload(),
                'gift_id' => $replacement->id,
                'amount_cents' => 12_000,
                'replaces_gift_id' => $gift->id,
            ]],
            [DomainEventType::GiftAdjusted, [
                'original_gift_id' => $gift->id,
                'reversal_gift_id' => $reversal->id,
                'replacement_gift_id' => $replacement->id,
                'constituent_id' => $gift->donor_id,
            ]],
        ];
    }],
    'a receipt that is issued' => [function (Closure $listen): array {
        organizationReadyForReceipts();
        $gift = recordGift(Constituent::factory()->create(), 10_000);
        $listen();

        $receipt = issueReceiptFor($gift);

        return [[DomainEventType::ReceiptIssued, [
            'receipt_id' => $receipt->id,
            'receipt_number' => $receipt->receipt_number,
            'receipt_type' => 'single_gift',
            'constituent_id' => $gift->donor_id,
            'household_id' => null,
            'total_amount_cents' => 10_000,
            'total_tax_deductible_cents' => 10_000,
            'currency' => 'USD',
            'gift_ids' => [$gift->id],
            'replaces_receipt_id' => null,
            'receipt_run_id' => null,
        ]]];
    }],
    'a receipt that is voided' => [function (Closure $listen): array {
        organizationReadyForReceipts();
        $gift = recordGift(Constituent::factory()->create(), 10_000);
        $receipt = issueReceiptFor($gift);
        $listen();

        app(VoidReceiptAction::class)->handle($receipt, 'Sent to the wrong address.');

        return [[DomainEventType::ReceiptVoided, [
            'receipt_id' => $receipt->id,
            'receipt_number' => $receipt->receipt_number,
            'receipt_type' => 'single_gift',
            'constituent_id' => $gift->donor_id,
            'household_id' => null,
        ]]];
    }],
    'a receipt that is issued again' => [function (Closure $listen): array {
        organizationReadyForReceipts();
        $gift = recordGift(Constituent::factory()->create(), 10_000);
        $receipt = issueReceiptFor($gift);
        $listen();

        $replacement = app(ReissueReceiptAction::class)->handle($receipt, 'The name was misspelled.');

        return [
            [DomainEventType::ReceiptVoided, [
                'receipt_id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
                'receipt_type' => 'single_gift',
                'constituent_id' => $gift->donor_id,
                'household_id' => null,
            ]],
            [DomainEventType::ReceiptIssued, [
                'receipt_id' => $replacement->id,
                'receipt_number' => $replacement->receipt_number,
                'receipt_type' => 'single_gift',
                'constituent_id' => $gift->donor_id,
                'household_id' => null,
                'total_amount_cents' => 10_000,
                'total_tax_deductible_cents' => 10_000,
                'currency' => 'USD',
                'gift_ids' => [$gift->id],
                'replaces_receipt_id' => $receipt->id,
                'receipt_run_id' => null,
            ]],
        ];
    }],
    'a person who is added' => [function (Closure $listen): array {
        $listen();

        $person = app(CreateConstituentAction::class)->handle(ConstituentData::individual(firstName: 'Ada', lastName: 'Lovelace'));

        return [[DomainEventType::ConstituentCreated, [
            'constituent_id' => $person->id,
            'constituent_type' => 'individual',
            'household_id' => $person->household_id,
        ]]];
    }],
    'an organization that is added' => [function (Closure $listen): array {
        $listen();

        $organization = app(CreateConstituentAction::class)->handle(ConstituentData::organization('Harbor Light Foundation'));

        return [[DomainEventType::ConstituentCreated, [
            'constituent_id' => $organization->id,
            'constituent_type' => 'organization',
            'household_id' => null,
        ]]];
    }],
    'a constituent whose details are saved' => [function (Closure $listen): array {
        $person = Constituent::factory()->create();
        $listen();

        app(UpdateConstituentAction::class)->handle($person, ConstituentData::individual(firstName: 'Ada', lastName: 'Lovelace'));

        return [[DomainEventType::ConstituentUpdated, [
            'constituent_id' => $person->id,
            'constituent_type' => 'individual',
            'household_id' => $person->household_id,
        ]]];
    }],
    'a duplicate that is merged' => [function (Closure $listen): array {
        $survivor = Constituent::factory()->create();
        $duplicate = Constituent::factory()->create();
        $listen();

        app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

        return [[DomainEventType::ConstituentMerged, [
            'constituent_id' => $survivor->id,
            'merged_constituent_id' => $duplicate->id,
        ]]];
    }],
    'a recurring payment that fails' => [function (Closure $listen): array {
        connectStripe()->respondWithList('GET /v1/invoice_payments');
        $plan = RecurringPlan::factory()->create(['processor_subscription_id' => 'sub_1', 'amount_cents' => 2_500]);
        $listen();

        stripeSends('invoice.payment_failed', StripeEvents::invoice([
            'status' => 'open',
            'amount_paid' => 0,
            'attempt_count' => 2,
            'next_payment_attempt' => StripeEvents::OCCURRED_AT + 3 * 86_400,
        ]))->assertJson(['status' => 'processed']);

        return [[DomainEventType::RecurringPlanPaymentFailed, [
            'recurring_plan_id' => $plan->id,
            'constituent_id' => $plan->constituent_id,
            'amount_cents' => 2_500,
            'currency' => 'USD',
            'frequency' => $plan->frequency->value,
            'status' => 'past_due',
            'failure_count' => 2,
            'will_retry' => true,
        ]]];
    }],
    'a recurring plan that is canceled' => [function (Closure $listen): array {
        connectStripe();
        $plan = RecurringPlan::factory()->create(['processor_subscription_id' => 'sub_1', 'amount_cents' => 2_500]);
        $listen();

        stripeSends('customer.subscription.deleted', StripeEvents::subscription([
            'status' => 'canceled',
            'canceled_at' => StripeEvents::OCCURRED_AT - 86_400,
        ]))->assertJson(['status' => 'processed']);

        return [[DomainEventType::RecurringPlanCanceled, [
            'recurring_plan_id' => $plan->id,
            'constituent_id' => $plan->constituent_id,
            'amount_cents' => 2_500,
            'currency' => 'USD',
            'frequency' => $plan->frequency->value,
            'status' => 'canceled',
            'canceled_on' => '2026-12-09',
        ]]];
    }],
    'an AI connection that reads a resource' => [function (Closure $listen): array {
        $user = User::factory()->create();
        Passport::actingAs($user, ['mcp:read']);
        $listen();

        DonorOsServer::resource(OrganizationResource::class)->assertOk();

        return [[DomainEventType::McpInvocationRecorded, [
            'invocation_id' => McpAuditLog::query()->sole()->id,
            'user_id' => $user->id,
            'kind' => 'resource',
            'name' => 'organization',
            'tier' => 'read',
            'outcome' => 'succeeded',
            'subject_type' => null,
            'subject_id' => null,
        ]]];
    }],
]);

it('raises what a core action did, with its ids and values', function (Closure $scenario) {
    $seen = new Collection;

    $expected = $scenario(function () use (&$seen): void {
        $seen = domainEvents();
    });

    expect(raised($seen))->toBe($expected);
})->with('core actions');

it('raises nothing when the work is rolled back', function (Closure $scenario) {
    $seen = new Collection;

    try {
        DB::transaction(function () use ($scenario, &$seen): void {
            $scenario(function () use (&$seen): void {
                $seen = domainEvents();
            });

            throw new RuntimeException('Something later in the same transaction failed.');
        });
    } catch (RuntimeException) {
        // The transaction is rolled back.
    }

    expect(raised($seen))->toBe([]);
})->with('core actions');

it('holds an event until the outermost transaction commits', function () {
    $donor = Constituent::factory()->create();
    $seen = domainEvents();

    DB::transaction(function () use ($donor, $seen): void {
        recordGift($donor, 10_000);

        expect($seen)->toBeEmpty();
    });

    expect($seen->map(fn (DomainEvent $event): DomainEventType => $event->type())->all())->toBe([DomainEventType::GiftPosted]);
});

it('raises nothing for a batch that fails part of the way through', function () {
    $batch = GiftBatch::factory()->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 20_000, batch: $batch, designations: [
        new DesignationData(Fund::factory()->create(), 15_000),
    ]);
    $seen = domainEvents();

    expect(fn () => app(PostGiftBatchAction::class)->handle($batch))->toThrow(InvariantViolationException::class);

    expect($seen)->toBeEmpty();
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Posted]);
});

it('starts a recurring plan with its donor, its first gift, and the plan', function () {
    connectStripeWithSubscription();
    defaultFund();
    $seen = domainEvents();

    stripeSends('invoice.paid', StripeEvents::invoice(['billing_reason' => 'subscription_create']))
        ->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();
    $gift = Gift::query()->sole();

    expect($seen->map(fn (DomainEvent $event): DomainEventType => $event->type())->all())->toBe([
        DomainEventType::ConstituentCreated,
        DomainEventType::GiftPosted,
        DomainEventType::RecurringPlanCreated,
    ])
        ->and($seen[2]->payload())->toBe([
            'recurring_plan_id' => $plan->id,
            'constituent_id' => $plan->constituent_id,
            'amount_cents' => $plan->amount_cents,
            'currency' => 'USD',
            'frequency' => $plan->frequency->value,
            'status' => RecurringPlanStatus::Active->value,
        ])
        ->and($seen[1]->payload())->toMatchArray([
            'gift_id' => $gift->id,
            'recurring_plan_id' => $plan->id,
            'processor' => 'stripe',
        ]);
});

it('raises nothing for a gateway event that a rule refuses', function () {
    connectStripeWithSubscription();
    $seen = domainEvents();

    stripeSends('invoice.paid', StripeEvents::invoice(['billing_reason' => 'subscription_create']))
        ->assertJson(['status' => 'failed']);

    expect($seen)->toBeEmpty();
    $this->assertDatabaseCount('constituents', 0);
});

it('rebooks a merged duplicate\'s gift and says so before it reports the merge', function () {
    $survivor = Constituent::factory()->create();
    $duplicate = Constituent::factory()->create();
    recordGift($duplicate, 10_000);
    $seen = domainEvents();

    app(MergeConstituentsAction::class)->handle($survivor, $duplicate);

    expect($seen->map(fn (DomainEvent $event): DomainEventType => $event->type())->all())->toBe([
        DomainEventType::GiftReversed,
        DomainEventType::GiftPosted,
        DomainEventType::GiftAdjusted,
        DomainEventType::ConstituentMerged,
    ])
        ->and($seen[1]->payload()['constituent_id'])->toBe($survivor->id);
});

it('keeps what an action did when a listener fails, and reports the failure', function () {
    Exceptions::fake();
    $donor = Constituent::factory()->create();
    $later = new Collection;

    Event::listen(GiftPosted::class, fn () => throw new RuntimeException('The listener broke.'));
    Event::listen(GiftPosted::class, fn (GiftPosted $event) => $later->push($event));

    $gift = recordGift($donor, 10_000);

    expect($gift->refresh()->status)->toBe(GiftStatus::Posted)
        ->and($later)->toBeEmpty();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The listener broke.');
});

it('names every event, and each event answers to its name', function (DomainEventType $type) {
    $class = new ReflectionClass($type->eventClass());

    expect($class->implementsInterface(DomainEvent::class))->toBeTrue()
        ->and($class->implementsInterface(ShouldDispatchAfterCommit::class))->toBeTrue()
        ->and($class->isFinal())->toBeTrue()
        ->and($class->isReadOnly())->toBeTrue()
        ->and($class->newInstanceWithoutConstructor()->type())->toBe($type)
        ->and($type->getLabel())->not->toBeEmpty()
        ->and($type->getDescription())->not->toBeEmpty();
})->with(DomainEventType::cases());

it('gives each event a name of its own', function () {
    $names = array_map(fn (DomainEventType $type): string => $type->value, DomainEventType::cases());
    $classes = array_map(fn (DomainEventType $type): string => $type->eventClass(), DomainEventType::cases());

    expect(array_unique($names))->toHaveCount(14)
        ->and(array_unique($classes))->toHaveCount(14);
});
