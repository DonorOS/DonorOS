<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use Tests\Fixtures\FakeStripe;

/*
 * The public giving pages: what a donor sees, what they may submit, and
 * how they are handed to Stripe to pay. No gift is recorded here. That is
 * the webhook's work.
 */

/**
 * What a donor fills in, with some fields changed.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function givingForm(array $changes = []): array
{
    return [
        'frequency' => 'once',
        'amount' => '5000',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'Ada@Example.org',
        ...$changes,
    ];
}

/**
 * Connect Stripe and prepare the payment page it opens.
 */
function stripeOpensCheckout(): FakeStripe
{
    return connectStripe()->respond('POST /v1/checkout/sessions', [
        'id' => 'cs_test_1',
        'object' => 'checkout.session',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_1',
    ]);
}

beforeEach(function () {
    $this->general = Fund::factory()->create(['name' => 'General Fund']);

    organizationReadyForReceipts(default_fund_id: $this->general->id);
});

it('shows a published page with its title, introduction, amounts, and choices', function () {
    connectStripe();
    $page = GivingPage::factory()->create([
        'title' => 'Spring Appeal',
        'slug' => 'spring-appeal',
        'intro' => "Help us open the doors.\n\nEvery gift counts <b>twice</b>.",
        'preset_amounts' => [2_500, 5_000, 100_000],
    ]);

    $this->get('/give/spring-appeal')
        ->assertOk()
        ->assertSeeInOrder([
            'Riverbend Community Fund', 'Spring Appeal', 'Help us open the doors.', 'Every gift counts &lt;b&gt;twice&lt;/b&gt;.',
            'One-time', 'Monthly', '$25', '$50', '$1,000', 'Other',
            'First name', 'Last name', 'Email', 'Add a mailing address', 'Dedicate this gift',
            'Add', '$1.81', 'to cover card processing', 'Continue to payment', 'Stripe',
        ], false)
        ->assertSee('name="_token"', false)
        ->assertSee('action="'.route('giving.checkout', ['slug' => $page->slug]).'"', false)
        ->assertDontSee('fi-sidebar')
        ->assertDontSee('Online giving is not configured yet');
});

it('leaves out what a page does not offer', function () {
    connectStripe();
    GivingPage::factory()->create(['slug' => 'plain', 'allow_recurring' => false, 'allow_fee_coverage' => false]);

    $this->get('/give/plain')
        ->assertOk()
        ->assertDontSee('Monthly')
        ->assertDontSee('to cover card processing')
        ->assertSee('<input type="hidden" name="frequency" value="once">', false);
});

it('shows the default page at /give', function () {
    connectStripe();
    GivingPage::factory()->default()->create(['title' => 'Give to Riverbend']);
    GivingPage::factory()->create(['title' => 'Spring Appeal']);

    $this->get('/give')->assertOk()->assertSee('Give to Riverbend')->assertDontSee('Spring Appeal');
});

it('answers calmly where there is no page to show', function (Closure $path) {
    connectStripe();

    $this->get($path())
        ->assertNotFound()
        ->assertSee('This giving page is not available')
        ->assertSee('Riverbend Community Fund');
})->with([
    'no default page' => [fn () => '/give'],
    'an address no page has' => [fn () => '/give/nothing-here'],
    'a draft' => [fn () => '/give/'.GivingPage::factory()->unpublished()->create()->slug],
    'an archived page' => [fn () => '/give/'.GivingPage::factory()->archived()->create()->slug],
    'the thank-you page of a draft' => [fn () => '/give/'.GivingPage::factory()->unpublished()->create()->slug.'/thank-you'],
]);

it('lets staff who keep giving pages preview a draft, and nobody else', function (UserRole $role, bool $shown) {
    connectStripe();
    $page = GivingPage::factory()->unpublished()->create(['title' => 'Spring Appeal']);

    $response = $this->actingAs(User::factory()->role($role)->create())->get("/give/{$page->slug}");

    $shown
        ? $response->assertOk()->assertSee('This page is not published.')->assertSee('Spring Appeal')
        : $response->assertNotFound()->assertDontSee('Spring Appeal');
})->with([
    'development staff' => [UserRole::Development, true],
    'finance' => [UserRole::Finance, false],
    'viewer' => [UserRole::Viewer, false],
]);

it('refuses a gift on a draft, even from staff', function () {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->unpublished()->create();

    $this->actingAs(User::factory()->create())->post("/give/{$page->slug}", givingForm())->assertNotFound();

    expect($stripe->sent())->toBe([]);
});

