<?php

declare(strict_types=1);

use App\Actions\Payments\RetryWebhookEventAction;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\WebhookEventStatus;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GivingPage;
use App\Models\OrganizationSetting;
use App\Models\PaymentWebhookEvent;
use App\Models\RecurringPlan;
use App\Services\Organization\OrganizationSettingsService;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Services\FailureReasons;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;

/*
 * A recurring gift through Authorize.net: a first payment on its payment
 * page, and then a subscription, started when that payment is reported,
 * which charges the card Authorize.net keeps. These tests follow the
 * payment, the subscription, and each of its charges into the plan.
 */

beforeEach(function () {
    $this->authorizeNet = FakeAuthorizeNet::install($this)->recurringBilling();
    $this->general = defaultFund('General Fund');
});

afterEach(function () {
    expect($this->authorizeNet->unprepared())->toBe([]);
});

/**
 * A recurring gift whose first payment has been reported: the checkout,
 * with its subscription at Authorize.net and its plan on file.
 */
function authorizeNetPlan(FakeAuthorizeNet $authorizeNet, RecurringFrequency $frequency = RecurringFrequency::Monthly): Checkout
{
    $checkout = Checkout::factory()->recurring($frequency)->create();
    $authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);

    return $checkout->refresh();
}

/**
 * A notification of one charge the subscription made, each under an
 * identifier of its own.
 *
 * @return array<string, mixed>
 */
function authorizeNetCharge(string $transactionId): array
{
    return AuthorizeNetEvents::payment(EventInterpreter::PAID, $transactionId, notificationId: "0a1b2c3d-0000-4000-8000-{$transactionId}0");
}

it('starts a subscription when the first payment is reported, and records the payment as the plan\'s first gift', function () {
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))
        ->assertOk()
        ->assertJson(['status' => 'processed']);

    // The card is kept at Authorize.net under the checkout's reference, and a subscription charges it from a month later.
    expect($this->authorizeNet->sent())->toBe([
        'getTransactionDetailsRequest',
        'getCustomerProfileRequest',
        'createCustomerProfileFromTransactionRequest',
        'ARBCreateSubscriptionRequest',
    ])
        ->and($this->authorizeNet->profiles())->toBe([
            $checkout->reference => ['customer' => '5001', 'payment' => '6001', 'transaction' => '60123456789', 'email' => 'ada@example.org'],
        ])
        ->and($this->authorizeNet->subscriptions())->toBe(['9001' => [
            'status' => 'active',
            'amount' => '50.00',
            'length' => 1,
            'unit' => 'months',
            'startDate' => '2027-01-16',
            'totalOccurrences' => 9999,
            'name' => 'Monthly gift to Riverbend Community Fund',
            'invoiceNumber' => $checkout->reference,
            'customer' => '5001',
            'payment' => '6001',
        ]]);

    $plan = RecurringPlan::query()->sole();
    $gift = Gift::query()->sole();

    expect($plan->only(['amount_cents', 'currency', 'frequency', 'status', 'payment_method', 'processor', 'processor_subscription_id', 'fund_id']))->toBe([
        'amount_cents' => 5_000,
        'currency' => 'USD',
        'frequency' => RecurringFrequency::Monthly,
        'status' => RecurringPlanStatus::Active,
        'payment_method' => PaymentMethod::Card,
        'processor' => 'authorize_net',
        'processor_subscription_id' => '9001',
        'fund_id' => $this->general->id,
    ])
        ->and($plan->started_on->toDateString())->toBe('2026-12-16')
        ->and($plan->next_charge_on?->toDateString())->toBe('2027-01-16')
        ->and($plan->constituent->display_name)->toBe('Ada Lovelace')
        ->and($gift->only(['recurring_plan_id', 'amount_cents', 'processor', 'processor_payment_id']))->toBe([
            'recurring_plan_id' => $plan->id,
            'amount_cents' => 5_000,
            'processor' => 'authorize_net',
            'processor_payment_id' => '60123456789',
        ])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $50.00 monthly gift from Ada Lovelace to General Fund.');

    $checkout->refresh();

    expect($checkout->only(['transaction_id', 'customer_profile_id', 'payment_profile_id', 'subscription_id', 'donor', 'form_token']))->toBe([
        'transaction_id' => '60123456789',
        'customer_profile_id' => '5001',
        'payment_profile_id' => '6001',
        'subscription_id' => '9001',
        'donor' => null,
        'form_token' => null,
    ])
        ->and($checkout->subscription_starts_on?->toDateString())->toBe('2027-01-16');
});

