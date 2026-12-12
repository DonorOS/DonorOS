<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Enums\ConstituentType;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Filament\Pages\Receipts;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\GiftBatches\Pages\EnterGiftBatch;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Dashboard\HomeDashboardService;
use App\Services\Gifts\GiftBatchSummaryService;
use App\Services\Money\MoneyService;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The entry workspace of a batch, opened by a signed-in member of staff.
 */
function enterBatch(GiftBatch $batch, ?User $staff = null): Testable
{
    Repeater::fake();

    return Livewire::actingAs($staff ?? User::factory()->create())
        ->test(EnterGiftBatch::class, ['record' => $batch->getRouteKey()]);
}

/**
 * An open batch dated for deposit on December 12, 2026, whose rows start
 * with the General Fund.
 */
function mailBatch(mixed ...$attributes): GiftBatch
{
    return GiftBatch::factory()->create([
        'deposit_date' => '2026-12-12',
        'default_fund_id' => Fund::factory()->create(['name' => 'General Fund'])->id,
        ...$attributes,
    ]);
}

/**
 * Key one check into the row and press Enter.
 */
function keyCheck(Testable $page, Constituent $donor, string $amount, ?string $checkNumber = null): Testable
{
    return $page
        ->call('chooseDonor', $donor->id)
        ->set('entry.amount', $amount)
        ->set('entry.check_number', (string) $checkNumber)
        ->call('addGift');
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('saves a check as a draft gift in the batch as soon as it is added', function () {
    $staff = User::factory()->create();
    $batch = mailBatch();
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    keyCheck(enterBatch($batch, $staff), $ada, '1,250.50', '1042')
        ->assertHasNoErrors()
        ->assertDispatched('batch-row-saved')
        ->assertSet('entry.donor_id', null)
        ->assertSet('entry.amount', '')
        ->assertSet('entry.check_number', '')
        ->assertSet('entry.gift_date', '2026-12-12')
        ->assertSee('Ada Lovelace')
        ->assertSee('1 gift saved');

    $gift = Gift::query()->sole();

    expect($gift->only(['batch_id', 'donor_id', 'amount_cents', 'currency', 'check_number', 'created_by']))->toBe([
        'batch_id' => $batch->id,
        'donor_id' => $ada->id,
        'amount_cents' => 125_050,
        'currency' => 'USD',
        'check_number' => '1042',
        'created_by' => $staff->id,
    ])
        ->and([$gift->status, $gift->payment_method, $gift->gift_date->toDateString()])->toBe([GiftStatus::Draft, PaymentMethod::Check, '2026-12-12'])
        ->and($gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))->toBe([
            'fund_id' => $batch->default_fund_id,
            'campaign_id' => null,
            'amount_cents' => 125_050,
        ]);
});

it('shows every saved check when the batch is opened again', function () {
    $batch = mailBatch();
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), '100.00', '1042');
    keyCheck($page, Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), '250.00', '88');
    keyCheck($page, Constituent::factory()->create(['first_name' => 'Mary', 'last_name' => 'Somerville']), '75.25', '301');

    enterBatch($batch)
        ->assertSee(['Mary Somerville', 'Grace Hopper', 'Ada Lovelace'])
        ->assertSeeInOrder(['$75.25', '$250.00', '$100.00'])
        ->assertSee('All 3 gifts saved')
        ->assertSee('$425.25');

    $this->assertDatabaseCount('gifts', 3);
    expect(Gift::query()->where('batch_id', $batch->id)->where('status', GiftStatus::Draft)->count())->toBe(3);
});

it('starts each row from the defaults of the batch', function () {
    $campaign = Campaign::factory()->create();
    $batch = mailBatch(deposit_date: '2026-12-09', default_campaign_id: $campaign->id);

    enterBatch($batch)
        ->assertSet('entry.gift_date', '2026-12-09')
        ->assertSet('entry.fund_id', $batch->default_fund_id)
        ->assertSet('entry.campaign_id', $campaign->id)
        ->assertSet('entry.donor_id', null);
});