it('says politely that giving is not configured, and offers no form', function (Closure $setUp) {
    $setUp();
    $page = GivingPage::factory()->create(['title' => 'Spring Appeal']);

    $this->get("/give/{$page->slug}")
        ->assertOk()
        ->assertSee('Spring Appeal')
        ->assertSee('Online giving is not configured yet.')
        ->assertDontSee('Continue to payment')
        ->assertDontSee('name="_token"', false);
})->with([
    'no Stripe key' => [fn () => null],
    'no webhook signing secret, so no gift could be recorded' => [fn () => connectStripe(webhookSecret: null)],
    'no fund to give to' => [function () {
        connectStripe();
        OrganizationSetting::query()->update(['default_fund_id' => null]);
        app(OrganizationSettingsService::class)->forget();
    }],
]);

it('sends a donor back with what they typed when giving is not configured', function () {
    $page = GivingPage::factory()->create();

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm(['first_name' => 'Grace']))
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHas('giving_unavailable', true)
        ->assertSessionHasInput('first_name', 'Grace');
});

it('sends a donor back with what they typed when Stripe cannot be reached', function () {
    connectStripe()->goOffline();
    $page = GivingPage::factory()->create();

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm())
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHas('giving_unavailable', true)
        ->assertSessionHasInput('email', 'Ada@Example.org');

    $this->get("/give/{$page->slug}")
        ->assertSee('Online giving is not available right now. Nothing was charged.')
        ->assertSee('value="Ada@Example.org"', false);
});

it('sends a donor back when Stripe opens no payment page', function () {
    connectStripe()->respond('POST /v1/checkout/sessions', ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => null]);
    $page = GivingPage::factory()->create();

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm())
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHas('giving_unavailable', true);
});

it('hands a one-time gift to Stripe with everything its gift will need', function () {
    $stripe = stripeOpensCheckout();
    $campaign = Campaign::factory()->create();
    $page = GivingPage::factory()->forCampaign($campaign)->create(['slug' => 'spring-appeal']);

    $this->post('/give/spring-appeal', givingForm([
        'cover_fees' => '1',
        'tribute_type' => 'in_memory_of',
        'tribute_name' => '  Charles   Babbage ',
        'address_line1' => '12 Analytical Way',
        'address_line2' => 'Flat 2',
        'address_city' => 'Springfield',
        'address_region' => 'OR',
        'address_postal_code' => '97477',
        'address_country' => 'us',
    ]))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    $metadata = [
        'fund_id' => (string) $this->general->id,
        'campaign_id' => (string) $campaign->id,
        'giving_page_id' => (string) $page->id,
        'donor_first_name' => 'Ada',
        'donor_last_name' => 'Lovelace',
        'tribute_type' => 'in_memory_of',
        'tribute_name' => 'Charles Babbage',
        'address_line1' => '12 Analytical Way',
        'address_line2' => 'Flat 2',
        'address_city' => 'Springfield',
        'address_region' => 'OR',
        'address_postal_code' => '97477',
        'address_country' => 'US',
        'fee_covered_cents' => '181',
    ];

    expect($stripe->sent())->toBe(['POST /v1/checkout/sessions'])
        ->and($stripe->requests[0]['params'])->toEqual([
            'mode' => 'payment',
            'success_url' => 'http://localhost:8000/give/spring-appeal/thank-you',
            'cancel_url' => 'http://localhost:8000/give/spring-appeal?canceled=1',
            'customer_email' => 'ada@example.org',
            'metadata' => $metadata,
            'submit_type' => 'donate',
            'payment_intent_data' => ['metadata' => $metadata],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => 'usd', 'unit_amount' => 5_181, 'product_data' => ['name' => 'Gift to Riverbend Community Fund']],
            ]],
        ]);

    $this->assertDatabaseCount('gifts', 0);
    $this->assertDatabaseCount('constituents', 0);
});

