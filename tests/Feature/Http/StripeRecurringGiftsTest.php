<?php

declare(strict_types=1);

use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\PaymentWebhookEvent;
use App\Models\RecurringPlan;
use App\Services\Stewardship\Data\StewardshipItem;
use App\Services\Stewardship\StewardshipQueueService;
use Tests\Fixtures\FakeStripe;
use Tests\Fixtures\StripeEvents;

/**
 * Ada Lovelace's plan for Stripe subscription sub_1: $25.00 a month by card,
 * to the General Fund unless another fund is given.
 *
 * @param  array<string, mixed>  $attributes
 */
function adasPlan(array $attributes = []): RecurringPlan
{
    return RecurringPlan::factory()->create([
        'constituent_id' => Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        'fund_id' => $attributes['fund_id'] ?? Fund::factory()->create(['name' => 'General Fund']),
        'processor_subscription_id' => 'sub_1',
        'started_on' => '2026-06-10',
        'next_charge_on' => '2026-12-10',
        ...$attributes,
    ]);
}

/**
 * What the stewardship queue says about recurring plans.
 *
 * @return list<array{string, string|null}>
 */
function plansNeedingStewardship(): array
{
    return app(StewardshipQueueService::class)->items()
        ->filter(fn (StewardshipItem $item): bool => $item->plan !== null)
        ->map(fn (StewardshipItem $item): array => [$item->heading, $item->detail])
        ->values()
        ->all();
}

/**
 * Prepare Stripe's answers for how invoice in_1 was paid: by payment intent
 * pi_1, settled by a charge made the given way.
 */
function invoicePaidBy(FakeStripe $stripe, string $type): FakeStripe
{
    return $stripe
        ->respondWithList('GET /v1/invoice_payments', [
            'id' => 'inpay_1',
            'invoice' => 'in_1',
            'status' => 'paid',
            'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_1'],
        ])
        ->respond('GET /v1/payment_intents/pi_1', StripeEvents::paymentIntent([
            'latest_charge' => StripeEvents::charge(['payment_method_details' => ['type' => $type]]),
        ]));
}