it('asks for the subscription in the schema\'s order, for the amount as text and with no end', function () {
    $checkout = Checkout::factory()->recurring()->create(['amount_cents' => 123_456]);
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'authAmount' => '1234.56']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);

    $profile = $this->authorizeNet->asked('createCustomerProfileFromTransactionRequest');
    $asked = $this->authorizeNet->asked('ARBCreateSubscriptionRequest');

    expect($profile->text('transId'))->toBe('60123456789')
        ->and($profile->text('customer.merchantCustomerId'))->toBe($checkout->reference)
        ->and($profile->text('customer.email'))->toBe('ada@example.org')
        ->and($asked->text('subscription.name'))->toBe('Monthly gift to Riverbend Community Fund')
        ->and($asked->text('subscription.paymentSchedule.interval.length'))->toBe('1')
        ->and($asked->text('subscription.paymentSchedule.interval.unit'))->toBe('months')
        ->and($asked->text('subscription.paymentSchedule.startDate'))->toBe('2027-01-16')
        ->and($asked->text('subscription.paymentSchedule.totalOccurrences'))->toBe('9999')
        ->and($asked->text('subscription.amount'))->toBe('1234.56')
        ->and($asked->text('subscription.order.invoiceNumber'))->toBe($checkout->reference)
        ->and($asked->text('subscription.profile.customerProfileId'))->toBe('5001')
        ->and($asked->text('subscription.profile.customerPaymentProfileId'))->toBe('6001')
        // No card detail is asked for, or sent: Authorize.net charges the card it keeps.
        ->and($asked->has('subscription.payment'))->toBeFalse()
        ->and($this->authorizeNet->asked('getCustomerProfileRequest')->has('unmaskExpirationDate'))->toBeFalse()
        ->and(RecurringPlan::query()->sole()->amount_cents)->toBe(123_456);
});

it('keeps each frequency as the interval Authorize.net counts in, from one interval after the first payment', function (RecurringFrequency $frequency, string $length, string $unit, string $startsOn) {
    $checkout = authorizeNetPlan($this->authorizeNet, $frequency);
    $asked = $this->authorizeNet->asked('ARBCreateSubscriptionRequest');

    expect($asked->text('subscription.paymentSchedule.interval.length'))->toBe($length)
        ->and($asked->text('subscription.paymentSchedule.interval.unit'))->toBe($unit)
        ->and($asked->text('subscription.paymentSchedule.startDate'))->toBe($startsOn)
        ->and(RecurringPlan::query()->sole()->frequency)->toBe($frequency)
        ->and(RecurringPlan::query()->sole()->next_charge_on?->toDateString())->toBe($startsOn)
        ->and($checkout->subscription_starts_on?->toDateString())->toBe($startsOn);
})->with([
    'weekly' => [RecurringFrequency::Weekly, '7', 'days', '2026-12-23'],
    'monthly' => [RecurringFrequency::Monthly, '1', 'months', '2027-01-16'],
    'quarterly' => [RecurringFrequency::Quarterly, '3', 'months', '2027-03-16'],
    'annual' => [RecurringFrequency::Annual, '12', 'months', '2027-12-16'],
]);

it('counts from the day the gift was paid where the organization is, and from a month\'s last day when the next has no such day', function () {
    config(['app.timezone' => 'America/Chicago']);
    $checkout = Checkout::factory()->recurring()->create();
    // The first of February in UTC, and still the last of January in Chicago.
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'submitTimeUTC' => '2027-02-01T03:30:00Z']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($plan->started_on->toDateString())->toBe('2027-01-31')
        ->and($plan->next_charge_on?->toDateString())->toBe('2027-02-28')
        ->and($this->authorizeNet->subscriptions()['9001']['startDate'])->toBe('2027-02-28');
});

