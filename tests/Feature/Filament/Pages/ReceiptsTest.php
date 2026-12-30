<?php

declare(strict_types=1);

use App\Actions\Gifts\PostGiftBatchAction;
use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\RecordReceiptEmailAction;
use App\Actions\Receipts\SendReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Enums\DeliveryMethod;
use App\Enums\ReceiptRunStatus;
use App\Enums\ReceiptRunType;
use App\Filament\Pages\Receipts;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Livewire\ReceiptsWaiting;
use App\Mail\ReceiptMail;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\OrganizationSetting;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptDeliveryService;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptPreflightService;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\SampleLedger;

/**
 * The receipts hub, opened by a signed-in member of staff.
 */
function openReceipts(?User $staff = null): Testable
{
    return Livewire::actingAs($staff ?? User::factory()->create())->test(Receipts::class);
}

/**
 * A donor for the hub, by first name, reached the way the test says.
 *
 * @param  array<string, mixed>  $consent
 */
function hubDonor(string $firstName, ?string $email = null, bool $hasAddress = false, array $consent = []): Constituent
{
    $donor = Constituent::factory()->create(['first_name' => $firstName, 'last_name' => 'Okonkwo', ...$consent]);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => $email]);
    }

    if ($hasAddress) {
        Address::factory()->primary()->create(['household_id' => $donor->household_id]);
    }

    return $donor;
}

/**
 * The receipt of a gift from a donor with an email address, with its email
 * asked for and still on the queue.
 */
function hubReceiptWaitingToBeEmailed(string $firstName): Receipt
{
    $receipt = app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forGift(recordGift(hubDonor($firstName, strtolower($firstName).'@example.org'), 10_000)),
        DeliveryMethod::Email,
    );

    return app(SendReceiptAction::class)->handle($receipt);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    emailIsSetUp();
    Mail::fake();
});

it('sits under Gifts, beside the ledger and batches', function () {
    $this->actingAs(User::factory()->create())
        ->get('/receipts')
        ->assertOk()
        ->assertSeeInOrder(['Ledger', 'Batches', 'Receipts', 'Unacknowledged gifts', 'A posted batch', 'Year-end statements', 'Runs']);
});

it('shows what is waiting for a receipt', function () {
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000);
    recordGift(hubDonor('Bayo', 'bayo@example.org'), 20_000);
    acknowledge(recordGift(hubDonor('Chidi'), 30_000));
    $batch = GiftBatch::factory()->create(['name' => 'Monday mail']);
    recordGift(hubDonor('Dayo'), 40_000, batch: $batch);
    app(PostGiftBatchAction::class)->handle($batch);

    Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(Receipts::class)
        ->assertSeeInOrder(['Unacknowledged gifts', '3', 'A posted batch', '1', 'Batch with gifts still to receipt', 'No run has been started yet.'])
        ->assertDontSeeHtml('data-receipt-readiness');
});

it('draws the tab before it counts what is waiting', function () {
    recordGift(hubDonor('Amara'), 10_000);

    $this->actingAs(User::factory()->create())
        ->get('/receipts')
        ->assertOk()
        ->assertSeeInOrder(['Unacknowledged gifts', 'A posted batch', 'Year-end statements', 'Runs'])
        ->assertSeeHtml('data-receipts-counting')
        ->assertDontSeeHtml('data-receipts-waiting');
});

it('counts what is waiting only for someone who may issue receipts', function () {
    Livewire::withoutLazyLoading()->test(ReceiptsWaiting::class, ['what' => ReceiptsWaiting::GIFTS])->assertForbidden();
    Livewire::actingAs(User::factory()->viewer()->create())->withoutLazyLoading()->test(ReceiptsWaiting::class, ['what' => ReceiptsWaiting::GIFTS])->assertForbidden();
    Livewire::actingAs(User::factory()->finance()->create())->withoutLazyLoading()->test(ReceiptsWaiting::class, ['what' => 'receipts'])->assertForbidden();
});

it('counts what is waiting again when a run starts and when the last one ends', function () {
    $staff = User::factory()->create();
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000);
    $waiting = Livewire::actingAs($staff)->withoutLazyLoading()->test(ReceiptsWaiting::class, ['what' => ReceiptsWaiting::GIFTS])->assertSee('1');
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged, 'status' => ReceiptRunStatus::Running]);
    $page = openReceipts($staff)->assertNotDispatched(ReceiptsWaiting::COUNT_AGAIN);

    $page->call('$refresh')->assertNotDispatched(ReceiptsWaiting::COUNT_AGAIN);
    acknowledge(Gift::query()->sole());
    $run->forceFill(['status' => ReceiptRunStatus::Finished])->save();

    $page->call('$refresh')->assertDispatched(ReceiptsWaiting::COUNT_AGAIN);
    $waiting->dispatch(ReceiptsWaiting::COUNT_AGAIN)->assertSee('0');
    $page->call('$refresh')->assertNotDispatched(ReceiptsWaiting::COUNT_AGAIN);
});

