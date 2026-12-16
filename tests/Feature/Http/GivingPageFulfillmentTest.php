<?php

declare(strict_types=1);

use App\Enums\GiftStatus;
use App\Enums\TributeType;
use App\Models\Address;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GivingPage;
use App\Models\PaymentWebhookEvent;
use App\Models\RecurringPlan;
use Tests\Fixtures\StripeEvents;

/*
 * A gift made on a giving page arrives as a Stripe event. These tests follow
 * what the page sent with the payment into the gift, the recurring plan, and
 * the donor's record.
 */

/**
 * The metadata a giving page sends with a payment, with some values changed.
 *
 * @param  array<string, string|null>  $changes
 * @return array<string, string>
 */
function givingMetadata(GivingPage $page, Fund $fund, array $changes = []): array
{
    return array_filter([
        'fund_id' => (string) $fund->id,
        'giving_page_id' => (string) $page->id,
        'donor_first_name' => 'Augusta',
        'donor_last_name' => 'King',
        'address_line1' => '12 Analytical Way',
        'address_line2' => 'Flat 2',
        'address_city' => 'Springfield',
        'address_region' => 'OR',
        'address_postal_code' => '97477',
        'address_country' => 'US',
        ...$changes,
    ], fn (?string $value): bool => $value !== null);
}