it('keeps the row and saves nothing when it is incomplete', function (Closure $fill, string $field, string $message) {
    $page = $fill(enterBatch(mailBatch()), Constituent::factory()->create());

    $page->call('addGift')
        ->assertHasErrors([$field])
        ->assertSee($message)
        ->assertNotDispatched('batch-row-saved');

    $this->assertDatabaseCount('gifts', 0);
})->with([
    'no donor' => [fn (Testable $page, Constituent $donor) => $page->set('entry.amount', '50.00'), 'entry.donor_id', 'Choose who the gift is from.'],
    'no amount' => [fn (Testable $page, Constituent $donor) => $page->call('chooseDonor', $donor->id), 'entry.amount', 'Enter the amount.'],
    'an amount that is not money' => [fn (Testable $page, Constituent $donor) => $page->call('chooseDonor', $donor->id)->set('entry.amount', '12.345'), 'entry.amount', 'Enter an amount such as 1,250.00.'],
    'a zero amount' => [fn (Testable $page, Constituent $donor) => $page->call('chooseDonor', $donor->id)->set('entry.amount', '0.00'), 'entry.amount', 'Enter an amount such as 1,250.00.'],
    'no fund' => [fn (Testable $page, Constituent $donor) => $page->call('chooseDonor', $donor->id)->set('entry.amount', '50.00')->set('entry.fund_id', null), 'entry.fund_id', 'Choose a fund.'],
]);

it('saves a row once when the same row is sent again', function () {
    $batch = mailBatch();
    $ada = Constituent::factory()->create();
    $page = enterBatch($batch);
    $row = [...$page->get('entry'), 'donor_id' => $ada->id, 'amount' => '40.00', 'check_number' => '7'];

    $page->set('entry', $row)->call('addGift')->assertDispatched('batch-row-saved');
    $page->set('entry', $row)->call('addGift')->assertDispatched('batch-row-saved')->assertSet('entry.amount', '');

    expect(Gift::query()->where('batch_id', $batch->id)->pluck('amount_cents')->all())->toBe([4_000]);
});

it('finds a donor by name, household, or email as it is typed', function (string $typed) {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $ada->household->update(['name' => 'The Byron Household']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'ada@analytical.example']);
    Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    enterBatch(mailBatch())
        ->set('donorSearch', $typed)
        ->assertSee('Ada Lovelace')
        ->assertDontSee('Grace Hopper')
        ->assertSee('New constituent');
})->with([
    'name' => ['lovelace ada'],
    'household' => ['byron'],
    'email' => ['ada@analytical'],
]);

it('chooses a donor and moves on to the amount', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    enterBatch(mailBatch())
        ->set('donorSearch', 'ada')
        ->call('chooseDonor', $ada->id)
        ->assertSet('entry.donor_id', $ada->id)
        ->assertSet('donorSearch', '')
        ->assertDispatched('batch-focus', field: 'amount')
        ->assertSee('Ada Lovelace')
        ->assertSee('Change');
});

it('creates a new constituent without leaving the batch', function () {
    $batch = mailBatch();

    $page = enterBatch($batch)
        ->set('donorSearch', 'Grace Brewster Hopper')
        ->call('startNewDonor')
        ->assertSet('newDonor.first_name', 'Grace Brewster')
        ->assertSet('newDonor.last_name', 'Hopper')
        ->set('newDonor.email', 'grace@navy.example')
        ->call('createDonor')
        ->assertHasNoErrors()
        ->assertSet('newDonor', null)
        ->assertDispatched('batch-focus', field: 'amount');

    $grace = Constituent::query()->sole();

    expect($grace->only(['type', 'first_name', 'last_name', 'display_name']))->toBe([
        'type' => ConstituentType::Individual,
        'first_name' => 'Grace Brewster',
        'last_name' => 'Hopper',
        'display_name' => 'Grace Brewster Hopper',
    ])
        ->and($grace->household)->not->toBeNull()
        ->and($grace->primaryEmail?->email)->toBe('grace@navy.example');

    $page->assertSet('entry.donor_id', $grace->id)
        ->set('entry.amount', '500.00')
        ->call('addGift')
        ->assertDispatched('batch-row-saved');

    $this->assertDatabaseHas('gifts', ['batch_id' => $batch->id, 'donor_id' => $grace->id, 'amount_cents' => 50_000, 'status' => GiftStatus::Draft]);
});