it('says what is missing before receipts can be issued, and starts nothing', function () {
    OrganizationSetting::query()->update(['ein' => null]);
    app(OrganizationSettingsService::class)->forget();
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000);

    openReceipts()
        ->assertSeeHtml('data-receipt-readiness')
        ->callAction('issueUnacknowledged')
        ->assertNotified('That could not be saved');

    $this->assertDatabaseCount('receipt_runs', 0);
    $this->assertDatabaseCount('receipts', 0);
});

it('issues receipts for every unacknowledged gift and reports how each went out', function () {
    $staff = User::factory()->create(['name' => 'Jordan Ellis']);
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000, giftDate: '2026-03-01');
    recordGift(hubDonor('Bayo', hasAddress: true), 20_000, giftDate: '2026-03-02');
    recordGift(hubDonor('Chidi'), 30_000, giftDate: '2026-03-03');

    $page = openReceipts($staff)
        ->callAction('issueUnacknowledged')
        ->assertNotified('Receipts are being issued');

    $run = ReceiptRun::query()->sole();

    expect($run->status)->toBe(ReceiptRunStatus::Finished)
        ->and($run->created_by)->toBe($staff->id)
        ->and($run->only(['issued_count', 'emailed_count', 'print_count', 'held_count']))->toBe([
            'issued_count' => 2,
            'emailed_count' => 1,
            'print_count' => 1,
            'held_count' => 1,
        ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('amara@example.org'));

    $page->assertDispatched(ReceiptsWaiting::COUNT_AGAIN)
        ->assertSeeInOrder(['Runs', 'Receipts for unacknowledged gifts', 'Jordan Ellis', 'Finished', 'See who was held back', 'Download PDF to print'])
        ->assertSeeHtml(route('filament.app.receipt-runs.packet', ['run' => $run]));
});

it('issues the receipts of a posted batch, chosen from those still waiting', function () {
    $batch = GiftBatch::factory()->create(['name' => 'Monday mail']);
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000, batch: $batch);
    recordGift(hubDonor('Bayo', 'bayo@example.org'), 20_000, batch: $batch);
    app(PostGiftBatchAction::class)->handle($batch);
    recordGift(hubDonor('Chidi', 'chidi@example.org'), 30_000);

    openReceipts()
        ->mountAction('issueBatch', ['batch' => $batch->id])
        ->assertSchemaStateSet(['batch' => $batch->id])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Receipts are being issued')
        ->assertSeeInOrder(['Runs', 'Receipts for Monday mail', 'Finished']);

    $this->assertDatabaseHas('receipt_runs', ['type' => ReceiptRunType::Batch->value, 'gift_batch_id' => $batch->id, 'issued_count' => 2, 'emailed_count' => 2]);
    $this->assertDatabaseCount('receipts', 2);
});

it('asks which batch before starting a batch run', function () {
    openReceipts()
        ->callAction('issueBatch')
        ->assertHasFormErrors(['batch' => 'required']);

    $this->assertDatabaseCount('receipt_runs', 0);
});

it('issues the year-end statements for a tax year', function () {
    $ledger = SampleLedger::create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->elena->id, 'email' => 'elena@example.org']);

    openReceipts()
        ->mountAction('issueStatements')
        ->assertSchemaStateSet(['year' => 2025])
        ->setActionData(['year' => 2026])
        ->callMountedAction()
        ->assertNotified('Receipts are being issued')
        ->assertSeeInOrder(['Runs', '2026 giving statements', 'Finished']);

    $this->assertDatabaseHas('receipt_runs', ['type' => ReceiptRunType::AnnualStatements->value, 'tax_year' => 2026, 'recipient_count' => 4, 'issued_count' => 1, 'held_count' => 3]);
    $this->assertDatabaseHas('receipts', ['household_id' => $ledger->household->id, 'email_queued_at' => now(), 'emailed_to' => null]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('elena@example.org'));
});

