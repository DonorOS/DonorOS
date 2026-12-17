<?php

declare(strict_types=1);

use App\Actions\Payments\RetryWebhookEventAction;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Enums\ReversalReason;
use App\Enums\WebhookEventStatus;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\OrganizationSetting;
use App\Models\PaymentWebhookEvent;
use App\Models\RecurringPlan;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\FakeGateway;
use Tests\Fixtures\Payments\NorthwindEvents;

/*
 * What the core does with each notification a gateway can report, shown
 * through Northwind Pay, a gateway that is not Stripe and whose events are
 * shaped like no other provider's. A rule proven here holds for a driver
 * that an extension adds.
 */

/**
 * Grace Hopper's recurring plan, as the first charge of subscription nws_1
 * created it.
 */
function northwindPlan(): RecurringPlan
{
    return RecurringPlan::query()->where('processor', 'northwind')->where('processor_subscription_id', 'nws_1')->sole();
}

/**
 * What the last event Northwind Pay delivered came to.
 */
function lastNorthwindEvent(): PaymentWebhookEvent
{
    return PaymentWebhookEvent::query()->where('provider', 'northwind')->orderByDesc('id')->firstOrFail();
}

/**
 * The reversals of a gift, oldest first, as amount, reason, and the
 * identifier each is recorded under.
 *
 * @return list<array{int, ReversalReason|null, string|null}>
 */
function northwindReversalsOf(Gift $gift): array
{
    return $gift->reversals()->orderBy('id')->get()
        ->map(fn (Gift $reversal): array => [$reversal->amount_cents, $reversal->reversal_reason, $reversal->processor_payment_id])
        ->all();
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->general = defaultFund('General Fund');
    $this->northwind = chooseNorthwind();
});

describe('a payment', function () {
    it('is posted to the fund and campaign it names, by the method it was made with', function () {
        $scholarships = Fund::factory()->create(['name' => 'Scholarship Fund']);
        $spring = Campaign::factory()->create(['name' => 'Spring Appeal']);

        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment([
            'fund_id' => $scholarships->id,
            'campaign_id' => $spring->id,
            'method' => 'ach',
        ]))->assertOk()->assertJson(['status' => 'processed']);

        $gift = Gift::query()->sole();

        expect($gift->status)->toBe(GiftStatus::Posted)
            ->and($gift->payment_method)->toBe(PaymentMethod::Ach)
            ->and($gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))
            ->toBe(['fund_id' => $scholarships->id, 'campaign_id' => $spring->id, 'amount_cents' => 7_500])
            ->and($gift->donor->externalReferences()->pluck('external_id', 'source')->all())->toBe(['northwind' => 'nwcus_1'])
            ->and(lastNorthwindEvent()->summary)->toBe('Recorded a $75.00 gift from Grace Hopper to Scholarship Fund.');
    });

    it('is recorded once when two different events report it', function () {
        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment())->assertJson(['status' => 'processed']);
        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment(), 'nwe_2')->assertJson(['status' => 'skipped']);

        expect(Gift::query()->count())->toBe(1)
            ->and(lastNorthwindEvent()->summary)->toBe('Already recorded as gift '.Gift::query()->sole()->id.'.');
    });

    it('goes to the donor who already holds the gateway\'s customer identifier', function () {
        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment());
        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment([
            'payment_id' => 'nwp_2',
            'email' => 'grace.hopper@example.com',
            'name' => 'G. M. Hopper',
        ]), 'nwe_2')->assertJson(['status' => 'processed']);

        expect(Constituent::query()->count())->toBe(1)
            ->and(Gift::query()->pluck('donor_id')->unique()->count())->toBe(1)
            ->and(Constituent::query()->sole()->display_name)->toBe('Grace Hopper');
    });
});