/**
 * A paid invoice for a subscription that began on a giving page.
 *
 * @param  array<string, string>  $metadata
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function givingInvoice(array $metadata, array $fields = []): array
{
    return StripeEvents::invoice([
        'billing_reason' => 'subscription_create',
        'parent' => [
            'type' => 'subscription_details',
            'subscription_details' => ['subscription' => 'sub_1', 'metadata' => $metadata],
        ],
        'payments' => ['object' => 'list', 'data' => [['id' => 'inpay_1', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_5']]]],
        ...$fields,
    ]);
}

beforeEach(function () {
    connectStripeWithSubscription();
    $this->general = defaultFund('General Fund');
});

it('posts a gift from a giving page with its fund, campaign, tribute, and fee, and keeps the donor\'s details', function () {
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $campaign = Campaign::factory()->create();
    $page = GivingPage::factory()->forFund($building)->forCampaign($campaign)->create();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'amount_total' => 5_181,
        'metadata' => givingMetadata($page, $building, [
            'campaign_id' => (string) $campaign->id,
            'tribute_type' => 'in_memory_of',
            'tribute_name' => 'Charles Babbage',
            'fee_covered_cents' => '181',
        ]),
    ]))->assertOk()->assertJson(['status' => 'processed']);

    $gift = Gift::query()->sole();
    $donor = Constituent::query()->sole();

    expect($gift->status)->toBe(GiftStatus::Posted)
        ->and($gift->amount_cents)->toBe(5_181)
        ->and($gift->giving_page_id)->toBe($page->id)
        ->and($gift->memo)->toBe('Includes $1.81 added to cover processing fees.')
        ->and($gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))
        ->toBe(['fund_id' => $building->id, 'campaign_id' => $campaign->id, 'amount_cents' => 5_181])
        ->and($gift->tribute?->type)->toBe(TributeType::InMemoryOf)
        ->and($gift->tribute?->honoree_name)->toBe('Charles Babbage')
        ->and($donor->only(['first_name', 'last_name']))->toBe(['first_name' => 'Augusta', 'last_name' => 'King'])
        ->and($donor->primaryEmail?->email)->toBe('ada@example.org')
        ->and($donor->addresses()->count())->toBe(0)
        ->and($donor->household->addresses()->sole()->only(['line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary']))
        ->toBe(['line1' => '12 Analytical Way', 'line2' => 'Flat 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97477', 'country' => 'US', 'is_primary' => true])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $51.81 gift from Augusta King to Building Fund.');
});

it('leaves a known donor\'s name and address as they are', function () {
    $page = GivingPage::factory()->create();
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $ada->id, 'email' => 'ada@example.org']);
    $home = Address::factory()->primary()->create(['household_id' => $ada->household_id, 'line1' => '1 Byron Road']);

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'metadata' => givingMetadata($page, $this->general),
    ]))->assertJson(['status' => 'processed']);

    expect(Constituent::query()->count())->toBe(1)
        ->and(Gift::query()->sole()->donor_id)->toBe($ada->id)
        ->and($ada->refresh()->only(['first_name', 'last_name']))->toBe(['first_name' => 'Ada', 'last_name' => 'Lovelace'])
        ->and(Address::query()->sole()->only(['id', 'line1', 'is_primary']))->toBe(['id' => $home->id, 'line1' => '1 Byron Road', 'is_primary' => true]);
});

it('keeps the address for a known donor who has none on file', function () {
    $page = GivingPage::factory()->create();
    $ada = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ada->id, 'email' => 'ada@example.org']);

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'metadata' => givingMetadata($page, $this->general),
    ]))->assertJson(['status' => 'processed']);

    expect($ada->household->addresses()->sole()->only(['line1', 'is_primary']))->toBe(['line1' => '12 Analytical Way', 'is_primary' => true]);
});

it('records the gift, and says so, when the address given cannot be kept', function () {
    $page = GivingPage::factory()->create();

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'metadata' => givingMetadata($page, $this->general, ['address_country' => 'United States']),
    ]))->assertOk()->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->giving_page_id)->toBe($page->id)
        ->and(Address::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe(
            'Recorded a $50.00 gift from Augusta King to General Fund. The mailing address the donor gave was not kept: The country is a two-letter code, such as US or CA.',
        );
});

it('records a gift once, with one address, however often Stripe reports it', function () {
    $page = GivingPage::factory()->create();
    $session = StripeEvents::checkoutSession(['metadata' => givingMetadata($page, $this->general)]);

    stripeSends('checkout.session.completed', $session)->assertJson(['status' => 'processed']);
    stripeSends('checkout.session.completed', $session)->assertJson(['duplicate' => true]);
    stripeSends('checkout.session.completed', $session, 'evt_2')->assertJson(['status' => 'skipped']);

    expect(Gift::query()->count())->toBe(1)
        ->and(Constituent::query()->count())->toBe(1)
        ->and(Address::query()->count())->toBe(1);
});

it('records the gift without a page when the payment names one that is not on record', function () {
    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'metadata' => ['giving_page_id' => '987654', 'donor_first_name' => 'Augusta', 'donor_last_name' => 'King', 'fee_covered_cents' => '9000'],
    ]))->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole())
        ->giving_page_id->toBeNull()
        ->memo->toBeNull();
});

it('starts a monthly plan from a giving page, and carries the page on every gift of the plan', function () {
    $campaign = Campaign::factory()->create();
    $page = GivingPage::factory()->forCampaign($campaign)->create();
    $metadata = givingMetadata($page, $this->general, [
        'campaign_id' => (string) $campaign->id,
        'tribute_type' => 'in_honor_of',
        'tribute_name' => 'Mary Somerville',
        'fee_covered_cents' => '106',
    ]);

    stripeSends('invoice.paid', givingInvoice($metadata, ['amount_paid' => 2_606]))
        ->assertOk()
        ->assertJson(['status' => 'processed']);

    $plan = RecurringPlan::query()->sole();
    $first = Gift::query()->sole();

    expect($plan->giving_page_id)->toBe($page->id)
        ->and($plan->amount_cents)->toBe(2_606)
        ->and($plan->fund_id)->toBe($this->general->id)
        ->and($plan->campaign_id)->toBe($campaign->id)
        ->and($plan->constituent->only(['first_name', 'last_name']))->toBe(['first_name' => 'Augusta', 'last_name' => 'King'])
        ->and($plan->constituent->household->addresses()->sole()->line1)->toBe('12 Analytical Way')
        ->and($first->recurring_plan_id)->toBe($plan->id)
        ->and($first->giving_page_id)->toBe($page->id)
        ->and($first->memo)->toBe('Includes $1.06 added to cover processing fees.')
        ->and($first->tribute?->honoree_name)->toBe('Mary Somerville')
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $26.06 monthly gift from Augusta King to General Fund.');

    stripeSends('invoice.paid', givingInvoice($metadata, [
        'id' => 'in_2',
        'billing_reason' => 'subscription_cycle',
        'amount_paid' => 2_606,
        'payments' => ['object' => 'list', 'data' => [['id' => 'inpay_2', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_6']]]],
    ]), 'evt_2')->assertJson(['status' => 'processed']);

    $second = Gift::query()->where('processor_payment_id', 'in_2')->sole();

    expect(RecurringPlan::query()->count())->toBe(1)
        ->and($second->giving_page_id)->toBe($page->id)
        ->and($second->recurring_plan_id)->toBe($plan->id)
        ->and($second->tribute?->type)->toBe(TributeType::InHonorOf)
        ->and(Address::query()->count())->toBe(1);
});

it('carries what a donor entered on the page through Stripe into the gift', function () {
    $stripe = connectStripe()->respond('POST /v1/checkout/sessions', [
        'id' => 'cs_test_1',
        'object' => 'checkout.session',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_1',
    ]);
    $scholarships = Fund::factory()->public()->create(['name' => 'Scholarship Fund']);
    Fund::factory()->public()->create(['name' => 'Building Fund']);
    $page = GivingPage::factory()->create(['slug' => 'spring-appeal']);

    $this->post('/give/spring-appeal', [
        'frequency' => 'once',
        'amount' => 'other',
        'custom_amount' => '75',
        'fund_id' => $scholarships->id,
        'cover_fees' => '1',
        'first_name' => 'Augusta',
        'last_name' => 'King',
        'email' => 'ada@example.org',
        'tribute_type' => 'in_honor_of',
        'tribute_name' => 'Mary Somerville',
        'address_line1' => '12 Analytical Way',
        'address_city' => 'Springfield',
        'address_region' => 'OR',
        'address_postal_code' => '97477',
    ])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    $sent = $stripe->requests[0]['params'];

    stripeSends('checkout.session.completed', StripeEvents::checkoutSession([
        'amount_total' => $sent['line_items'][0]['price_data']['unit_amount'],
        'metadata' => $sent['metadata'],
    ]))->assertJson(['status' => 'processed']);

    $gift = Gift::query()->sole();

    expect($gift->amount_cents)->toBe(7_755)
        ->and($gift->giving_page_id)->toBe($page->id)
        ->and($gift->memo)->toBe('Includes $2.55 added to cover processing fees.')
        ->and($gift->designations()->sole()->fund_id)->toBe($scholarships->id)
        ->and($gift->tribute?->honoree_name)->toBe('Mary Somerville')
        ->and($gift->donor->display_name)->toBe('Augusta King')
        ->and($gift->donor->household->addresses()->sole()->only(['line1', 'city', 'region', 'postal_code', 'country']))
        ->toBe(['line1' => '12 Analytical Way', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97477', 'country' => 'US']);
});