it('starts a recurring plan and posts its first gift when a subscription invoice is paid', function () {
    $stripe = connectStripeWithSubscription();
    defaultFund('General Fund');
    $fund = Fund::factory()->create(['name' => 'Scholarship Fund']);
    $campaign = Campaign::factory()->create();

    stripeSends('invoice.paid', StripeEvents::invoice([
        'billing_reason' => 'subscription_create',
        'parent' => [
            'type' => 'subscription_details',
            'subscription_details' => [
                'subscription' => 'sub_1',
                'metadata' => ['fund_id' => (string) $fund->id, 'campaign_id' => (string) $campaign->id],
            ],
        ],
        'payments' => ['object' => 'list', 'data' => [['id' => 'inpay_1', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_5']]]],
    ]))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    $plan = RecurringPlan::query()->sole();
    $gift = Gift::query()->sole();

    expect($plan->constituent->display_name)->toBe('Ada Lovelace')
        ->and($plan->constituent->primaryEmail?->email)->toBe('ada@example.org')
        ->and($plan->constituent->externalReferences()->pluck('external_id')->all())->toBe(['cus_1'])
        ->and($plan->amount_cents)->toBe(2_500)
        ->and($plan->currency)->toBe('USD')
        ->and($plan->frequency)->toBe(RecurringFrequency::Monthly)
        ->and($plan->status)->toBe(RecurringPlanStatus::Active)
        ->and($plan->payment_method)->toBe(PaymentMethod::Card)
        ->and($plan->processor)->toBe('stripe')
        ->and($plan->processor_subscription_id)->toBe('sub_1')
        ->and($plan->started_on->toDateString())->toBe('2026-12-10')
        ->and($plan->next_charge_on?->toDateString())->toBe('2027-01-10')
        ->and($plan->fund_id)->toBe($fund->id)
        ->and($plan->campaign_id)->toBe($campaign->id)
        ->and($gift->status)->toBe(GiftStatus::Posted)
        ->and($gift->recurring_plan_id)->toBe($plan->id)
        ->and($gift->donor_id)->toBe($plan->constituent_id)
        ->and($gift->amount_cents)->toBe(2_500)
        ->and($gift->payment_method)->toBe(PaymentMethod::Card)
        ->and($gift->gift_date->toDateString())->toBe('2026-12-10')
        ->and($gift->processor_payment_id)->toBe('in_1')
        ->and($gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))
        ->toBe(['fund_id' => $fund->id, 'campaign_id' => $campaign->id, 'amount_cents' => 2_500])
        ->and($gift->externalReferences()->pluck('external_id')->all())->toBe(['pi_5'])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $25.00 monthly gift from Ada Lovelace to Scholarship Fund.')
        ->and($stripe->sent())->toBe(['GET /v1/subscriptions/sub_1']);
});

it('posts each later invoice as a gift of the same plan', function () {
    connectStripeWithSubscription();
    $plan = adasPlan();

    stripeSends('invoice.paid', StripeEvents::invoice(['id' => 'in_2']), 'evt_2')->assertJson(['status' => 'processed']);
    stripeSends('invoice.paid', StripeEvents::invoice(['id' => 'in_3']), 'evt_3')->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->count())->toBe(1)
        ->and(Constituent::query()->count())->toBe(1)
        ->and($plan->gifts()->orderBy('id')->pluck('processor_payment_id')->all())->toBe(['in_2', 'in_3'])
        ->and($plan->gifts()->sum('amount_cents'))->toEqual(5_000)
        ->and($plan->refresh()->next_charge_on?->toDateString())->toBe('2027-01-10');
});

it('posts an invoice once when a second event reports it', function () {
    connectStripeWithSubscription();
    adasPlan();

    stripeSends('invoice.paid', StripeEvents::invoice(), 'evt_1')->assertJson(['status' => 'processed']);

    stripeSends('invoice.paid', StripeEvents::invoice(), 'evt_2')
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(Gift::query()->count())->toBe(1);
});

it('records the amount that was paid, which may differ from the plan', function () {
    connectStripeWithSubscription();
    $plan = adasPlan();

    stripeSends('invoice.paid', StripeEvents::invoice(['amount_paid' => 4_000]))->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->amount_cents)->toBe(4_000)
        ->and($plan->refresh()->amount_cents)->toBe(2_500);
});

it('gives to the default fund, and says so, when the fund of the plan has been archived', function () {
    connectStripeWithSubscription();
    $default = defaultFund('General Fund');
    $plan = adasPlan([
        'fund_id' => Fund::factory()->archived()->create(['name' => 'Capital Campaign']),
        'campaign_id' => Campaign::factory()->archived()->create(),
    ]);

    stripeSends('invoice.paid', StripeEvents::invoice())->assertJson(['status' => 'processed']);

    expect($plan->gifts()->sole()->designations()->sole()->only(['fund_id', 'campaign_id']))
        ->toBe(['fund_id' => $default->id, 'campaign_id' => null])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe(
            'Recorded a $25.00 monthly gift from Ada Lovelace to General Fund. The plan names no fund that is in use, so the default fund was used.',
        );
});

it('clears a failure when the next payment succeeds', function () {
    connectStripeWithSubscription();
    $plan = adasPlan(['status' => RecurringPlanStatus::PastDue, 'failure_count' => 2, 'last_failed_at' => '2026-12-08 09:00:00', 'last_failure_reason' => 'card_declined']);

    expect(plansNeedingStewardship())->toHaveCount(1);

    stripeSends('invoice.paid', StripeEvents::invoice())->assertJson(['status' => 'processed']);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Active)
        ->and($plan->failure_count)->toBe(0)
        ->and($plan->last_failed_at)->toBeNull()
        ->and($plan->last_failure_reason)->toBeNull()
        ->and(plansNeedingStewardship())->toBe([]);
});