describe('a subscription charge that was paid', function () {
    it('creates the recurring plan with its first charge, and posts the charge as a gift of the plan', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment())
            ->assertOk()
            ->assertJson(['status' => 'processed']);

        $plan = northwindPlan();
        $gift = Gift::query()->sole();

        expect($plan->only(['amount_cents', 'currency', 'frequency', 'status', 'payment_method', 'fund_id', 'failure_count']))->toBe([
            'amount_cents' => 3_000,
            'currency' => 'USD',
            'frequency' => RecurringFrequency::Monthly,
            'status' => RecurringPlanStatus::Active,
            'payment_method' => PaymentMethod::Card,
            'fund_id' => $this->general->id,
            'failure_count' => 0,
        ])
            ->and($plan->started_on->toDateString())->toBe('2026-12-10')
            ->and($plan->next_charge_on->toDateString())->toBe('2027-01-10')
            ->and($plan->constituent->display_name)->toBe('Grace Hopper')
            ->and($gift->only(['amount_cents', 'processor', 'processor_payment_id', 'recurring_plan_id', 'status']))->toBe([
                'amount_cents' => 3_000,
                'processor' => 'northwind',
                'processor_payment_id' => 'nwi_1',
                'recurring_plan_id' => $plan->id,
                'status' => GiftStatus::Posted,
            ])
            ->and($gift->donor_id)->toBe($plan->constituent_id)
            ->and(lastNorthwindEvent()->summary)->toBe('Recorded a $30.00 monthly gift from Grace Hopper to General Fund.');
    });

    it('posts each later charge to the same plan, and no charge twice', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment());
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment([
            'payment_id' => 'nwi_2',
            'next_charge_on' => '2027-02-10',
        ]), 'nwe_2', created: '2027-01-10T15:00:00Z')->assertJson(['status' => 'processed']);
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_3')
            ->assertJson(['status' => 'skipped']);

        $plan = northwindPlan();

        expect(RecurringPlan::query()->count())->toBe(1)
            ->and($plan->next_charge_on->toDateString())->toBe('2027-02-10')
            ->and($plan->gifts()->orderBy('id')->get()->map(fn (Gift $gift): array => [$gift->processor_payment_id, $gift->gift_date->toDateString()])->all())
            ->toBe([['nwi_1', '2026-12-10'], ['nwi_2', '2027-01-10']]);
    });

    it('keeps the method of the plan when the gateway does not say how a charge was paid', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['method' => 'ach']));
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_2');

        expect(northwindPlan()->payment_method)->toBe(PaymentMethod::Ach)
            ->and(Gift::query()->pluck('payment_method')->all())->toBe([PaymentMethod::Ach, PaymentMethod::Ach]);
    });

    it('gives to the default fund once the plan\'s own fund is archived', function () {
        $scholarships = Fund::factory()->create(['name' => 'Scholarship Fund']);
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['fund_id' => $scholarships->id]));
        $scholarships->forceFill(['archived_at' => now()])->save();

        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(Gift::query()->where('processor_payment_id', 'nwi_2')->sole()->designations()->sole()->fund_id)->toBe($this->general->id)
            ->and(lastNorthwindEvent()->summary)->toContain('The plan names no fund that is in use, so the default fund was used.');
    });
});

describe('the card a subscription charges', function () {
    it('is kept by the month it expires, as that month\'s last day', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['card_expires' => '2027-03']));

        expect(northwindPlan()->payment_method_expires_on->toDateString())->toBe('2027-03-31');
    });

    it('follows the latest month a paid charge reports, and stays as it is when a charge reports none', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['card_expires' => '2027-03']));
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_2');

        expect(northwindPlan()->payment_method_expires_on->toDateString())->toBe('2027-03-31');

        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_3', 'card_expires' => '2028-02']), 'nwe_3');

        expect(northwindPlan()->payment_method_expires_on->toDateString())->toBe('2028-02-29');
    });

    it('follows a subscription that changes to a newer card', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['card_expires' => '2027-03']));

        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['card_expires' => '2029-11']), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->payment_method_expires_on->toDateString())->toBe('2029-11-30');
    });

    it('has no expiry once a charge is paid another way', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['card_expires' => '2027-03']));

        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2', 'method' => 'ach']), 'nwe_2');

        expect(northwindPlan()->only(['payment_method', 'payment_method_expires_on']))->toBe([
            'payment_method' => PaymentMethod::Ach,
            'payment_method_expires_on' => null,
        ]);
    });

    it('is given no expiry while the plan is not paid by card', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['method' => 'ach', 'card_expires' => '2027-03']));
        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['amount_cents' => 4_500, 'card_expires' => '2029-11']), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->only(['amount_cents', 'payment_method_expires_on']))->toBe([
            'amount_cents' => 4_500,
            'payment_method_expires_on' => null,
        ]);
    });
});