it('creates an organization from the quick form', function () {
    enterBatch(mailBatch())
        ->set('donorSearch', 'Analytical Engine Society')
        ->call('startNewDonor')
        ->set('newDonor.type', 'organization')
        ->assertSet('newDonor.organization_name', 'Analytical Engine Society')
        ->call('createDonor')
        ->assertHasNoErrors();

    $society = Constituent::query()->sole();

    expect([$society->type, $society->display_name, $society->household_id])->toBe([ConstituentType::Organization, 'Analytical Engine Society', null]);
});

it('starts the quick form with an email address when one was typed', function () {
    enterBatch(mailBatch())
        ->set('donorSearch', 'grace@navy.example')
        ->call('startNewDonor')
        ->assertSet('newDonor.email', 'grace@navy.example')
        ->assertSet('newDonor.first_name', '')
        ->assertSet('newDonor.last_name', '');
});

it('asks for a name before creating a constituent', function (array $state, string $field, string $message) {
    enterBatch(mailBatch())
        ->call('startNewDonor')
        ->set('newDonor', [...['type' => 'individual', 'first_name' => '', 'last_name' => '', 'organization_name' => '', 'email' => ''], ...$state])
        ->call('createDonor')
        ->assertHasErrors([$field])
        ->assertSee($message);

    $this->assertDatabaseCount('constituents', 0);
})->with([
    'a person with no name' => [[], 'newDonor.last_name', 'Enter a first or last name.'],
    'an organization with no name' => [['type' => 'organization'], 'newDonor.organization_name', 'Enter the organization\'s name.'],
    'a malformed email address' => [['first_name' => 'Grace', 'email' => 'not-an-address'], 'newDonor.email', 'Enter a valid email address.'],
]);

it('warns, without refusing, when the donor and check number are already in the batch', function () {
    $batch = mailBatch();
    $ada = Constituent::factory()->create();
    $page = enterBatch($batch);
    keyCheck($page, $ada, '125.00', '1042');

    $page->call('chooseDonor', $ada->id)
        ->set('entry.check_number', '1042')
        ->assertSee('Check 1042 from this donor is already in this batch: $125.00 on Dec 12, 2026.')
        ->assertSee('You can still add it.')
        ->set('entry.amount', '125.00')
        ->call('addGift')
        ->assertDispatched('batch-row-saved')
        ->assertNotified('This check may have been entered twice')
        ->assertSee('Check entered twice');

    expect(Gift::query()->where('batch_id', $batch->id)->where('check_number', '1042')->count())->toBe(2);
});

it('warns when the check was recorded on a recent gift outside the batch', function () {
    $ada = Constituent::factory()->create();
    recordGift($ada, 30_000, checkNumber: '5001', giftDate: '2026-10-02');

    enterBatch(mailBatch())
        ->call('chooseDonor', $ada->id)
        ->set('entry.check_number', '5001')
        ->assertSee('Check 5001 from this donor was already recorded: $300.00 on Oct 2, 2026.');
});

it('gives no duplicate warning for a new check number', function () {
    $batch = mailBatch();
    $ada = Constituent::factory()->create();
    $page = enterBatch($batch);
    keyCheck($page, $ada, '125.00', '1042');

    keyCheck($page, $ada, '125.00', '1043')
        ->assertNotNotified('This check may have been entered twice')
        ->assertDontSee('Check entered twice');
});

it('shows the batch as balanced when it meets its control totals', function () {
    $batch = mailBatch(expected_count: 2, expected_total_cents: 15_000);
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00');

    $page->assertDontSee('Balanced')
        ->assertSee('$50.00 to go')
        ->assertSee('1 gift to go');

    keyCheck($page, Constituent::factory()->create(), '50.00')
        ->assertSee('Balanced')
        ->assertDontSee('to go');
});

it('shows how far a batch has run over its control totals', function () {
    $batch = mailBatch(expected_count: 1, expected_total_cents: 10_000);
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00');

    keyCheck($page, Constituent::factory()->create(), '25.50')
        ->assertSee('$25.50 over')
        ->assertSee('1 gift over')
        ->assertDontSee('Balanced');
});

it('says when a batch has no control totals', function () {
    enterBatch(mailBatch())->assertSee('No control totals set');
});

