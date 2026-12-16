<?php

declare(strict_types=1);

use App\Actions\Payments\RetryWebhookEventAction;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\TributeType;
use App\Enums\WebhookEventStatus;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GivingPage;
use App\Models\OrganizationSetting;
use App\Models\PaymentWebhookEvent;
use App\Services\Organization\OrganizationSettingsService;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;

/*
 * A gift by card through Authorize.net. Its notification names a
 * transaction, which is read back from the API: these tests follow the
 * transaction, and the checkout it was paid for, into the ledger.
 */

beforeEach(function () {
    $this->authorizeNet = FakeAuthorizeNet::install($this);
    $this->general = defaultFund('General Fund');
});

afterEach(function () {
    expect($this->authorizeNet->unprepared())->toBe([]);
});

it('carries what a donor entered on a giving page through Authorize.net into the gift', function () {
    config(['donoros.payments.gateway' => 'authorize_net']);
    $this->authorizeNet->hostedPage();
    $scholarships = Fund::factory()->public()->create(['name' => 'Scholarship Fund']);
    Fund::factory()->public()->create(['name' => 'Building Fund']);
    $page = GivingPage::factory()->create(['slug' => 'spring-appeal']);

    $response = $this->post('/give/spring-appeal', [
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
    ]);

    $checkout = Checkout::query()->sole();
    $response->assertRedirect(url("/authorize-net/checkout/{$checkout->reference}"));

    // Authorize.net reports the payment under the invoice number it was given.
    $asked = $this->authorizeNet->asked('getHostedPaymentPageRequest');
    $this->authorizeNet->transaction('60123456789', [
        'invoiceNumber' => $asked->text('transactionRequest.order.invoiceNumber'),
        'authAmount' => $asked->text('transactionRequest.amount'),
    ]);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))
        ->assertOk()
        ->assertJson(['status' => 'processed']);

    $gift = Gift::query()->sole();

    expect($gift->only(['status', 'amount_cents', 'currency', 'payment_method', 'processor', 'processor_payment_id', 'giving_page_id']))->toBe([
        'status' => GiftStatus::Posted,
        'amount_cents' => 7_755,
        'currency' => 'USD',
        'payment_method' => PaymentMethod::Card,
        'processor' => 'authorize_net',
        'processor_payment_id' => '60123456789',
        'giving_page_id' => $page->id,
    ])
        ->and($gift->memo)->toBe('Includes $2.55 added to cover processing fees.')
        ->and($gift->designations()->sole()->only(['fund_id', 'amount_cents']))->toBe(['fund_id' => $scholarships->id, 'amount_cents' => 7_755])
        ->and($gift->tribute?->type)->toBe(TributeType::InHonorOf)
        ->and($gift->tribute?->honoree_name)->toBe('Mary Somerville')
        ->and($gift->donor->display_name)->toBe('Augusta King')
        ->and($gift->donor->primaryEmail?->email)->toBe('ada@example.org')
        ->and($gift->donor->household->addresses()->sole()->only(['line1', 'city', 'region', 'postal_code', 'country']))
        ->toBe(['line1' => '12 Analytical Way', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97477', 'country' => 'US'])
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Recorded a $77.55 gift from Augusta King to Scholarship Fund.');
});

it('records a gift to the fund and campaign the checkout was for, and lets go of the donor\'s details', function () {
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $campaign = Campaign::factory()->create();
    $checkout = Checkout::factory()->create(['fund_id' => $building->id, 'campaign_id' => $campaign->id]);
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);

    $checkout->refresh();

    expect(Gift::query()->sole()->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))
        ->toBe(['fund_id' => $building->id, 'campaign_id' => $campaign->id, 'amount_cents' => 5_000])
        ->and($checkout->isCompleted())->toBeTrue()
        ->and($checkout->only(['transaction_id', 'donor', 'form_token', 'token_expires_at']))
        ->toBe(['transaction_id' => '60123456789', 'donor' => null, 'form_token' => null, 'token_expires_at' => null]);
});