it('carries a monthly gift from a giving page through Authorize.net into a plan', function () {
    config(['donoros.payments.gateway' => 'authorize_net']);
    $this->authorizeNet->hostedPage();
    OrganizationSetting::query()->sole()->forceFill(['name' => 'Riverbend Community Fund'])->save();
    app(OrganizationSettingsService::class)->forget();
    $scholarships = Fund::factory()->public()->create(['name' => 'Scholarship Fund']);
    Fund::factory()->public()->create(['name' => 'Building Fund']);
    $page = GivingPage::factory()->create(['slug' => 'spring-appeal']);

    $response = $this->post('/give/spring-appeal', [
        'frequency' => 'monthly',
        'amount' => 'other',
        'custom_amount' => '25',
        'fund_id' => $scholarships->id,
        'first_name' => 'Augusta',
        'last_name' => 'King',
        'email' => 'ada@example.org',
    ]);

    $checkout = Checkout::query()->sole();
    $response->assertRedirect(url("/authorize-net/checkout/{$checkout->reference}"));

    // The donor is told that the gift repeats before Authorize.net's page, which takes one payment and says nothing of the rest.
    $this->get("/authorize-net/checkout/{$checkout->reference}")
        ->assertOk()
        ->assertSeeInOrder(['$25.00', 'each month', 'Monthly gift to Riverbend Community Fund'])
        ->assertSee('This gift repeats. Your card is charged $25.00 today and then $25.00 each month, until you ask Riverbend Community Fund to stop.');

    $asked = $this->authorizeNet->asked('getHostedPaymentPageRequest');
    $this->authorizeNet->transaction('60123456789', [
        'invoiceNumber' => $asked->text('transactionRequest.order.invoiceNumber'),
        'authAmount' => $asked->text('transactionRequest.amount'),
    ]);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($asked->text('transactionRequest.order.description'))->toBe('Monthly gift to Riverbend Community Fund')
        ->and($plan->only(['amount_cents', 'frequency', 'fund_id', 'giving_page_id', 'processor_subscription_id']))->toBe([
            'amount_cents' => 2_500,
            'frequency' => RecurringFrequency::Monthly,
            'fund_id' => $scholarships->id,
            'giving_page_id' => $page->id,
            'processor_subscription_id' => '9001',
        ])
        ->and($plan->constituent->display_name)->toBe('Augusta King')
        ->and(Gift::query()->sole()->only(['recurring_plan_id', 'amount_cents', 'giving_page_id']))
        ->toBe(['recurring_plan_id' => $plan->id, 'amount_cents' => 2_500, 'giving_page_id' => $page->id])
        ->and($this->authorizeNet->subscriptions()['9001']['amount'])->toBe('25.00');
});

it('records each later charge of the subscription as a gift of the same plan, and says when the next falls due', function () {
    $checkout = authorizeNetPlan($this->authorizeNet);
    $calls = count($this->authorizeNet->sent());

    $this->authorizeNet
        ->transaction('60123456790', ['subscriptionId' => '9001', 'payNum' => 1, 'invoiceNumber' => $checkout->reference, 'submitTimeUTC' => '2027-01-16T10:12:00Z'])
        ->transaction('60123456791', ['subscriptionId' => '9001', 'payNum' => 2, 'invoiceNumber' => $checkout->reference, 'submitTimeUTC' => '2027-02-16T10:12:00Z', 'authAmount' => '50.00']);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($plan->next_charge_on?->toDateString())->toBe('2027-02-16')
        ->and($plan->started_on->toDateString())->toBe('2026-12-16');

    $this->authorizeNet->deliver(authorizeNetCharge('60123456791'))->assertJson(['status' => 'processed']);

    expect($plan->refresh()->next_charge_on?->toDateString())->toBe('2027-03-16')
        ->and(Gift::query()->orderBy('id')->get()->map(fn (Gift $gift): array => [$gift->processor_payment_id, $gift->gift_date->toDateString(), $gift->recurring_plan_id])->all())->toBe([
            ['60123456789', '2026-12-16', $plan->id],
            ['60123456790', '2027-01-16', $plan->id],
            ['60123456791', '2027-02-16', $plan->id],
        ])
        ->and(Constituent::query()->count())->toBe(1)
        // A later charge is read back and nothing else is asked: the subscription is already known.
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe(['getTransactionDetailsRequest', 'getTransactionDetailsRequest'])
        ->and($checkout->refresh()->transaction_id)->toBe('60123456789');
});

it('starts one subscription, however often the first payment is reported', function () {
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');

    $this->authorizeNet->deliver($notification)->assertJson(['status' => 'processed', 'duplicate' => false]);
    $this->authorizeNet->deliver($notification)->assertJson(['duplicate' => true]);

    // The same payment under another notification, as when a held payment is approved.
    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::RELEASED, '60123456789', notificationId: '0a1b2c3d-0000-4000-8000-000000000002'))
        ->assertJson(['status' => 'skipped']);

    expect($this->authorizeNet->subscriptions())->toHaveCount(1)
        ->and($this->authorizeNet->profiles())->toHaveCount(1)
        ->and(array_count_values($this->authorizeNet->sent())['ARBCreateSubscriptionRequest'])->toBe(1)
        ->and(RecurringPlan::query()->count())->toBe(1)
        ->and(Gift::query()->count())->toBe(1);
});