it('edits a draft row in place', function () {
    $batch = mailBatch();
    $ada = Constituent::factory()->create();
    $building = Fund::factory()->create();
    $page = enterBatch($batch);
    keyCheck($page, $ada, '100.00', '1042');
    $gift = Gift::query()->sole();

    $page->callAction('editRow', data: ['amount' => '175.00', 'check_number' => '1044', 'fund_id' => $building->id, 'memo' => 'Corrected from the check image'], arguments: ['gift' => $gift->id])
        ->assertHasNoFormErrors()
        ->assertNotified('Gift updated')
        ->assertSee('$175.00');

    expect($gift->refresh()->only(['amount_cents', 'check_number', 'memo', 'batch_id']))->toBe([
        'amount_cents' => 17_500,
        'check_number' => '1044',
        'memo' => 'Corrected from the check image',
        'batch_id' => $batch->id,
    ])
        ->and($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->designations()->sole()->only(['fund_id', 'amount_cents']))->toBe(['fund_id' => $building->id, 'amount_cents' => 17_500]);
});

it('removes a mistaken draft row', function () {
    $batch = mailBatch();
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00');
    keyCheck($page, Constituent::factory()->create(), '60.00');
    $mistake = Gift::query()->where('amount_cents', 10_000)->sole();

    $page->callAction('deleteRow', arguments: ['gift' => $mistake->id])
        ->assertNotified('Gift removed')
        ->assertSee('1 gift saved')
        ->assertDontSee('$100.00');

    $this->assertModelMissing($mistake);
    $this->assertDatabaseCount('gift_designations', 1);
});

it('does not act on a gift from another batch', function () {
    $elsewhere = recordGift(Constituent::factory()->create(), 10_000, batch: GiftBatch::factory()->create());
    $batch = mailBatch();

    enterBatch($batch)->mountAction('editRow', ['gift' => $elsewhere->id]);
    enterBatch($batch)->callAction('deleteRow', arguments: ['gift' => $elsewhere->id]);

    expect($elsewhere->refresh()->amount_cents)->toBe(10_000);
});

it('records a split gift with a memo from the full form, starting from the row', function () {
    $batch = mailBatch();
    $ada = Constituent::factory()->create();
    $building = Fund::factory()->create();

    enterBatch($batch)
        ->call('chooseDonor', $ada->id)
        ->set('entry.amount', '1,000.00')
        ->set('entry.check_number', '2200')
        ->mountAction('details')
        ->assertSchemaStateSet(['donor_id' => $ada->id, 'check_number' => '2200', 'gift_date' => '2026-12-12', 'fund_id' => $batch->default_fund_id])
        ->fillForm([
            'split' => true,
            'designations' => [
                ['fund_id' => $building->id, 'campaign_id' => null, 'amount' => '600.25'],
                ['fund_id' => $batch->default_fund_id, 'campaign_id' => null, 'amount' => '399.75'],
            ],
            'memo' => 'Half for the roof',
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertDispatched('batch-row-saved')
        ->assertSet('entry.amount', '')
        ->assertSee('Split');

    $gift = Gift::query()->sole();

    expect($gift->only(['batch_id', 'amount_cents', 'check_number', 'memo']))->toBe([
        'batch_id' => $batch->id,
        'amount_cents' => 100_000,
        'check_number' => '2200',
        'memo' => 'Half for the roof',
    ])
        ->and($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->designations()->orderBy('id')->pluck('amount_cents')->all())->toBe([60_025, 39_975]);
});

it('repeats the fund, campaign, and date of the last row', function () {
    $batch = mailBatch();
    $building = Fund::factory()->create();
    $campaign = Campaign::factory()->create();
    $page = enterBatch($batch)
        ->set('entry.fund_id', $building->id)
        ->set('entry.campaign_id', $campaign->id)
        ->set('entry.gift_date', '2026-12-01');
    keyCheck($page, Constituent::factory()->create(), '10.00');

    $page->assertSet('entry.fund_id', $batch->default_fund_id)
        ->call('repeatLast')
        ->assertSet('entry.fund_id', $building->id)
        ->assertSet('entry.campaign_id', $campaign->id)
        ->assertSet('entry.gift_date', '2026-12-01');
});

it('changes the header of the batch from its settings', function () {
    $batch = mailBatch();
    $building = Fund::factory()->create();

    enterBatch($batch)
        ->callAction('settings', data: [
            'name' => 'Gala checks',
            'deposit_date' => '2026-12-15',
            'default_fund_id' => $building->id,
            'expected_count' => 50,
            'expected_total' => '12,500.00',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('Batch settings saved');

    $this->assertDatabaseHas('gift_batches', [
        'id' => $batch->id,
        'name' => 'Gala checks',
        'deposit_date' => '2026-12-15',
        'default_fund_id' => $building->id,
        'expected_count' => 50,
        'expected_total_cents' => 1_250_000,
    ]);
});

it('posts a balanced batch after the review and locks it', function () {
    $staff = User::factory()->create();
    $batch = mailBatch(expected_count: 2, expected_total_cents: 15_000);
    $page = enterBatch($batch, $staff);
    keyCheck($page, Constituent::factory()->create(), '100.00');
    keyCheck($page, Constituent::factory()->create(), '50.00');

    $page->mountAction('post')
        ->assertFormFieldHidden('accept_variance')
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Batch posted')
        ->assertRedirect(GiftBatchResource::getUrl('enter', ['record' => $batch]));

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Posted, 'posted_by' => $staff->id]);
    expect(Gift::query()->where('batch_id', $batch->id)->pluck('status')->all())->toBe([GiftStatus::Posted, GiftStatus::Posted]);
});

it('asks for confirmation before posting a batch that differs from its control totals', function () {
    $batch = mailBatch(expected_count: 3, expected_total_cents: 20_000);
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00');
    keyCheck($page, Constituent::factory()->create(), '50.00');

    $page->mountAction('post')
        ->assertFormFieldVisible('accept_variance')
        ->callMountedAction()
        ->assertHasFormErrors(['accept_variance' => 'accepted']);

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Posted]);

    $page->fillForm(['accept_variance' => true])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Batch posted');

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Posted, 'expected_total_cents' => 20_000]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Draft]);
});