it('records a late payment for a canceled plan and leaves the plan canceled', function () {
    connectStripeWithSubscription();
    $plan = adasPlan(['status' => RecurringPlanStatus::Canceled, 'canceled_at' => '2026-12-01 09:00:00', 'next_charge_on' => null]);

    stripeSends('invoice.paid', StripeEvents::invoice())->assertJson(['status' => 'processed']);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Canceled)
        ->and($plan->gifts()->count())->toBe(1);
});

it('understands a subscription invoice in the shape earlier API versions send', function () {
    connectStripeWithSubscription();
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice([
        'parent' => null,
        'subscription' => 'sub_1',
        'subscription_details' => ['metadata' => []],
        'payment_intent' => 'pi_5',
        'charge' => 'ch_5',
        'lines' => ['object' => 'list', 'data' => [[
            'id' => 'il_1',
            'amount' => 2_500,
            'period' => ['start' => StripeEvents::OCCURRED_AT, 'end' => StripeEvents::OCCURRED_AT + 365 * 86_400],
            'price' => ['id' => 'price_1', 'recurring' => ['interval' => 'year', 'interval_count' => 1]],
        ]]],
    ]))->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($plan->processor_subscription_id)->toBe('sub_1')
        ->and($plan->frequency)->toBe(RecurringFrequency::Annual)
        ->and(Gift::query()->sole()->externalReferences()->orderBy('id')->pluck('external_id')->all())->toBe(['pi_5', 'ch_5']);
});

it('reads how often a plan recurs from the period the invoice covers', function (int $days, RecurringFrequency $expected) {
    connectStripeWithSubscription();
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice([
        'lines' => ['object' => 'list', 'data' => [[
            'id' => 'il_1',
            'amount' => 2_500,
            'period' => ['start' => StripeEvents::OCCURRED_AT, 'end' => StripeEvents::OCCURRED_AT + $days * 86_400],
        ]]],
    ]))->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->frequency)->toBe($expected);
})->with([
    'a week' => [7, RecurringFrequency::Weekly],
    'a short month' => [28, RecurringFrequency::Monthly],
    'a quarter' => [92, RecurringFrequency::Quarterly],
    'a year' => [365, RecurringFrequency::Annual],
]);

it('asks Stripe nothing about a subscription charge that could only be made by bank debit, and records it as ACH', function () {
    $stripe = connectStripe();
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice(['payment_settings' => ['payment_method_types' => ['us_bank_account']]]))
        ->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->payment_method)->toBe(PaymentMethod::Ach)
        ->and(Gift::query()->sole()->payment_method)->toBe(PaymentMethod::Ach)
        ->and($stripe->sent())->toBe([]);
});

it('records a subscription charge by the method it was paid with, whatever else the invoice allowed', function (?array $allowed, string $used, PaymentMethod $expected) {
    $stripe = invoicePaidBy(connectStripeWithSubscription(), $used);
    $forTheCard = ['method' => 'GET', 'path' => '/v1/subscriptions/sub_1', 'params' => ['expand' => ['default_payment_method', 'customer.invoice_settings.default_payment_method']]];
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice(['payment_settings' => ['payment_method_types' => $allowed]]))
        ->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->payment_method)->toBe($expected)
        ->and(Gift::query()->sole()->payment_method)->toBe($expected)
        ->and($stripe->requests)->toBe([
            ['method' => 'GET', 'path' => '/v1/invoice_payments', 'params' => ['invoice' => 'in_1', 'status' => 'paid', 'limit' => 1]],
            ['method' => 'GET', 'path' => '/v1/payment_intents/pi_1', 'params' => ['expand' => ['latest_charge']]],
            ...($expected === PaymentMethod::Card ? [$forTheCard] : []),
        ]);
})->with([
    'a card, where a bank account was allowed too' => [['card', 'us_bank_account'], 'card', PaymentMethod::Card],
    'a bank account, where a card was allowed too' => [['card', 'us_bank_account'], 'us_bank_account', PaymentMethod::Ach],
    'a bank account, where Stripe chose what to allow' => [null, 'us_bank_account', PaymentMethod::Ach],
]);