it('records a second payment made on the payment page as a gift of the same plan, and starts no second subscription', function () {
    $checkout = authorizeNetPlan($this->authorizeNet);
    $calls = count($this->authorizeNet->sent());

    // The donor pays again on the page they were sent to: a payment that no subscription made.
    $this->authorizeNet->transaction('60123456795', ['invoiceNumber' => $checkout->reference]);
    $this->authorizeNet->deliver(authorizeNetCharge('60123456795'))->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($this->authorizeNet->subscriptions())->toHaveCount(1)
        ->and($this->authorizeNet->profiles())->toHaveCount(1)
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe(['getTransactionDetailsRequest'])
        ->and(Gift::query()->orderBy('id')->get()->map(fn (Gift $gift): array => [$gift->processor_payment_id, $gift->recurring_plan_id])->all())->toBe([
            ['60123456789', $plan->id],
            ['60123456795', $plan->id],
        ])
        ->and($plan->next_charge_on?->toDateString())->toBe('2027-01-16')
        ->and($checkout->refresh()->subscription_id)->toBe('9001')
        ->and($checkout->transaction_id)->toBe('60123456789');
});

it('uses the subscription Authorize.net already has when the gift could not be recorded the first time', function () {
    // No fund is in use, so the core refuses the gift after the driver has started the subscription.
    $this->general->forceFill(['archived_at' => now()])->save();
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'failed']);

    $event = PaymentWebhookEvent::query()->sole();
    $checkout->refresh();

    // Nothing of the attempt is kept here, and Authorize.net has the subscription all the same.
    expect($event->error)->toBe('Choose a default fund in Settings. A payment that names no fund is recorded to it.')
        ->and(RecurringPlan::query()->count())->toBe(0)
        ->and(Gift::query()->count())->toBe(0)
        ->and($checkout->only(['transaction_id', 'subscription_id', 'customer_profile_id', 'completed_at']))
        ->toBe(['transaction_id' => null, 'subscription_id' => null, 'customer_profile_id' => null, 'completed_at' => null])
        ->and($checkout->donorEmail())->toBe('ada@example.org')
        ->and($this->authorizeNet->subscriptionIds())->toBe(['9001']);

    $calls = count($this->authorizeNet->sent());
    $this->general->forceFill(['archived_at' => null])->save();
    $this->authorizeNet->notification($notification);

    $result = app(RetryWebhookEventAction::class)->handle($event);

    expect($result->event->status)->toBe(WebhookEventStatus::Processed)
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe([
            'GET notifications/d0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70',
            'getTransactionDetailsRequest',
            'getCustomerProfileRequest',
        ])
        ->and($this->authorizeNet->subscriptionIds())->toBe(['9001'])
        ->and($this->authorizeNet->profiles())->toHaveCount(1)
        ->and(RecurringPlan::query()->sole()->processor_subscription_id)->toBe('9001')
        ->and(RecurringPlan::query()->sole()->next_charge_on?->toDateString())->toBe('2027-01-16')
        ->and($checkout->refresh()->only(['subscription_id', 'customer_profile_id', 'payment_profile_id']))
        ->toBe(['subscription_id' => '9001', 'customer_profile_id' => '5001', 'payment_profile_id' => '6001']);
});

it('waits while Authorize.net finishes keeping the card, and starts the subscription when the payment is sent again', function () {
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference])->lagging('ARBCreateSubscriptionRequest');
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');

    // Answered with an error, so that Authorize.net sends the payment again.
    $this->authorizeNet->deliver($notification)->assertStatus(500);

    expect(PaymentWebhookEvent::query()->sole()->error)
        ->toBe('Authorize.net has not finished keeping the donor\'s card, so the recurring gift could not be started yet. It is started when Authorize.net sends the payment again.')
        ->and(Gift::query()->count())->toBe(0)
        ->and(RecurringPlan::query()->count())->toBe(0)
        ->and($checkout->refresh()->isCompleted())->toBeFalse()
        ->and($this->authorizeNet->profiles())->toHaveCount(1)
        ->and($this->authorizeNet->subscriptions())->toBe([]);

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'processed']);

    expect($this->authorizeNet->profiles())->toHaveCount(1)
        ->and($this->authorizeNet->subscriptionIds())->toBe(['9001'])
        ->and(array_count_values($this->authorizeNet->sent())['createCustomerProfileFromTransactionRequest'])->toBe(1)
        ->and(RecurringPlan::query()->sole()->processor_subscription_id)->toBe('9001')
        ->and(Gift::query()->count())->toBe(1);
});