it('reviews a balanced batch by count, total, and fund', function () {
    $batch = mailBatch(expected_count: 2, expected_total_cents: 15_000);
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch, designations: [new DesignationData(Fund::factory()->create(['name' => 'Building Fund']))]);
    recordGift(Constituent::factory()->create(), 5_000, batch: $batch, designations: [new DesignationData($batch->defaultFund)]);

    $this->view('filament.app.batches.review', ['summary' => app(GiftBatchSummaryService::class)->for($batch), 'money' => app(MoneyService::class)])
        ->assertSeeInOrder(['2', 'of 2 expected', '$150.00', 'of $150.00 expected'])
        ->assertSee('Balanced. The count and the total match the control totals.')
        ->assertSeeInOrder(['Building Fund', '$100.00', 'General Fund', '$50.00'])
        ->assertDontSee('differs from its control totals');
});

it('reviews a batch that differs from its control totals with the exact differences', function () {
    $batch = mailBatch(expected_count: 3, expected_total_cents: 20_000);
    $ada = Constituent::factory()->create();
    recordGift($ada, 10_000, batch: $batch, checkNumber: '1042');
    recordGift($ada, 5_000, batch: $batch, checkNumber: '1042');

    $this->view('filament.app.batches.review', ['summary' => app(GiftBatchSummaryService::class)->for($batch), 'money' => app(MoneyService::class)])
        ->assertSee('This batch differs from its control totals')
        ->assertSee('The total is $50.00 under the control total.')
        ->assertSee('There is 1 gift fewer than expected.')
        ->assertSee('2 gifts share a donor and a check number with another gift in this batch.')
        ->assertDontSee('Balanced.');
});

it('does not post an empty batch', function () {
    $batch = mailBatch();

    enterBatch($batch)
        ->callAction('post')
        ->assertNotified('That could not be saved');

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open]);
});