it('follows a run that is still being worked through', function () {
    ReceiptRun::factory()->create([
        'type' => ReceiptRunType::Unacknowledged,
        'status' => ReceiptRunStatus::Running,
        'recipient_count' => 40,
        'issued_count' => 18,
        'held_count' => 2,
    ]);

    openReceipts()
        ->assertSeeInOrder(['Receipts for unacknowledged gifts', 'In progress', '20 of 40'])
        ->assertSeeHtml('wire:poll.4s');
});

it('says so while a run is still listing whom it will write to', function () {
    ReceiptRun::factory()->forYear(2026)->create([
        'status' => ReceiptRunStatus::Running,
        'recipient_count' => 3_560,
        'listing_cursor' => ['after' => ['James, Carlos', 154_552]],
    ]);

    openReceipts()
        ->assertSeeInOrder(['In progress', 'Listing recipients: 3,560 so far'])
        ->assertDontSee('0 of 3,560')
        ->assertSeeHtml('wire:poll.4s');
});

it('stops polling once every run has finished', function () {
    ReceiptRun::factory()->finished()->create(['type' => ReceiptRunType::Unacknowledged]);

    openReceipts()->assertDontSeeHtml('wire:poll');
});

it('breaks a run down before it starts', function () {
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000, giftDate: '2026-03-01');
    recordGift(hubDonor('Bayo', 'bayo@example.org', hasAddress: true, consent: ['do_not_email' => true]), 20_000, giftDate: '2026-03-02');
    recordGift(hubDonor('Chidi', hasAddress: true), 30_000, giftDate: '2026-03-03');
    recordGift(hubDonor('Dayo'), 40_000, giftDate: '2026-03-04');
    recordGift(hubDonor('Efe', hasAddress: true, consent: ['do_not_mail' => true]), 50_000, giftDate: '2026-03-05');

    $this->view('filament.app.receipts.preflight', [
        'preflight' => app(ReceiptPreflightService::class)->forUnacknowledged(),
        'offersEmail' => true,
        'ready' => true,
    ])->assertSeeInOrder([
        'Ready to email', '1',
        'Need printed mail', '2',
        'Missing a mailing address', '1',
        'No permitted way to send', '1',
        'Who will be held back',
        'Dayo Okonkwo', 'No email address, and no mailing address.',
        'Efe Okonkwo', 'No email address, and Do Not Mail.',
    ])->assertDontSee('data-receipt-readiness', false)
        ->assertDontSee('data-receipt-email-not-set-up', false);
});

it('says before a run starts that nothing can be emailed yet, and prints instead', function () {
    config(['mail.default' => 'log']);
    recordGift(hubDonor('Amara', 'amara@example.org', hasAddress: true), 10_000);

    openReceipts()
        ->mountAction('issueUnacknowledged')
        ->assertMountedActionModalSeeHtml('data-receipt-email-not-set-up')
        ->assertMountedActionModalSee(['DonorOS is not set up to send email', 'Need printed mail'])
        ->callMountedAction()
        ->assertNotified('Receipts are being issued');

    expect(ReceiptRun::query()->sole()->only(['issued_count', 'emailed_count', 'print_count']))
        ->toBe(['issued_count' => 1, 'emailed_count' => 0, 'print_count' => 1]);
    Mail::assertNothingQueued();
});

it('starts a run too large to break down first, and says the run will count how each went out', function () {
    app()->bind(ReceiptPreflightService::class, fn ($app) => new ReceiptPreflightService(
        $app->make(ReceiptDeliveryService::class),
        $app->make(OrganizationSettingsService::class),
        mostBrokenDown: 1,
    ));
    recordGift(hubDonor('Amara', 'amara@example.org'), 10_000, giftDate: '2026-03-01');
    recordGift(hubDonor('Bayo', hasAddress: true), 20_000, giftDate: '2026-03-02');

    openReceipts()
        ->mountAction('issueUnacknowledged')
        ->assertMountedActionModalSeeHtml('data-receipt-run-not-broken-down')
        ->assertMountedActionModalSee(['This is a large run', 'how many went to email, how many went into the PDF to print'])
        ->assertMountedActionModalDontSee('Ready to email')
        ->callMountedAction()
        ->assertNotified('Receipts are being issued');

    expect(ReceiptRun::query()->sole()->only(['issued_count', 'emailed_count', 'print_count']))
        ->toBe(['issued_count' => 2, 'emailed_count' => 1, 'print_count' => 1]);
});

it('says when nothing is waiting, and asks for a choice before there is one', function (Closure $preflight, string $message) {
    $this->view('filament.app.receipts.preflight', ['preflight' => $preflight(), 'offersEmail' => true, 'ready' => true])->assertSee($message);
})->with([
    'nothing waiting' => [fn () => app(ReceiptPreflightService::class)->forUnacknowledged(), 'Nothing is waiting for a receipt here.'],
    'no choice yet' => [fn () => null, 'Choose what to receipt to see how each one will go out.'],
]);