it('finds the card Authorize.net already keeps when it refuses a second profile as a duplicate', function () {
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference])->lagging('ARBCreateSubscriptionRequest');
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');
    $this->authorizeNet->deliver($notification)->assertStatus(500);

    // The profile is there, and for a moment Authorize.net does not find it.
    $this->authorizeNet->lagging('getCustomerProfileRequest');
    $calls = count($this->authorizeNet->sent());

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'processed']);

    expect(array_slice($this->authorizeNet->sent(), $calls))->toBe([
        'getTransactionDetailsRequest',
        'getCustomerProfileRequest',
        'createCustomerProfileFromTransactionRequest',
        'getCustomerProfileRequest',
        'ARBCreateSubscriptionRequest',
    ])
        ->and($this->authorizeNet->profiles())->toHaveCount(1)
        ->and($this->authorizeNet->subscriptionIds())->toBe(['9001'])
        ->and(RecurringPlan::query()->sole()->processor_subscription_id)->toBe('9001');
});

it('uses the subscription a duplicate refusal stands for, and starts no second one', function () {
    $this->general->forceFill(['archived_at' => now()])->save();
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');
    $this->authorizeNet->deliver($notification)->assertJson(['status' => 'failed']);
    $this->general->forceFill(['archived_at' => null])->save();

    // Authorize.net has the subscription, and for a moment the profile does not list it.
    $this->authorizeNet->hidingSubscriptions();
    $calls = count($this->authorizeNet->sent());

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'processed']);

    expect(array_slice($this->authorizeNet->sent(), $calls))->toBe([
        'getTransactionDetailsRequest',
        'getCustomerProfileRequest',
        'ARBCreateSubscriptionRequest',
        'getCustomerProfileRequest',
    ])
        ->and($this->authorizeNet->subscriptionIds())->toBe(['9001'])
        ->and(RecurringPlan::query()->sole()->processor_subscription_id)->toBe('9001');
});

it('says so, in words safe to show, when Authorize.net will not start the subscription', function (Closure $arrange, string $error) {
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $arrange($this->authorizeNet);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertStatus(500);

    expect(PaymentWebhookEvent::query()->sole()->error)->toBe($error)
        ->and(Gift::query()->count())->toBe(0)
        ->and(RecurringPlan::query()->count())->toBe(0)
        ->and($checkout->refresh()->isCompleted())->toBeFalse();
})->with([
    'the card cannot be kept' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->refuse('createCustomerProfileFromTransactionRequest', 'E00102', 'Customer Info is missing.'),
        'Authorize.net refused the request: Customer Info is missing (E00102).',
    ],
    'the profile cannot be looked for' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->refuse('getCustomerProfileRequest', 'E00001', 'An error occurred during processing. Please try again.'),
        'Authorize.net refused the request: An error occurred during processing. Please try again (E00001).',
    ],
    'the subscription is refused' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->refuse('ARBCreateSubscriptionRequest', 'E00017', 'Start Date must not occur before the submission date.'),
        'Authorize.net refused the request: Start Date must not occur before the submission date (E00017).',
    ],
    'the answer names no subscription' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->respond('ARBCreateSubscriptionRequest'),
        'Authorize.net did not say which subscription it started. Try again shortly.',
    ],
    'the answer does not say where the card is kept' => [
        fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->respond('createCustomerProfileFromTransactionRequest', ['customerProfileId' => '5001']),
        'Authorize.net did not say where it kept the donor\'s card. Try again shortly.',
    ],
]);

it('never reports when a card expires, which Authorize.net masks wherever it reports a payment', function () {
    $checkout = authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->transaction('60123456790', ['subscriptionId' => '9001', 'payNum' => 1, 'invoiceNumber' => $checkout->reference, 'submitTimeUTC' => '2027-01-16T10:12:00Z']);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->payment_method_expires_on)->toBeNull();
});