describe('a subscription charge that failed', function () {
    beforeEach(function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment());
    });

    it('marks the plan by whether the gateway will try again', function (?string $nextAttemptAt, RecurringPlanStatus $status, string $reason, string $summary) {
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment([
            'attempt' => 2,
            'next_attempt_at' => $nextAttemptAt,
        ]), 'nwe_2', created: '2027-01-10T15:00:00Z')->assertOk()->assertJson(['status' => 'processed']);

        $plan = northwindPlan();

        expect($plan->status)->toBe($status)
            ->and($plan->failure_count)->toBe(2)
            ->and($plan->last_failed_at->toDateTimeString())->toBe('2027-01-10 15:00:00')
            ->and($plan->last_failure_reason)->toBe($reason)
            ->and(Gift::query()->count())->toBe(1)
            ->and(lastNorthwindEvent()->summary)->toBe($summary);
    })->with([
        'past due while it will' => [
            '2027-01-13T15:00:00Z',
            RecurringPlanStatus::PastDue,
            'Next attempt on Jan 13, 2027',
            'A payment from Grace Hopper failed. The plan is past due.',
        ],
        'failed once it will not' => [
            null,
            RecurringPlanStatus::Failed,
            'No further attempts are scheduled',
            'A payment from Grace Hopper failed, and no further attempt is scheduled for that payment.',
        ],
    ]);

    it('keeps why the charge failed, as the driver put it, before what happens next', function (string $given, string $kept) {
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(['reason' => $given]), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->last_failure_reason)->toBe($kept);
    })->with([
        'a few words' => ['Insufficient funds', 'Insufficient funds. Next attempt on Jan 13, 2027'],
        'a sentence over several lines' => ["The card\r\n  has\texpired. ", 'The card has expired. Next attempt on Jan 13, 2027'],
        'more than a line holds' => [str_repeat('Declined by the bank ', 8), rtrim(mb_substr(str_repeat('Declined by the bank ', 8), 0, 120)).'. Next attempt on Jan 13, 2027'],
        'characters that are not text' => ["Declined\u{0000}\u{0007} by\u{200B} the bank", 'Declined by the bank. Next attempt on Jan 13, 2027'],
    ]);

    it('keeps no reason that could hold an account number, or that says nothing', function (string $given) {
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(['reason' => $given]), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->last_failure_reason)->toBe('Next attempt on Jan 13, 2027');
    })->with([
        'a card number' => ['The card 4242 4242 4242 4242 was declined'],
        'a bank account number' => ['Account 000123456789 is closed'],
        'eight digits, however they are spaced' => ['Declined: 12-34 56/78'],
        'nothing but space' => ["  \n "],
        'nothing but a full stop' => ['.'],
    ]);

    it('is cleared when the same charge is paid on a later attempt', function () {
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(), 'nwe_2');
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_3')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->only(['status', 'failure_count', 'last_failed_at', 'last_failure_reason']))->toBe([
            'status' => RecurringPlanStatus::Active,
            'failure_count' => 0,
            'last_failed_at' => null,
            'last_failure_reason' => null,
        ]);
    });

    it('changes nothing when it is reported after the same charge was paid', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_2');

        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(), 'nwe_3')
            ->assertOk()
            ->assertJson(['status' => 'skipped']);

        expect(northwindPlan()->status)->toBe(RecurringPlanStatus::Active)
            ->and(lastNorthwindEvent()->summary)->toBe('This charge has since been paid.');
    });

    it('is set aside when no plan is on record for its subscription', function () {
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(['subscription_id' => 'nws_9']), 'nwe_2')
            ->assertOk()
            ->assertJson(['status' => 'skipped']);

        expect(northwindPlan()->status)->toBe(RecurringPlanStatus::Active)
            ->and(lastNorthwindEvent()->summary)->toBe('No recurring plan is on record for this subscription.');
    });
});