it('says how many receipts are waiting to be emailed, and follows them until they have gone', function () {
    $amara = hubReceiptWaitingToBeEmailed('Amara');
    $bayo = hubReceiptWaitingToBeEmailed('Bayo');

    openReceipts()
        ->assertSee('2 receipts are waiting to be emailed.')
        ->assertSeeHtml('wire:poll.4s')
        ->assertDontSee('could not be emailed');

    app(RecordReceiptEmailAction::class)->sent($amara, 'amara@example.org');

    openReceipts()->assertSee('1 receipt is waiting to be emailed.');

    app(RecordReceiptEmailAction::class)->sent($bayo, 'bayo@example.org');

    openReceipts()
        ->assertDontSee('waiting to be emailed')
        ->assertDontSeeHtml('wire:poll');
});

it('says how many receipts could not be emailed, and lists each with its donor and its PDF', function () {
    $amara = hubReceiptWaitingToBeEmailed('Amara');
    hubReceiptWaitingToBeEmailed('Bayo');
    app(RecordReceiptEmailAction::class)->failed($amara);

    openReceipts()
        ->assertSeeInOrder(['1 receipt could not be emailed in the last 30 days', 'The mail provider did not accept the message.', 'See which'])
        ->mountAction('notEmailed')
        ->assertMountedActionModalSee(['Receipts that could not be emailed', 'No. 000001', 'Amara Okonkwo', 'Dec 12, 2026'])
        ->assertMountedActionModalSeeHtml([
            ConstituentResource::getUrl('view', ['record' => $amara->constituent_id]),
            route('filament.app.receipts.pdf', ['receipt' => $amara]),
        ])
        ->assertMountedActionModalDontSee('Bayo Okonkwo');
});

it('leads from a joint statement that could not be emailed to the member the household is written to', function () {
    $ledger = SampleLedger::create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->elena->id, 'email' => 'elena@example.org']);
    $statement = app(SendReceiptAction::class)->handle(app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forHouseholdYear($ledger->household, 2026),
        DeliveryMethod::Email,
    ));
    app(RecordReceiptEmailAction::class)->failed($statement);

    openReceipts()
        ->mountAction('notEmailed')
        ->assertMountedActionModalSee($statement->recipient_name)
        ->assertMountedActionModalSeeHtml(ConstituentResource::getUrl('view', ['record' => $ledger->elena->id]))
        ->assertMountedActionModalDontSeeHtml(ConstituentResource::getUrl('view', ['record' => $ledger->david->id]));
});

it('no longer lists a failure that was put right, a receipt that was voided, or one from before the days it shows', function () {
    $record = app(RecordReceiptEmailAction::class);
    $sentAgain = hubReceiptWaitingToBeEmailed('Amara');
    $voided = hubReceiptWaitingToBeEmailed('Bayo');
    $old = hubReceiptWaitingToBeEmailed('Chidi');
    $record->failed($sentAgain);
    $record->failed($voided);
    $record->failed($old);

    openReceipts()->assertSee('3 receipts could not be emailed in the last 30 days');

    $record->sent(app(SendReceiptAction::class)->handle($sentAgain), 'amara@example.org');
    app(VoidReceiptAction::class)->handle($voided, 'Issued in error');

    openReceipts()
        ->assertSee('1 receipt could not be emailed in the last 30 days')
        ->mountAction('notEmailed')
        ->assertMountedActionModalSee('Chidi Okonkwo')
        ->assertMountedActionModalDontSee(['Amara Okonkwo', 'Bayo Okonkwo']);

    $this->travelTo('2027-01-12 10:00:01');

    openReceipts()->assertDontSee('could not be emailed');
    expect($old->refresh()->couldNotBeEmailed())->toBeTrue();
});

it('heads a run\'s email column with what it counts: receipts handed to email', function () {
    ReceiptRun::factory()->finished()->create(['type' => ReceiptRunType::Unacknowledged]);

    openReceipts()
        ->assertSeeInOrder(['Issued', 'To email', 'To print', 'Held back'])
        ->assertDontSee('Emailed');
});

it('lists who a run held back, and why', function () {
    $this->view('filament.app.receipts.exceptions', [
        'exceptions' => [['name' => 'Dayo Okonkwo', 'reason' => 'No email address, and no mailing address.']],
    ])->assertSeeInOrder(['Dayo Okonkwo', 'No email address, and no mailing address.']);
});