it('flags the plan when a charge of the subscription fails, with no further attempt and a reason of its own', function (array $transaction, string $reason) {
    $checkout = authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->transaction('60123456790', [
        'subscriptionId' => '9001',
        'payNum' => 1,
        'invoiceNumber' => $checkout->reference,
        'submitTimeUTC' => '2027-01-16T10:12:00Z',
        ...$transaction,
    ]);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertOk()->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($plan->only(['status', 'failure_count', 'last_failure_reason']))->toBe([
        'status' => RecurringPlanStatus::Failed,
        'failure_count' => 1,
        'last_failure_reason' => "{$reason}. No further attempts are scheduled",
    ])
        ->and($plan->last_failed_at?->toDateTimeString())->toBe('2027-01-16 10:12:00')
        ->and(Gift::query()->count())->toBe(1)
        ->and(PaymentWebhookEvent::query()->latest('id')->first()?->summary)->toBe('A payment from Ada Lovelace failed, and no further attempt is scheduled for that payment.');
})->with([
    'a declined card' => [['status' => 'declined', 'responseCode' => '2', 'reasonCode' => '2'], 'The card was declined'],
    'an expired card' => [['status' => 'generalError', 'responseCode' => '3', 'reasonCode' => '8'], 'The card has expired'],
    'an address that did not match' => [['status' => 'declined', 'responseCode' => '2', 'reasonCode' => '27'], 'The card details were not accepted'],
    'a kind of card the account does not take' => [['status' => 'generalError', 'responseCode' => '3', 'reasonCode' => '17'], 'This kind of card is not accepted'],
    'an error at the bank' => [['status' => 'communicationError', 'responseCode' => '3', 'reasonCode' => '19'], 'The bank could not process the payment'],
    'a code DonorOS has no words for' => [['status' => 'declined', 'responseCode' => '2', 'reasonCode' => '999'], FailureReasons::GENERAL],
    'no code at all' => [['status' => 'declined', 'responseCode' => '2', 'reasonCode' => ''], FailureReasons::GENERAL],
]);

it('makes the plan active again when the next charge is paid', function () {
    $checkout = authorizeNetPlan($this->authorizeNet);
    $charge = ['subscriptionId' => '9001', 'invoiceNumber' => $checkout->reference];
    $this->authorizeNet
        ->transaction('60123456790', [...$charge, 'payNum' => 2, 'submitTimeUTC' => '2027-02-16T10:12:00Z', 'status' => 'declined', 'responseCode' => '2', 'reasonCode' => '2'])
        ->transaction('60123456791', [...$charge, 'payNum' => 3, 'submitTimeUTC' => '2027-03-16T10:12:00Z']);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->status)->toBe(RecurringPlanStatus::Failed);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456791'))->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->only(['status', 'failure_count', 'last_failure_reason']))
        ->toBe(['status' => RecurringPlanStatus::Active, 'failure_count' => 0, 'last_failure_reason' => null])
        ->and(RecurringPlan::query()->sole()->next_charge_on?->toDateString())->toBe('2027-04-16')
        ->and(Gift::query()->count())->toBe(2);
});

it('leaves the plan alone when a card is declined that the subscription did not charge', function (Closure $arrange) {
    $checkout = $arrange($this->authorizeNet);
    $calls = count($this->authorizeNet->sent());
    $this->authorizeNet->transaction('60123456790', ['invoiceNumber' => $checkout->reference, 'status' => 'declined', 'responseCode' => '2', 'reasonCode' => '2']);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertOk()->assertJson(['status' => 'skipped']);

    expect(PaymentWebhookEvent::query()->latest('id')->first()?->summary)->toBe('Authorize.net reports this payment as declined, so there is no gift to record.')
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe(['getTransactionDetailsRequest'])
        ->and(RecurringPlan::query()->where('status', '!=', RecurringPlanStatus::Active)->count())->toBe(0)
        ->and($this->authorizeNet->subscriptions())->toHaveCount($checkout->subscription_id === null ? 0 : 1);
})->with([
    'on the payment page, before there is a subscription' => [fn () => Checkout::factory()->recurring()->create()],
    'on the payment page, by a donor who came back to it' => [fn (FakeAuthorizeNet $authorizeNet) => authorizeNetPlan($authorizeNet)],
]);

it('takes cards only for a subscription\'s charges too', function () {
    $checkout = authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->transaction('60123456790', ['subscriptionId' => '9001', 'payNum' => 1, 'invoiceNumber' => $checkout->reference, 'paidBy' => 'bank']);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertOk()->assertJson(['status' => 'failed']);

    expect(PaymentWebhookEvent::query()->latest('id')->first()?->error)
        ->toBe('Transaction 60123456790 was not paid by card. DonorOS takes cards only through Authorize.net, which does not report a bank payment that is later returned. Record the gift by hand once the payment has settled.')
        ->and(Gift::query()->count())->toBe(1);
});