it('takes no more entry once the batch is posted', function () {
    $batch = mailBatch();
    $ada = Constituent::factory()->create();
    $page = enterBatch($batch);
    keyCheck($page, $ada, '100.00', '1042');
    $page->callAction('post');
    $gift = Gift::query()->sole();

    $locked = enterBatch($batch)
        ->assertSee('This batch is posted.')
        ->assertDontSee('Enter saves the gift')
        ->assertActionHidden('post')
        ->assertActionHidden('settings');

    $locked->set('entry', [...$locked->get('entry'), 'donor_id' => $ada->id, 'amount' => '25.00'])
        ->call('addGift')
        ->assertNotified('That could not be saved')
        ->assertNotDispatched('batch-row-saved');
    enterBatch($batch)
        ->callAction('editRow', data: ['amount' => '999.00'], arguments: ['gift' => $gift->id])
        ->assertNotified('That could not be saved');
    enterBatch($batch)
        ->callAction('deleteRow', arguments: ['gift' => $gift->id])
        ->assertNotified('That could not be saved');

    expect(Gift::query()->pluck('amount_cents')->all())->toBe([10_000])
        ->and($gift->refresh()->status)->toBe(GiftStatus::Posted);
});

it('keeps drafts out of the revenue on Home until the batch is posted', function () {
    $batch = mailBatch();
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00');
    keyCheck($page, Constituent::factory()->create(), '50.00');

    expect(app(HomeDashboardService::class)->kpis()->raisedCents)->toBe(0);

    $page->callAction('post');

    expect(app(HomeDashboardService::class)->kpis()->raisedCents)->toBe(15_000);
});

it('closes a balanced batch for review and reopens it', function () {
    $batch = mailBatch(expected_count: 1, expected_total_cents: 10_000);
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00');

    $page->callAction('close')->assertNotified('Batch closed');

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Closed]);

    enterBatch($batch)
        ->assertSee('This batch is closed for review.')
        ->callAction('reopen')
        ->assertNotified('Batch reopened');

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open]);
});

it('discards an empty batch and returns to the list', function () {
    $batch = mailBatch();

    enterBatch($batch)
        ->callAction('discardBatch')
        ->assertNotified('Batch discarded')
        ->assertRedirect(GiftBatchResource::getUrl());

    $this->assertModelMissing($batch);
});

it('offers to discard a batch only while it is empty', function () {
    $batch = mailBatch();
    $page = enterBatch($batch)->assertActionVisible('discardBatch');

    keyCheck($page, Constituent::factory()->create(), '100.00');

    enterBatch($batch)->assertActionHidden('discardBatch');
});

it('serves the workspace to signed-in staff only', function () {
    $batch = mailBatch(name: 'Monday mail');

    $this->get(GiftBatchResource::getUrl('enter', ['record' => $batch]))->assertRedirect();

    $this->actingAs(User::factory()->create())
        ->get(GiftBatchResource::getUrl('enter', ['record' => $batch]))
        ->assertOk()
        ->assertSee('Monday mail')
        ->assertSee('Each gift is saved as you add it');
});

it('offers the deposit summary, the export, and receipts once a batch is posted', function () {
    $batch = mailBatch(name: 'Monday mail');
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(), '100.00', '1042');

    $page->assertActionVisible('depositSummary')
        ->assertActionHasUrl('depositSummary', route('filament.app.gift-batches.deposit-summary', ['batch' => $batch]))
        ->assertActionHidden('issueReceipts')
        ->assertActionHidden('export');

    $page->callAction('post');

    enterBatch($batch)
        ->assertActionVisible('depositSummary')
        ->assertActionVisible('export')
        ->assertActionVisible('issueReceipts')
        ->assertActionHasUrl('issueReceipts', Receipts::getUrl(['action' => 'issueBatch', 'actionArguments' => ['batch' => $batch->id]]))
        ->assertSee('Print the deposit summary to send with the deposit, then issue the receipts.');
});

it('has no deposit summary for a batch with nothing in it', function () {
    enterBatch(mailBatch())->assertActionHidden('depositSummary');
});

it('exports a posted batch as a CSV of its deposit', function () {
    $batch = mailBatch();
    $page = enterBatch($batch);
    keyCheck($page, Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), '100.00', '1042');
    keyCheck($page, Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), '1,250.50', '987');
    $page->callAction('post');

    enterBatch($batch)
        ->callAction('export')
        ->assertFileDownloaded("deposit-batch-{$batch->id}.csv", implode("\n", [
            '"Check number","Received from","Payment method","Gift date",Fund,Amount',
            '987,"Grace Hopper",Check,2026-12-12,"General Fund",1250.50',
            '1042,"Ada Lovelace",Check,2026-12-12,"General Fund",100.00',
            '',
        ]));
});