describe('a subscription that changed', function () {
    beforeEach(function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment());
    });

    it('brings the plan\'s amount, schedule, and next charge with it, and leaves what it does not mention', function () {
        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription([
            'amount_cents' => 4_500,
            'frequency' => 'quarterly',
            'next_charge_on' => '2027-03-10',
        ]), 'nwe_2')->assertOk()->assertJson(['status' => 'processed']);

        $plan = northwindPlan();

        expect($plan->only(['amount_cents', 'frequency', 'status']))->toBe([
            'amount_cents' => 4_500,
            'frequency' => RecurringFrequency::Quarterly,
            'status' => RecurringPlanStatus::Active,
        ])
            ->and($plan->next_charge_on->toDateString())->toBe('2027-03-10')
            ->and(Gift::query()->sole()->amount_cents)->toBe(3_000);
    });

    it('pauses the plan and starts it again', function () {
        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['status' => 'paused']), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->status)->toBe(RecurringPlanStatus::Paused);

        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['status' => 'active']), 'nwe_3')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->status)->toBe(RecurringPlanStatus::Active);
    });

    it('cancels the plan, which no later event reopens', function () {
        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription([
            'status' => 'canceled',
            'canceled_at' => '2026-12-11T09:30:00Z',
        ]), 'nwe_2')->assertJson(['status' => 'processed']);

        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['status' => 'active']), 'nwe_3')
            ->assertJson(['status' => 'skipped']);
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(), 'nwe_4')
            ->assertJson(['status' => 'skipped']);

        $plan = northwindPlan();

        expect($plan->status)->toBe(RecurringPlanStatus::Canceled)
            ->and($plan->canceled_at->toDateTimeString())->toBe('2026-12-11 09:30:00')
            ->and($plan->next_charge_on)->toBeNull()
            ->and(lastNorthwindEvent()->summary)->toBe('The plan is already canceled.');
    });

    it('still posts a charge the gateway collected after the plan was canceled, and leaves the plan canceled', function () {
        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['status' => 'canceled']), 'nwe_2');

        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(['payment_id' => 'nwi_2']), 'nwe_3')
            ->assertJson(['status' => 'processed']);

        expect(northwindPlan()->status)->toBe(RecurringPlanStatus::Canceled)
            ->and(northwindPlan()->gifts()->count())->toBe(2);
    });

    it('keeps a failed plan failed while the gateway only calls it past due', function () {
        northwindSends(FakeGateway::INSTALLMENT_FAILED, NorthwindEvents::failedInstallment(['next_attempt_at' => null]), 'nwe_2');

        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['status' => 'past_due']), 'nwe_3')
            ->assertJson(['status' => 'skipped']);

        expect(northwindPlan()->status)->toBe(RecurringPlanStatus::Failed)
            ->and(lastNorthwindEvent()->summary)->toBe('The plan is already up to date.');
    });

    it('is set aside when it arrives before the first charge has created the plan', function () {
        northwindSends(FakeGateway::SUBSCRIPTION_CHANGED, NorthwindEvents::subscription(['subscription_id' => 'nws_9', 'status' => 'active']), 'nwe_2')
            ->assertOk()
            ->assertJson(['status' => 'skipped']);

        expect(RecurringPlan::query()->count())->toBe(1)
            ->and(lastNorthwindEvent()->summary)
            ->toBe('No recurring plan is on record for this subscription yet. It is created with its first payment.');
    });
});

describe('a payment that was returned', function () {
    beforeEach(function () {
        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment());
        $this->gift = Gift::query()->sole();
        $this->posted = $this->gift->fresh()->getAttributes();
    });

    it('reverses each return stated on its own, and leaves the gift as it was posted', function () {
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['amount_cents' => 2_500]), 'nwe_2', created: '2026-12-11T15:00:00Z')
            ->assertOk()
            ->assertJson(['status' => 'processed']);
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['return_id' => 'nwr_2', 'amount_cents' => 1_000]), 'nwe_3')
            ->assertJson(['status' => 'processed']);

        expect(northwindReversalsOf($this->gift))->toBe([
            [-2_500, ReversalReason::Refund, 'nwr_1'],
            [-1_000, ReversalReason::Refund, 'nwr_2'],
        ])
            ->and($this->gift->fresh()->standingCents())->toBe(4_000)
            ->and($this->gift->fresh()->getAttributes())->toBe($this->posted)
            ->and($this->gift->reversals()->orderBy('id')->first()->gift_date->toDateString())->toBe('2026-12-11');
    });

    it('reverses only what the ledger does not yet show of a running total', function () {
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['amount_cents' => 2_500, 'is_running_total' => true]), 'nwe_2');
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned([
            'return_id' => 'nwr_2',
            'amount_cents' => 4_000,
            'is_running_total' => true,
        ]), 'nwe_3')->assertJson(['status' => 'processed']);

        expect(northwindReversalsOf($this->gift))->toBe([
            [-2_500, ReversalReason::Refund, 'nwr_1'],
            [-1_500, ReversalReason::Refund, 'nwr_2'],
        ]);
    });

    it('reverses a return once, however many events report it', function () {
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['amount_cents' => 2_500]), 'nwe_2');

        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['amount_cents' => 2_500]), 'nwe_3')
            ->assertOk()
            ->assertJson(['status' => 'skipped']);

        expect(northwindReversalsOf($this->gift))->toBe([[-2_500, ReversalReason::Refund, 'nwr_1']])
            ->and(lastNorthwindEvent()->summary)->toBe('Already recorded.');
    });

    it('never reverses more than still stands', function () {
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['amount_cents' => 5_000]), 'nwe_2');
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['return_id' => 'nwr_2', 'amount_cents' => 5_000]), 'nwe_3')
            ->assertJson(['status' => 'processed']);
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['return_id' => 'nwr_3', 'amount_cents' => 5_000]), 'nwe_4')
            ->assertJson(['status' => 'skipped']);

        expect(northwindReversalsOf($this->gift))->toBe([
            [-5_000, ReversalReason::Refund, 'nwr_1'],
            [-2_500, ReversalReason::Refund, 'nwr_2'],
        ])
            ->and($this->gift->fresh()->standingCents())->toBe(0)
            ->and(lastNorthwindEvent()->summary)->toBe('The gift for this payment is already reversed in full.');
    });

    it('records a dispute the organization lost as a chargeback', function () {
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['return_id' => 'nwd_1', 'reason' => 'chargeback']), 'nwe_2')
            ->assertJson(['status' => 'processed']);

        expect(northwindReversalsOf($this->gift))->toBe([[-7_500, ReversalReason::Chargeback, 'nwd_1']])
            ->and(lastNorthwindEvent()->summary)
            ->toBe("Reversed \$75.00 of gift {$this->gift->id} from Grace Hopper: chargeback.");
    });

    it('reverses the gift of a subscription charge and leaves its plan as it was', function () {
        northwindSends(FakeGateway::INSTALLMENT_PAID, NorthwindEvents::installment(), 'nwe_2');

        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['payment_id' => 'nwi_1', 'amount_cents' => 3_000]), 'nwe_3')
            ->assertJson(['status' => 'processed']);

        $charge = Gift::query()->where('processor_payment_id', 'nwi_1')->sole();

        expect($charge->standingCents())->toBe(0)
            ->and($this->gift->fresh()->standingCents())->toBe(7_500)
            ->and(northwindPlan()->status)->toBe(RecurringPlanStatus::Active);
    });

    it('has nothing to reverse for a payment that was never recorded', function () {
        northwindSends(FakeGateway::PAYMENT_RETURNED, NorthwindEvents::returned(['payment_id' => 'nwp_9']), 'nwe_2')
            ->assertOk()
            ->assertJson(['status' => 'skipped']);

        expect(Gift::query()->count())->toBe(1)
            ->and(lastNorthwindEvent()->summary)->toBe('No gift is on record for this payment.');
    });
});