it('keeps up with a subscription whose first payment could not be recorded, from the charge that arrives next', function () {
    // The first payment's event failed and was never worked again, so the checkout holds no subscription.
    $this->general->forceFill(['archived_at' => now()])->save();
    $checkout = Checkout::factory()->recurring()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $first = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');
    $this->authorizeNet->deliver($first)->assertJson(['status' => 'failed']);
    $this->general->forceFill(['archived_at' => null])->save();
    $calls = count($this->authorizeNet->sent());

    // A month later the subscription charges, and names itself.
    $this->authorizeNet->transaction('60123456790', ['subscriptionId' => '9001', 'payNum' => 1, 'invoiceNumber' => $checkout->reference, 'submitTimeUTC' => '2027-01-16T10:12:00Z']);
    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();

    expect($plan->processor_subscription_id)->toBe('9001')
        ->and($plan->constituent->display_name)->toBe('Ada Lovelace')
        ->and($plan->next_charge_on?->toDateString())->toBe('2027-02-16')
        ->and($checkout->refresh()->only(['subscription_id', 'transaction_id']))->toBe(['subscription_id' => '9001', 'transaction_id' => '60123456790'])
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe(['getTransactionDetailsRequest']);

    // The first payment is then worked again, and joins the same plan without another subscription.
    $this->authorizeNet->notification($first);
    $result = app(RetryWebhookEventAction::class)->handle(PaymentWebhookEvent::query()->oldest('id')->firstOrFail());

    expect($result->event->status)->toBe(WebhookEventStatus::Processed)
        ->and(Gift::query()->orderBy('gift_date')->pluck('recurring_plan_id', 'processor_payment_id')->all())->toBe(['60123456789' => $plan->id, '60123456790' => $plan->id])
        ->and($this->authorizeNet->subscriptionIds())->toBe(['9001'])
        ->and(RecurringPlan::query()->count())->toBe(1);
});

it('follows a subscription that Authorize.net suspends or ends, and takes each event at its word', function (string $type, RecurringPlanStatus $status, ?string $canceledAt) {
    authorizeNetPlan($this->authorizeNet);
    $calls = count($this->authorizeNet->sent());
    $notification = AuthorizeNetEvents::subscription($type, '9001');

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();
    $event = PaymentWebhookEvent::query()->latest('id')->firstOrFail();

    expect($plan->status)->toBe($status)
        ->and($plan->canceled_at?->toDateTimeString())->toBe($canceledAt)
        ->and($plan->next_charge_on?->toDateString())->toBe($canceledAt === null ? '2027-01-16' : null)
        ->and($event->external_event_id)->toBe('35e4c150-1d64-40b3-ba52-9356ebecd3c7:9001')
        ->and($event->type)->toBe($type)
        // Nothing is read back: a reading taken later could not say what happened then.
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe([]);

    $this->authorizeNet->deliver($notification)->assertJson(['duplicate' => true]);
})->with([
    'suspended, after a charge failed' => [EventInterpreter::SUSPENDED, RecurringPlanStatus::Failed, null],
    'terminated, still suspended when the next charge fell due' => [EventInterpreter::TERMINATED, RecurringPlanStatus::Canceled, '2027-02-16 10:18:27'],
    'cancelled at Authorize.net' => [EventInterpreter::CANCELLED, RecurringPlanStatus::Canceled, '2027-02-16 10:18:27'],
]);

it('does not reopen a plan that has ended', function () {
    authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::CANCELLED, '9001'))->assertJson(['status' => 'processed']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::SUSPENDED, '9001', notificationId: '35e4c150-1d64-40b3-ba52-000000000002'))
        ->assertJson(['status' => 'skipped']);

    expect(RecurringPlan::query()->sole()->status)->toBe(RecurringPlanStatus::Canceled);
});

it('brings a change of amount or schedule at Authorize.net into the plan, read back as text', function () {
    authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->subscription('9001', ['amount' => '1234.56', 'length' => 3, 'unit' => 'months']);

    // The notification's own amount is a JSON number, and is never used.
    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::UPDATED, '9001', ['amount' => 1234.5599999]))
        ->assertOk()
        ->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->only(['amount_cents', 'frequency', 'status']))->toBe([
        'amount_cents' => 123_456,
        'frequency' => RecurringFrequency::Quarterly,
        'status' => RecurringPlanStatus::Active,
    ])
        ->and($this->authorizeNet->asked('ARBGetSubscriptionRequest')?->text('subscriptionId'))->toBe('9001');
});