it('hands a monthly gift to Stripe as a subscription', function () {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create(['slug' => 'sustainers']);

    $this->post('/give/sustainers', givingForm(['frequency' => 'monthly', 'amount' => 'other', 'custom_amount' => '$1,250.5']))
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    $metadata = [
        'fund_id' => (string) $this->general->id,
        'giving_page_id' => (string) $page->id,
        'donor_first_name' => 'Ada',
        'donor_last_name' => 'Lovelace',
    ];

    expect($stripe->requests[0]['params'])->toEqual([
        'mode' => 'subscription',
        'success_url' => 'http://localhost:8000/give/sustainers/thank-you',
        'cancel_url' => 'http://localhost:8000/give/sustainers?canceled=1',
        'customer_email' => 'ada@example.org',
        'metadata' => $metadata,
        'subscription_data' => ['metadata' => $metadata],
        'line_items' => [[
            'quantity' => 1,
            'price_data' => [
                'currency' => 'usd',
                'unit_amount' => 125_050,
                'product_data' => ['name' => 'Monthly gift to Riverbend Community Fund'],
                'recurring' => ['interval' => 'month', 'interval_count' => 1],
            ],
        ]],
    ]);
});

it('gives to the page\'s own fund, whatever the form says', function () {
    $stripe = stripeOpensCheckout();
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $other = Fund::factory()->public()->create();
    $page = GivingPage::factory()->forFund($building)->create();

    $this->get("/give/{$page->slug}")->assertSee('Your gift supports the Building Fund.')->assertDontSee('Where your gift goes');

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm(['fund_id' => $other->id]))
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHasErrors(['gift' => 'Choose one of the funds listed.']);

    $this->post("/give/{$page->slug}", givingForm())->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    expect($stripe->requests[0]['params']['metadata']['fund_id'])->toBe((string) $building->id);
});

it('lets a donor choose among the funds offered to the public', function () {
    $stripe = stripeOpensCheckout();
    $scholarships = Fund::factory()->public()->create(['name' => 'Scholarship Fund']);
    $building = Fund::factory()->public()->create(['name' => 'Building Fund']);
    $private = Fund::factory()->create(['name' => 'Board Reserve']);
    Fund::factory()->public()->archived()->create(['name' => 'Closed Fund']);
    $page = GivingPage::factory()->create();

    $this->get("/give/{$page->slug}")
        ->assertSeeInOrder(['Where your gift goes', 'Building Fund', 'Scholarship Fund'])
        ->assertDontSee('Board Reserve')
        ->assertDontSee('Closed Fund');

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm(['fund_id' => $private->id]))
        ->assertSessionHasErrors(['gift' => 'Choose one of the funds listed.']);

    $this->post("/give/{$page->slug}", givingForm(['fund_id' => $scholarships->id]))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    expect($stripe->sent())->toBe(['POST /v1/checkout/sessions'])
        ->and($stripe->requests[0]['params']['metadata']['fund_id'])->toBe((string) $scholarships->id)
        ->and($building->is_public)->toBeTrue();
});

it('asks again for what it cannot take, and keeps what was typed', function (array $changes, array $errors) {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create(['allow_recurring' => false]);

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm(['last_name' => 'Lovelace', ...$changes]))
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHasErrors($errors)
        ->assertSessionHasInput('last_name', $changes['last_name'] ?? 'Lovelace');

    expect($stripe->sent())->toBe([]);
})->with([
    'no amount' => [['amount' => ''], ['amount' => 'Choose an amount.']],
    'an amount that is not one' => [['amount' => '50.00'], ['amount' => 'Choose an amount.']],
    'a negative amount' => [['amount' => '-5000'], ['amount' => 'Choose an amount.']],
    'other, with nothing typed' => [['amount' => 'other'], ['custom_amount' => 'Enter an amount.']],
    'other, with words' => [['amount' => 'other', 'custom_amount' => 'fifty'], ['custom_amount' => 'Enter an amount such as 50 or 50.00.']],
    'other, with three decimals' => [['amount' => 'other', 'custom_amount' => '50.005'], ['custom_amount' => 'Enter an amount such as 50 or 50.00.']],
    'under a dollar' => [['amount' => 'other', 'custom_amount' => '0.99'], ['gift' => 'Choose an amount between $1 and $999,999.99.']],
    'over the most a page takes' => [['amount' => '100000000'], ['gift' => 'Choose an amount between $1 and $999,999.99.']],
    'monthly, where the page is one-time only' => [['frequency' => 'monthly'], ['gift' => 'This page takes one-time gifts only.']],
    'a frequency that is not one' => [['frequency' => 'weekly'], ['frequency']],
    'no first name' => [['first_name' => ''], ['first_name' => 'Enter your first name.']],
    'no last name' => [['last_name' => ''], ['last_name' => 'Enter your last name.']],
    'no email' => [['email' => ''], ['email' => 'Enter your email address.']],
    'an email that is not one' => [['email' => 'ada at example'], ['email' => 'Enter a valid email address.']],
    'a tribute that is not one' => [['tribute_type' => 'in_spite_of', 'tribute_name' => 'Charles'], ['tribute_type']],
    'half an address' => [['address_line1' => '12 Analytical Way'], ['address_city' => 'Enter the city.', 'address_region' => 'Enter the state or province.', 'address_postal_code' => 'Enter the postal code.']],
    'a city with no street' => [['address_city' => 'Springfield'], ['address_line1' => 'Enter the street address.']],
    'a country that is not a code' => [['address_country' => 'USA'], ['address_country' => 'Enter the country as a two-letter code, such as US.']],
]);