describe('an event that cannot be applied', function () {
    it('is kept for a person when a rule refuses it, answered with success, and applied when retried', function () {
        OrganizationSetting::query()->update(['default_fund_id' => null]);
        app(OrganizationSettingsService::class)->forget();

        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment())
            ->assertOk()
            ->assertJson(['received' => true, 'status' => 'failed']);

        $event = lastNorthwindEvent();

        expect($event->status)->toBe(WebhookEventStatus::Failed)
            ->and($event->error)->toBe('Choose a default fund in Settings. A payment that names no fund is recorded to it.')
            ->and(Gift::query()->count())->toBe(0);

        OrganizationSetting::query()->update(['default_fund_id' => $this->general->id]);
        app(OrganizationSettingsService::class)->forget();

        $result = app(RetryWebhookEventAction::class)->handle($event);

        expect($result->event->status)->toBe(WebhookEventStatus::Processed)
            ->and($event->refresh()->error)->toBeNull()
            ->and($event->attempts)->toBe(2)
            ->and(Gift::query()->sole()->processor_payment_id)->toBe('nwp_1');
    });

    it('is asked for again when the gateway cannot be reached, and is applied when it arrives again', function () {
        $this->northwind->goOffline();

        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment())
            ->assertStatus(500)
            ->assertExactJson(['message' => 'The event was received and could not be processed yet.']);

        expect(lastNorthwindEvent()->only(['status', 'error']))->toBe([
            'status' => WebhookEventStatus::Failed,
            'error' => 'Northwind Pay could not be reached. Try again shortly.',
        ])
            ->and(Gift::query()->count())->toBe(0);

        $this->northwind->goOffline(false);

        northwindSends(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment())
            ->assertOk()
            ->assertJson(['status' => 'processed', 'duplicate' => false]);

        expect(Gift::query()->count())->toBe(1)
            ->and(PaymentWebhookEvent::query()->sole()->attempts)->toBe(2);
    });

    it('is asked for again after an unexpected failure, which is reported and described to no one', function () {
        Exceptions::fake();

        $response = northwindSends(FakeGateway::PAYMENT_COMPLETED, ['payment_id' => 'nwp_1'])->assertStatus(500);

        expect($response->getContent())->not->toContain('amount_cents')->not->toContain('Exception')
            ->and(lastNorthwindEvent()->only(['status', 'error']))->toBe([
                'status' => WebhookEventStatus::Failed,
                'error' => 'The event could not be processed because of an unexpected error. It is in the application log.',
            ])
            ->and(Gift::query()->count())->toBe(0);

        Exceptions::assertReported(ErrorException::class);
    });
});
