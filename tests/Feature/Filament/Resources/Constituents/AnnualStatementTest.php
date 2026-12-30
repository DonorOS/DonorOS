<?php

declare(strict_types=1);

use App\Enums\DeliveryMethod;
use App\Enums\ProfileScope;
use App\Enums\ReceiptType;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Mail\ReceiptMail;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\SampleLedger;

/**
 * A profile opened to issue a statement from it.
 */
function statementsFor(Constituent $constituent, ProfileScope $scope = ProfileScope::Individual, ?User $staff = null): Testable
{
    return Livewire::actingAs($staff ?? User::factory()->create())
        ->withQueryParams(['scope' => $scope->value])
        ->test(ViewConstituent::class, ['record' => $constituent->getRouteKey()]);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    emailIsSetUp();
    Mail::fake();
});

it('starts from last year, the year most statements are for', function () {
    $ledger = SampleLedger::create();

    statementsFor($ledger->elena)
        ->mountAction('annualStatement')
        ->assertSchemaStateSet(['year' => 2025, 'delivery' => 'print']);
});

it('issues a donor\'s own statement for the year, without their spouse\'s gifts or soft credits', function () {
    $ledger = SampleLedger::create();
    $staff = User::factory()->create();

    statementsFor($ledger->elena, staff: $staff)
        ->callAction('annualStatement', data: ['year' => 2026, 'delivery' => 'print'])
        ->assertHasNoFormErrors()
        ->assertNotified('Receipt 000001 issued');

    $this->assertDatabaseHas('receipts', [
        'receipt_number' => 1,
        'type' => ReceiptType::AnnualStatement->value,
        'constituent_id' => $ledger->elena->id,
        'household_id' => null,
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
        'total_amount_cents' => 105_000,
        'total_tax_deductible_cents' => 105_000,
        'delivery_method' => DeliveryMethod::PdfPrint->value,
        'issued_by' => $staff->id,
    ]);
    expect(Receipt::query()->sole()->gifts()->pluck('gifts.id')->all())
        ->toEqualCanonicalizing([$ledger->pledgePayment->id, $ledger->corrected->id]);
});

it('issues a joint statement from the household view and emails it to the primary member', function () {
    $ledger = SampleLedger::create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->elena->id, 'email' => 'elena@example.org']);

    statementsFor($ledger->david, ProfileScope::Household)
        ->callAction('annualStatement', data: ['year' => 2026, 'delivery' => 'email'])
        ->assertHasNoFormErrors()
        ->assertNotified('Receipt 000001 issued');

    $this->assertDatabaseHas('receipts', [
        'type' => ReceiptType::AnnualStatement->value,
        'constituent_id' => null,
        'household_id' => $ledger->household->id,
        'total_amount_cents' => 145_000,
        'total_tax_deductible_cents' => 137_000,
        'email_queued_at' => now(),
        'emailed_to' => null,
    ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('elena@example.org'));
});

it('issues nothing for a year without gifts', function () {
    $ledger = SampleLedger::create();

    statementsFor($ledger->elena)
        ->callAction('annualStatement', data: ['year' => 2024, 'delivery' => 'print'])
        ->assertNotified('That could not be saved');

    $this->assertDatabaseCount('receipts', 0);
});

it('refuses a second statement for the same year', function () {
    $ledger = SampleLedger::create();
    statementsFor($ledger->elena)->callAction('annualStatement', data: ['year' => 2026, 'delivery' => 'print']);

    statementsFor($ledger->elena)
        ->callAction('annualStatement', data: ['year' => 2026, 'delivery' => 'print'])
        ->assertNotified('That could not be saved');

    $this->assertDatabaseCount('receipts', 1);
});

it('lists a person\'s receipts and their household\'s joint statements on the profile', function () {
    $ledger = SampleLedger::create();
    Receipt::factory()->create(['constituent_id' => $ledger->elena->id, 'receipt_number' => 7, 'issued_at' => '2026-03-02 09:00:00']);
    Receipt::factory()->annualStatement(2025)->forHousehold($ledger->household)->create(['receipt_number' => 8, 'issued_at' => '2026-01-20 09:00:00']);
    Receipt::factory()->create(['constituent_id' => $ledger->sam->id, 'receipt_number' => 9]);

    statementsFor($ledger->elena)
        ->assertSeeInOrder(['Receipts and statements', 'No. 000008', '2025 statement', 'Jan 20, 2026', 'No. 000007', 'Receipt', 'Mar 2, 2026'])
        ->assertDontSee('No. 000009');
});

it('says so when no receipt has been issued', function () {
    statementsFor(Constituent::factory()->create())
        ->assertSeeInOrder(['Receipts and statements', 'No receipt has been issued yet.']);
});

it('voids a statement from the profile and keeps it in the history', function () {
    $ledger = SampleLedger::create();
    statementsFor($ledger->elena)->callAction('annualStatement', data: ['year' => 2026, 'delivery' => 'print']);
    $statement = Receipt::query()->sole();

    statementsFor($ledger->elena)
        ->callAction('voidReceipt', data: ['reason' => 'Address changed', 'reissue' => true], arguments: ['receipt' => $statement->id])
        ->assertNotified('Receipt 000002 issued');

    statementsFor($ledger->elena)
        ->assertSeeInOrder(['No. 000002', '2026 statement', 'No. 000001', 'Void', 'Address changed', 'Replaced by No. 000002']);
});

it('acts only on receipts that belong to the profile on show', function () {
    $ledger = SampleLedger::create();
    $other = Receipt::factory()->create(['constituent_id' => $ledger->sam->id]);

    statementsFor($ledger->elena)->callAction('voidReceipt', data: ['reason' => 'Not theirs', 'reissue' => false], arguments: ['receipt' => $other->id]);

    $this->assertDatabaseHas('receipts', ['id' => $other->id, 'voided_at' => null]);
});