it('leaves whether a plan is charging to the events that say so, when a subscription is changed', function (string $reported, RecurringPlanStatus $before, RecurringPlanStatus $after) {
    authorizeNetPlan($this->authorizeNet);

    if ($before === RecurringPlanStatus::Failed) {
        $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::SUSPENDED, '9001', notificationId: '35e4c150-1d64-40b3-ba52-000000000003'));
    }

    $this->authorizeNet->subscription('9001', ['status' => $reported, 'amount' => '60.00']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::UPDATED, '9001'))->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->status)->toBe($after)
        ->and(RecurringPlan::query()->sole()->amount_cents)->toBe($after === RecurringPlanStatus::Canceled ? 5_000 : 6_000);
})->with([
    'still reported active, after it was suspended' => ['active', RecurringPlanStatus::Failed, RecurringPlanStatus::Failed],
    'reported suspended, before the event that says so' => ['suspended', RecurringPlanStatus::Active, RecurringPlanStatus::Active],
    'reported canceled' => ['canceled', RecurringPlanStatus::Active, RecurringPlanStatus::Canceled],
    'reported terminated' => ['terminated', RecurringPlanStatus::Failed, RecurringPlanStatus::Canceled],
    'reported expired' => ['expired', RecurringPlanStatus::Active, RecurringPlanStatus::Canceled],
]);

it('refuses a changed amount it cannot read as whole cents, and keeps the plan as it was', function () {
    authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->subscription('9001', ['amount' => '19.995']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::UPDATED, '9001'))->assertOk()->assertJson(['status' => 'failed']);

    expect(PaymentWebhookEvent::query()->latest('id')->first()?->error)
        ->toBe('Authorize.net gave an amount with a fraction of a cent for subscription 9001. Check the subscription at Authorize.net.')
        ->and(RecurringPlan::query()->sole()->amount_cents)->toBe(5_000);
});

it('keeps an interval DonorOS has no name for out of the plan', function () {
    authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->subscription('9001', ['amount' => '55.00', 'length' => 45, 'unit' => 'days']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription(EventInterpreter::UPDATED, '9001'))->assertJson(['status' => 'processed']);

    expect(RecurringPlan::query()->sole()->only(['amount_cents', 'frequency']))->toBe(['amount_cents' => 5_500, 'frequency' => RecurringFrequency::Monthly]);
});

it('leaves alone a subscription DonorOS did not start, and asks Authorize.net nothing about it', function (string $type) {
    authorizeNetPlan($this->authorizeNet);
    $calls = count($this->authorizeNet->sent());

    $this->authorizeNet->deliver(AuthorizeNetEvents::subscription($type, '7777'))->assertOk()->assertJson(['status' => 'skipped']);

    expect(PaymentWebhookEvent::query()->latest('id')->first()?->summary)->toBe('DonorOS did not start this subscription.')
        ->and(array_slice($this->authorizeNet->sent(), $calls))->toBe([])
        ->and(RecurringPlan::query()->sole()->status)->toBe(RecurringPlanStatus::Active);
})->with([
    EventInterpreter::SUSPENDED,
    EventInterpreter::TERMINATED,
    EventInterpreter::CANCELLED,
    EventInterpreter::UPDATED,
]);

it('leaves alone a charge of a subscription DonorOS did not start', function () {
    authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->transaction('60123456790', ['subscriptionId' => '7777', 'payNum' => 4, 'invoiceNumber' => 'INV-2027-0042']);

    $this->authorizeNet->deliver(authorizeNetCharge('60123456790'))->assertJson(['status' => 'skipped']);

    expect(PaymentWebhookEvent::query()->latest('id')->first()?->summary)->toBe('DonorOS did not start this payment.')
        ->and(Gift::query()->count())->toBe(1);
});

it('works a failed subscription event again by reading back what kind it was', function () {
    authorizeNetPlan($this->authorizeNet);
    $this->authorizeNet->subscription('9001', ['amount' => '19.995']);
    $notification = AuthorizeNetEvents::subscription(EventInterpreter::UPDATED, '9001');
    $this->authorizeNet->deliver($notification)->assertJson(['status' => 'failed']);

    $this->authorizeNet->subscription('9001', ['amount' => '19.99'])->notification($notification);

    $result = app(RetryWebhookEventAction::class)->handle(PaymentWebhookEvent::query()->latest('id')->firstOrFail());

    expect($result->event->status)->toBe(WebhookEventStatus::Processed)
        ->and(RecurringPlan::query()->sole()->amount_cents)->toBe(1_999);
});