it('follows a donor who moves a plan from a card to a bank account', function () {
    invoicePaidBy(connectStripeWithSubscription(), 'us_bank_account');
    $plan = adasPlan(['payment_method' => PaymentMethod::Card]);

    stripeSends('invoice.paid', StripeEvents::invoice(['payment_settings' => ['payment_method_types' => ['card', 'us_bank_account']]]))
        ->assertJson(['status' => 'processed']);

    expect($plan->refresh()->payment_method)->toBe(PaymentMethod::Ach)
        ->and($plan->gifts()->sole()->payment_method)->toBe(PaymentMethod::Ach);
});

it('reads how an invoice was paid from the payment the invoice names', function (array $invoice, string $request, array $answer) {
    $stripe = connectStripe()->respond($request, $answer);
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice(['payment_settings' => ['payment_method_types' => null], ...$invoice]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe(PaymentMethod::Ach)
        ->and($stripe->sent())->toBe([$request]);
})->with([
    'a charge, in the shape earlier API versions send' => [
        ['payment_intent' => 'pi_5', 'charge' => 'ch_5'],
        'GET /v1/charges/ch_5',
        StripeEvents::charge(['id' => 'ch_5', 'payment_method_details' => ['type' => 'us_bank_account']]),
    ],
    'a payment intent, among the payments it lists' => [
        ['payments' => ['object' => 'list', 'data' => [['id' => 'inpay_1', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_5']]]]],
        'GET /v1/payment_intents/pi_5',
        StripeEvents::paymentIntent([
            'id' => 'pi_5',
            'latest_charge' => StripeEvents::charge(['payment_method_details' => ['type' => 'us_bank_account']]),
        ]),
    ],
]);

it('keeps to the method of the plan when Stripe has no charge to show for an invoice', function (Closure $arrange, PaymentMethod $expected) {
    $stripe = connectStripe()->respondWithList('GET /v1/invoice_payments');
    $arrange();

    stripeSends('invoice.paid', StripeEvents::invoice(['payment_settings' => ['payment_method_types' => null]]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->payment_method)->toBe($expected)
        ->and(RecurringPlan::query()->sole()->payment_method)->toBe($expected)
        ->and($stripe->sent())->toBe(['GET /v1/invoice_payments']);
})->with([
    'a plan paid by bank debit' => [fn () => adasPlan(['payment_method' => PaymentMethod::Ach]), PaymentMethod::Ach],
    'a new plan, taken for a card' => [fn () => defaultFund(), PaymentMethod::Card],
]);

it('records nothing for an invoice that is not a paid subscription charge', function (array $invoice, string $reason) {
    connectStripeWithSubscription();
    defaultFund();

    stripeSends('invoice.paid', StripeEvents::invoice($invoice))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(Gift::query()->count())->toBe(0)
        ->and(RecurringPlan::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe($reason);
})->with([
    'a one-off invoice' => [['parent' => null], 'Not a subscription invoice. A one-time payment is recorded from the payment itself.'],
    'a free trial' => [['amount_paid' => 0], 'No payment was taken.'],
]);

it('marks the plan past due, and puts it in the stewardship queue, while Stripe will try the payment again', function () {
    connectStripeWithSubscription()->respondWithList('GET /v1/invoice_payments');
    $plan = adasPlan();

    expect(plansNeedingStewardship())->toBe([]);

    stripeSends('invoice.payment_failed', StripeEvents::invoice([
        'status' => 'open',
        'amount_paid' => 0,
        'attempt_count' => 1,
        // 13 December 2026, 15:00 UTC.
        'next_payment_attempt' => StripeEvents::OCCURRED_AT + 3 * 86_400,
    ]))
        ->assertOk()
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::PastDue)
        ->and($plan->failure_count)->toBe(1)
        ->and($plan->last_failed_at?->toDateTimeString())->toBe('2026-12-10 15:00:00')
        ->and($plan->last_failure_reason)->toBe('Next attempt on Dec 13, 2026')
        ->and(Gift::query()->count())->toBe(0)
        ->and(plansNeedingStewardship())->toBe([['Monthly gift is past due', 'Next attempt on Dec 13, 2026 · 1 failed attempt']])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('A payment from Ada Lovelace failed. The plan is past due.');
});

it('marks the plan failed once Stripe has given up', function () {
    connectStripeWithSubscription()->respondWithList('GET /v1/invoice_payments');
    $plan = adasPlan(['status' => RecurringPlanStatus::PastDue, 'failure_count' => 3]);

    stripeSends('invoice.payment_failed', StripeEvents::invoice(['status' => 'open', 'amount_paid' => 0, 'attempt_count' => 4, 'next_payment_attempt' => null]))
        ->assertJson(['status' => 'processed']);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Failed)
        ->and($plan->failure_count)->toBe(4)
        ->and(plansNeedingStewardship())->toBe([['Monthly gift payment failed', 'No further attempts are scheduled · 4 failed attempts']])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('A payment from Ada Lovelace failed, and no further attempt is scheduled for that payment.');
});

it('leaves a failure that arrives after its charge was paid', function () {
    connectStripeWithSubscription()->respondWithList('GET /v1/invoice_payments');
    $plan = adasPlan();

    stripeSends('invoice.paid', StripeEvents::invoice(), 'evt_2')->assertJson(['status' => 'processed']);

    stripeSends('invoice.payment_failed', StripeEvents::invoice(['attempt_count' => 1, 'next_payment_attempt' => StripeEvents::OCCURRED_AT + 3 * 86_400]), 'evt_1')
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Active)
        ->and($plan->failure_count)->toBe(0)
        ->and(plansNeedingStewardship())->toBe([])
        ->and(PaymentWebhookEvent::query()->where('external_event_id', 'evt_1')->sole()->summary)->toBe('This charge has since been paid.');
});

it('leaves a failed payment that has no plan to mark', function (Closure $arrange, array $invoice, string $reason) {
    connectStripeWithSubscription()->respondWithList('GET /v1/invoice_payments');
    $arrange();

    stripeSends('invoice.payment_failed', StripeEvents::invoice(['status' => 'open', 'amount_paid' => 0, ...$invoice]))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(PaymentWebhookEvent::query()->sole()->summary)->toBe($reason)
        ->and(plansNeedingStewardship())->toBe([]);
})->with([
    'a subscription with no plan on record' => [fn () => null, [], 'No recurring plan is on record for this subscription.'],
    'a one-off invoice' => [fn () => adasPlan(), ['parent' => null], 'Not a subscription invoice.'],
    'a plan that is canceled' => [
        fn () => adasPlan(['status' => RecurringPlanStatus::Canceled, 'canceled_at' => '2026-12-01 09:00:00']),
        [],
        'The plan is already canceled.',
    ],
]);

it('follows a subscription that changes', function (array $subscription, array $expected) {
    connectStripeWithSubscription();
    $plan = adasPlan();

    stripeSends('customer.subscription.updated', StripeEvents::subscription($subscription))
        ->assertExactJson(['received' => true, 'status' => 'processed', 'duplicate' => false]);

    expect($plan->refresh()->only(array_keys($expected)))->toEqual($expected);
})->with([
    'past due' => [['status' => 'past_due'], ['status' => RecurringPlanStatus::PastDue]],
    'unpaid' => [['status' => 'unpaid'], ['status' => RecurringPlanStatus::Failed]],
    'collection paused' => [['pause_collection' => ['behavior' => 'void']], ['status' => RecurringPlanStatus::Paused]],
    'paused' => [['status' => 'paused'], ['status' => RecurringPlanStatus::Paused]],
    'a new amount' => [
        ['items' => ['object' => 'list', 'data' => [['quantity' => 2, 'price' => ['unit_amount' => 2_000, 'recurring' => ['interval' => 'month', 'interval_count' => 1]]]]]],
        ['status' => RecurringPlanStatus::Active, 'amount_cents' => 4_000, 'frequency' => RecurringFrequency::Monthly],
    ],
    'a new schedule' => [
        ['items' => ['object' => 'list', 'data' => [['quantity' => 1, 'price' => ['unit_amount' => 30_000, 'recurring' => ['interval' => 'year', 'interval_count' => 1]]]]]],
        ['amount_cents' => 30_000, 'frequency' => RecurringFrequency::Annual],
    ],
    'every three months' => [
        ['items' => ['object' => 'list', 'data' => [['quantity' => 1, 'price' => ['unit_amount' => 2_500, 'recurring' => ['interval' => 'month', 'interval_count' => 3]]]]]],
        ['frequency' => RecurringFrequency::Quarterly],
    ],
]);

it('moves the next charge date with the subscription', function () {
    connectStripeWithSubscription();
    $plan = adasPlan();

    stripeSends('customer.subscription.updated', StripeEvents::subscription())->assertJson(['status' => 'processed']);

    expect($plan->refresh()->next_charge_on?->toDateString())->toBe('2027-01-10');
});

it('keeps a stopped plan stopped while Stripe still reports it past due', function () {
    connectStripeWithSubscription();
    $plan = adasPlan(['status' => RecurringPlanStatus::Failed, 'failure_count' => 4, 'next_charge_on' => '2027-01-10']);

    stripeSends('customer.subscription.updated', StripeEvents::subscription(['status' => 'past_due']))
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Failed)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('The plan is already up to date.');
});

it('does not reopen a canceled plan when an earlier event arrives late', function () {
    connectStripeWithSubscription();
    $plan = adasPlan(['status' => RecurringPlanStatus::Canceled, 'canceled_at' => '2026-12-09 15:00:00', 'next_charge_on' => null]);

    stripeSends('customer.subscription.updated', StripeEvents::subscription())
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Canceled)
        ->and($plan->next_charge_on)->toBeNull()
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('The plan is already canceled.');
});

it('resumes a paused plan', function () {
    connectStripeWithSubscription();
    $plan = adasPlan(['status' => RecurringPlanStatus::Paused]);

    stripeSends('customer.subscription.resumed', StripeEvents::subscription())->assertJson(['status' => 'processed']);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Active)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe("Updated Ada Lovelace's recurring plan: active.");
});

it('cancels the plan when the subscription ends', function () {
    connectStripeWithSubscription();
    $plan = adasPlan(['status' => RecurringPlanStatus::PastDue, 'failure_count' => 2]);

    stripeSends('customer.subscription.deleted', StripeEvents::subscription([
        'status' => 'canceled',
        // 9 December 2026, 15:00 UTC.
        'canceled_at' => StripeEvents::OCCURRED_AT - 86_400,
    ]))->assertJson(['status' => 'processed']);

    expect($plan->refresh()->status)->toBe(RecurringPlanStatus::Canceled)
        ->and($plan->canceled_at?->toDateTimeString())->toBe('2026-12-09 15:00:00')
        ->and($plan->next_charge_on)->toBeNull()
        ->and(plansNeedingStewardship())->toBe([])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe("Updated Ada Lovelace's recurring plan: canceled.");
});

it('leaves a subscription it has no plan for until its first payment', function () {
    connectStripeWithSubscription();

    stripeSends('customer.subscription.updated', StripeEvents::subscription())
        ->assertExactJson(['received' => true, 'status' => 'skipped', 'duplicate' => false]);

    expect(RecurringPlan::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)
        ->toBe('No recurring plan is on record for this subscription yet. It is created with its first payment.');
});