it('takes no markup in a name or an address', function (string $field) {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create();

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm([
            'address_line1' => '12 Mill St', 'address_city' => 'Springfield', 'address_region' => 'OR', 'address_postal_code' => '97477',
            $field => 'Ada <a href="https://example.test">Sign in again</a>',
        ]))
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHasErrors([$field => 'Leave out the characters < and >.']);

    expect($stripe->sent())->toBe([]);
})->with(['first_name', 'last_name', 'tribute_name', 'address_line1', 'address_line2', 'address_city', 'address_region', 'address_postal_code']);

it('starts no checkout for a program that fills in the field a donor never sees', function () {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create();

    $this->get("/give/{$page->slug}")
        ->assertOk()
        ->assertSee('<input id="fax_number" name="fax_number" type="text" value="" autocomplete="off" tabindex="-1">', false);

    $this->from("/give/{$page->slug}")
        ->followingRedirects()
        ->post("/give/{$page->slug}", givingForm(['fax_number' => '555-0100']))
        ->assertOk()
        ->assertSee('That could not be sent. Please try once more.')
        ->assertDontSee('555-0100');

    expect($stripe->sent())->toBe([]);
});

it('opens again after a form that was not made by the page', function (array $sent) {
    $page = GivingPage::factory()->create();

    $this->from("/give/{$page->slug}")
        ->post("/give/{$page->slug}", givingForm($sent))
        ->assertRedirect("/give/{$page->slug}")
        ->assertSessionHasErrors();

    $this->get("/give/{$page->slug}")->assertOk();
})->with([
    'an amount longer than any number' => [['amount' => '99999999999999999999']],
    'a list where a name belongs' => [['first_name' => ['Ada', 'Grace']]],
]);

it('does not add a fee the page does not offer', function () {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create(['allow_fee_coverage' => false]);

    $this->post("/give/{$page->slug}", givingForm(['cover_fees' => '1']))->assertRedirect();

    expect($stripe->requests[0]['params']['line_items'][0]['price_data']['unit_amount'])->toBe(5_000)
        ->and($stripe->requests[0]['params']['metadata'])->not->toHaveKey('fee_covered_cents');
});

it('reads a dedication only when someone is named', function () {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create();

    $this->post("/give/{$page->slug}", givingForm(['tribute_type' => 'in_honor_of', 'tribute_name' => '  ']))->assertRedirect();

    expect($stripe->requests[0]['params']['metadata'])->not->toHaveKeys(['tribute_type', 'tribute_name']);
});

it('refuses a form sent without its token', function () {
    $stripe = stripeOpensCheckout();
    $page = GivingPage::factory()->create();

    // Outside tests the framework checks the token on every form.
    $this->app['env'] = 'production';

    $this->post("/give/{$page->slug}", givingForm())->assertStatus(419);

    expect($stripe->sent())->toBe([]);
});

it('limits how often a form can be sent from one address', function () {
    stripeOpensCheckout();
    $page = GivingPage::factory()->create();

    foreach (range(1, 10) as $attempt) {
        $this->post("/give/{$page->slug}", givingForm())->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');
    }

    $this->post("/give/{$page->slug}", givingForm())->assertTooManyRequests();
});

it('thanks a donor who comes back, and tells one who turned back that nothing was charged', function () {
    connectStripe();
    $page = GivingPage::factory()->create(['title' => 'Spring Appeal', 'slug' => 'spring-appeal']);

    $this->get('/give/spring-appeal/thank-you?session_id=cs_test_1')
        ->assertOk()
        ->assertSeeInOrder(['Thank you', 'Your gift to Riverbend Community Fund', 'Back to Spring Appeal'])
        ->assertDontSee('cs_test_1');

    $this->get('/give/spring-appeal?canceled=1')->assertOk()->assertSee('No payment was made.');
});