it('takes the amount from the transaction as text, and never from the number in the notification', function (string $reported, int $cents) {
    $checkout = Checkout::factory()->create(['amount_cents' => $cents]);
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'authAmount' => $reported]);

    // 0.1 + 0.2, as a float carries it.
    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789', ['authAmount' => 0.30000000000000004]))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->amount_cents)->toBe($cents);
})->with([
    'two places' => ['19.99', 1_999],
    'four places, as Authorize.net sometimes writes one' => ['19.9900', 1_999],
    'one place' => ['20.5', 2_050],
    'no places' => ['20', 2_000],
    'thirty cents' => ['0.30', 30],
]);

it('refuses an amount it cannot read as whole cents, and says which transaction', function (string $reported, string $reason) {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'authAmount' => $reported]);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))
        ->assertOk()
        ->assertJson(['received' => true, 'status' => 'failed']);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->error)->toBe($reason)
        ->and($checkout->refresh()->isCompleted())->toBeFalse();
})->with([
    'a fraction of a cent' => ['19.995', 'Authorize.net gave an amount with a fraction of a cent for transaction 60123456789. Record it by hand.'],
    'a number written with an exponent' => ['1.999E1', 'Authorize.net gave no amount that can be read for transaction 60123456789. Record it by hand.'],
    'a negative amount' => ['-19.99', 'Authorize.net gave no amount that can be read for transaction 60123456789. Record it by hand.'],
]);

it('dates a gift by the day it was paid where the organization is', function () {
    config(['app.timezone' => 'America/Chicago']);
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'submitTimeUTC' => '2026-12-17T03:30:00.000Z']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->gift_date->toDateString())->toBe('2026-12-16');
});

it('leaves alone a payment DonorOS did not start', function (array $transaction) {
    Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', $transaction);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))
        ->assertOk()
        ->assertJson(['status' => 'skipped']);

    expect(Gift::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('DonorOS did not start this payment.');
})->with([
    'one with no invoice number' => [[]],
    'one with another system\'s invoice number' => [['invoiceNumber' => 'INV-2026-0042']],
    'an authorization that was never a payment' => [['type' => 'authOnlyTransaction', 'status' => 'authorizedPendingCapture']],
]);

it('waits for a payment that is held for review, and records it once it is approved', function () {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'status' => 'FDSPendingReview', 'responseCode' => '4']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'skipped']);

    expect(Gift::query()->count())->toBe(0)
        ->and($checkout->refresh()->isCompleted())->toBeFalse()
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe('Authorize.net is holding this payment for review. It is recorded once it is approved.');

    $this->authorizeNet->transaction('60123456789', ['status' => 'capturedPendingSettlement', 'responseCode' => '1']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::RELEASED, '60123456789', notificationId: '0a1b2c3d-0000-4000-8000-000000000002'))
        ->assertJson(['status' => 'processed']);

    expect(Gift::query()->sole()->donor->display_name)->toBe('Ada Lovelace')
        ->and($checkout->refresh()->isCompleted())->toBeTrue();
});

it('records no gift for a payment that was not taken', function (string $status, string $responseCode) {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'status' => $status, 'responseCode' => $responseCode]);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'skipped']);

    expect(Gift::query()->count())->toBe(0)
        ->and($checkout->refresh()->isCompleted())->toBeFalse()
        ->and(PaymentWebhookEvent::query()->sole()->summary)->toBe("Authorize.net reports this payment as {$status}, so there is no gift to record.");
})->with([
    'declined' => ['declined', '2'],
    'an error' => ['generalError', '3'],
    'voided before the notification was read' => ['voided', '1'],
    'declined after review' => ['failedReview', '1'],
    'a status DonorOS does not know as paid' => ['settlementError', '1'],
]);

it('takes cards only: a payment from a bank account is not recorded, and staff are told why', function () {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference, 'paidBy' => 'bank']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))
        ->assertOk()
        ->assertJson(['received' => true, 'status' => 'failed']);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->error)->toBe(
            'Transaction 60123456789 was not paid by card. DonorOS takes cards only through Authorize.net, which does not report a bank payment that is later returned. Record the gift by hand once the payment has settled.',
        );
});

it('records a payment once, however often Authorize.net reports it', function () {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');

    $this->authorizeNet->deliver($notification)->assertJson(['status' => 'processed', 'duplicate' => false]);
    $this->authorizeNet->deliver($notification)->assertJson(['duplicate' => true]);

    // The same payment under another notification, as when a held payment is approved.
    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::RELEASED, '60123456789', notificationId: '0a1b2c3d-0000-4000-8000-000000000002'))
        ->assertJson(['status' => 'skipped']);

    expect(Gift::query()->count())->toBe(1)
        ->and(Constituent::query()->count())->toBe(1);
});

it('records a second payment made for the same checkout as a gift of its own, from the donor Authorize.net names', function () {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet
        ->transaction('60123456789', ['invoiceNumber' => $checkout->reference])
        ->transaction('60123456790', ['invoiceNumber' => $checkout->reference, 'authAmount' => '25.00']);

    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789'))->assertJson(['status' => 'processed']);
    $this->authorizeNet->deliver(AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456790', notificationId: '0a1b2c3d-0000-4000-8000-000000000003'))
        ->assertJson(['status' => 'processed']);

    // The donor's details were let go with the first payment, so the second is matched by the email address Authorize.net holds.
    expect(Gift::query()->orderBy('id')->pluck('amount_cents', 'processor_payment_id')->all())->toBe(['60123456789' => 5_000, '60123456790' => 2_500])
        ->and(Constituent::query()->count())->toBe(1)
        ->and($checkout->refresh()->transaction_id)->toBe('60123456789');
});

it('asks to be sent a payment again when Authorize.net cannot be asked about it, and loses nothing', function (Closure $outage) {
    $checkout = Checkout::factory()->create();
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');

    $outage($this->authorizeNet);
    $this->authorizeNet->deliver($notification)->assertStatus(500);

    expect(Gift::query()->count())->toBe(0)
        ->and(PaymentWebhookEvent::query()->sole()->status)->toBe(WebhookEventStatus::Failed)
        ->and($checkout->refresh()->isCompleted())->toBeFalse();

    // Authorize.net delivers the notification again, once it can be asked.
    FakeAuthorizeNet::connect();
    $this->authorizeNet->goOffline(false)->failWith(null)->forget('getTransactionDetailsRequest');
    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'processed', 'duplicate' => false]);

    expect(Gift::query()->sole()->donor->display_name)->toBe('Ada Lovelace');
})->with([
    'it cannot be reached' => [fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->goOffline()],
    'it answers with an error' => [fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->failWith(502)],
    'it does not accept the credentials' => [fn () => FakeAuthorizeNet::connect(transactionKey: 'another-transaction-key')],
    'it does not have the transaction yet' => [fn (FakeAuthorizeNet $authorizeNet) => $authorizeNet->refuse('getTransactionDetailsRequest', 'E00040', 'The record cannot be found.')],
]);

it('keeps the donor\'s details when a rule refuses the gift, so that staff can work the event again', function () {
    // No fund is in use: the checkout's fund is archived, and so is the default.
    $this->general->forceFill(['archived_at' => now()])->save();
    $checkout = Checkout::factory()->create(['fund_id' => $this->general->id]);
    $this->authorizeNet->transaction('60123456789', ['invoiceNumber' => $checkout->reference]);
    $notification = AuthorizeNetEvents::payment(EventInterpreter::PAID, '60123456789');

    $this->authorizeNet->deliver($notification)->assertOk()->assertJson(['status' => 'failed']);

    $event = PaymentWebhookEvent::query()->sole();

    expect(Gift::query()->count())->toBe(0)
        ->and($event->error)->toBe('Choose a default fund in Settings. A payment that names no fund is recorded to it.')
        ->and($event->external_event_id)->toBe('d0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70:60123456789')
        ->and($checkout->refresh()->isCompleted())->toBeFalse()
        ->and($checkout->donorEmail())->toBe('ada@example.org');

    // Staff choose a default fund and retry the event from Settings. The
    // notification is read back, and names the transaction no longer.
    OrganizationSetting::query()->sole()->forceFill(['default_fund_id' => Fund::factory()->create(['name' => 'Annual Fund'])->id])->save();
    app(OrganizationSettingsService::class)->forget();
    $this->authorizeNet->notification($notification);

    $result = app(RetryWebhookEventAction::class)->handle($event);

    expect($result->event->status)->toBe(WebhookEventStatus::Processed)
        ->and($result->event->summary)->toStartWith('Recorded a $50.00 gift from Ada Lovelace to Annual Fund.')
        ->and($checkout->refresh()->isCompleted())->toBeTrue();
});
