<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Enums\AddressOwner;
use App\Enums\AddressType;
use App\Enums\AffiliationRole;
use App\Enums\ConnectionRole;
use App\Enums\HouseholdRole;
use App\Enums\InteractionType;
use App\Enums\ProfileScope;
use App\Enums\SoftCreditType;
use App\Enums\TimelineFilter;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Constituents\Pages\ViewConstituent;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Interaction;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Models\Tag;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * A constituent's profile, opened by a signed-in member of staff.
 */
function viewProfile(Constituent $constituent, ProfileScope $scope = ProfileScope::Individual, ?User $staff = null): Testable
{
    return Livewire::actingAs($staff ?? User::factory()->create())
        ->withQueryParams(['scope' => $scope->value])
        ->test(ViewConstituent::class, ['record' => $constituent->getRouteKey()]);
}

/**
 * Ada and William, who share the Lovelace household.
 *
 * @return array{Constituent, Constituent}
 */
function lovelaces(): array
{
    $household = Household::factory()->create([
        'name' => 'Lovelace Household',
        'formal_salutation' => 'Ada and William Lovelace',
        'informal_salutation' => 'Ada and William',
    ]);

    return [
        Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']),
        Constituent::factory()->inHousehold($household)->create(['first_name' => 'William', 'last_name' => 'Lovelace']),
    ];
}

it('offers the individual and household views to someone who shares a household', function () {
    [$ada] = lovelaces();

    viewProfile($ada)
        ->assertSeeHtml('aria-label="View as"')
        ->assertSeeInOrder(['View as', 'Individual', 'Household', 'Lifetime giving'])
        ->assertSee('Ada Lovelace')
        ->assertSee('Dear Ada and William');
});

it('hides the household view from someone on their own and from an organization', function (Closure $constituent) {
    viewProfile($constituent())
        ->assertDontSeeHtml('aria-label="View as"')
        ->assertDontSee('Household lifetime giving')
        ->assertSee('Lifetime giving');
})->with([
    'a person in a household of one' => [fn () => Constituent::factory()->create()],
    'an organization' => [fn () => Constituent::factory()->organization()->create()],
]);

it('shows the individual view when a household view is asked for but does not apply', function (Closure $constituent) {
    viewProfile($constituent(), ProfileScope::Household)
        ->assertDontSeeHtml('aria-label="View as"')
        ->assertDontSee('Household lifetime giving')
        ->assertDontSee('Saved to the household.');
})->with([
    'a person in a household of one' => [fn () => Constituent::factory()->create()],
    'an organization' => [fn () => Constituent::factory()->organization()->create()],
]);

it('rolls the household up without counting a gift twice', function () {
    $this->travelTo('2026-12-12 10:00:00');
    [$ada, $william] = lovelaces();
    $foundation = Constituent::factory()->organization()->create(['organization_name' => 'Babbage Foundation']);

    recordGift($ada, 10_000, giftDate: '2026-02-01', softCredits: [new SoftCreditData($william, SoftCreditType::HouseholdMember)]);
    recordGift($william, 2_500, giftDate: '2025-06-01', fairMarketValueCents: 1_000);
    recordGift($foundation, 40_000, giftDate: '2026-03-01', softCredits: [
        new SoftCreditData($ada, SoftCreditType::DafAdvisor),
        new SoftCreditData($william, SoftCreditType::DafAdvisor),
    ]);

    viewProfile($ada, ProfileScope::Household)
        ->assertSee('Lovelace Household')
        ->assertSee('Ada and William Lovelace')
        ->assertSeeInOrder([
            'Household lifetime giving', '$125.00', '2 gifts',
            '2026 to date', '$100.00',
            'Tax-deductible', '$115.00',
            'Soft-credited influence', '$400.00',
            'Recognition for gifts others made. Not revenue and not tax-deductible.',
        ]);

    viewProfile($ada)
        ->assertSeeInOrder(['Lifetime giving', '$100.00', '1 gift', 'Tax-deductible', '$100.00', 'Soft-credited influence', '$400.00']);

    viewProfile($william)
        ->assertSeeInOrder(['Lifetime giving', '$25.00', '1 gift', 'Tax-deductible', '$15.00', 'Soft-credited influence', '$500.00']);

    expect(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(52_500);
});

it('switches between the individual and the household without leaving the page', function () {
    [$ada, $william] = lovelaces();
    recordGift($ada, 10_000);
    recordGift($william, 2_500);

    viewProfile($ada)
        ->assertSeeInOrder(['Lifetime giving', '$100.00'])
        ->set('scope', ProfileScope::Household->value)
        ->assertSeeInOrder(['Household lifetime giving', '$125.00'])
        ->set('scope', ProfileScope::Individual->value)
        ->assertSeeInOrder(['Lifetime giving', '$100.00']);
});

it('merges each member\'s activity into the household timeline, once', function () {
    [$ada, $william] = lovelaces();
    recordGift($ada, 10_000, giftDate: '2026-02-01', softCredits: [new SoftCreditData($william, SoftCreditType::HouseholdMember)]);
    recordGift($william, 2_500, giftDate: '2026-03-01');
    Interaction::factory()->create(['constituent_id' => $william->id, 'subject' => 'Thank-you call', 'occurred_at' => '2026-04-01 09:00:00']);

    $household = viewProfile($ada, ProfileScope::Household)
        ->assertSeeInOrder(['Thank-you call', '$25.00', '$100.00', 'Soft credit to William Lovelace']);

    expect(substr_count($household->html(), 'soft credit</span>'))->toBe(0);

    viewProfile($william)
        ->assertSeeInOrder(['Thank-you call', '$25.00', '$100.00', 'soft credit', 'For a $100.00 gift from', 'Ada Lovelace', 'Recognition only']);
});

it('filters the timeline', function () {
    $ada = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create(['organization_name' => 'Babbage Foundation']);
    recordGift($ada, 10_000, memo: 'Own gift');
    recordGift($employer, 7_500, softCredits: [new SoftCreditData($ada, SoftCreditType::EmployerMatch)]);
    Interaction::factory()->create(['constituent_id' => $ada->id, 'subject' => 'Thank-you call']);

    viewProfile($ada)
        ->assertSee(['$100.00', 'Babbage Foundation', 'Thank-you call'])
        ->set('filter', TimelineFilter::Gifts->value)
        ->assertDontSee(['Babbage Foundation', 'Thank-you call'])
        ->set('filter', TimelineFilter::SoftCredits->value)
        ->assertSee('Babbage Foundation')
        ->assertDontSee('Thank-you call')
        ->set('filter', TimelineFilter::Interactions->value)
        ->assertSee('Thank-you call')
        ->assertDontSee('Babbage Foundation');
});

it('shows a page of the timeline and more on request', function () {
    $ada = Constituent::factory()->create();
    Interaction::factory()->count(25)->create(['constituent_id' => $ada->id, 'occurred_at' => '2026-06-01 09:00:00']);
    Interaction::factory()->create(['constituent_id' => $ada->id, 'subject' => 'The earliest note', 'occurred_at' => '2026-01-01 09:00:00']);

    viewProfile($ada)
        ->assertDontSee('The earliest note')
        ->assertSee('Show earlier activity')
        ->call('showMore')
        ->assertSee('The earliest note')
        ->assertDontSee('Show earlier activity');
});

it('adds a note to the timeline from the composer', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $staff = User::factory()->create(['name' => 'Morgan Reyes']);
    [$ada] = lovelaces();

    viewProfile($ada, staff: $staff)
        ->assertSee('Saved to Ada Lovelace.')
        ->fillForm(['type' => InteractionType::Call->value, 'subject' => 'Thank-you call', 'body' => 'Left a voicemail.'], 'composer')
        ->call('logInteraction')
        ->assertHasNoErrors()
        ->assertNotified('Added to the timeline')
        ->assertSchemaStateSet(['subject' => null, 'body' => null, 'type' => InteractionType::Note], 'composer')
        ->assertSeeInOrder(['Thank-you call', 'Dec 12, 2026', 'Left a voicemail.', 'by Morgan Reyes']);

    expect(Interaction::query()->sole()->only(['type', 'constituent_id', 'household_id', 'subject', 'body', 'created_by']))->toBe([
        'type' => InteractionType::Call,
        'constituent_id' => $ada->id,
        'household_id' => null,
        'subject' => 'Thank-you call',
        'body' => 'Left a voicemail.',
        'created_by' => $staff->id,
    ]);
});

it('saves a note written in the household view to the household', function () {
    [$ada, $william] = lovelaces();

    viewProfile($ada, ProfileScope::Household)
        ->assertSee('Saved to the household.')
        ->fillForm(['body' => 'They moved in June.'], 'composer')
        ->call('logInteraction')
        ->assertHasNoErrors();

    expect(Interaction::query()->sole()->only(['constituent_id', 'household_id', 'body']))
        ->toBe(['constituent_id' => null, 'household_id' => $ada->household_id, 'body' => 'They moved in June.']);

    viewProfile($william)->assertSee('They moved in June.');
});

it('opens a task with a due date from the composer and completes it from the timeline', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $staff = User::factory()->create();
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    $page = viewProfile($ada, staff: $staff)
        ->fillForm(['type' => InteractionType::Task->value, 'subject' => 'Send a renewal letter', 'due_on' => '2026-12-19'], 'composer')
        ->call('logInteraction')
        ->assertHasNoErrors()
        ->assertSeeInOrder(['Send a renewal letter', 'Due Dec 19, 2026', 'Complete']);

    $task = Interaction::query()->sole();

    expect($task->only(['type', 'assigned_to', 'completed_at']))->toBe(['type' => InteractionType::Task, 'assigned_to' => $staff->id, 'completed_at' => null])
        ->and($task->due_on?->toDateString())->toBe('2026-12-19');

    $page->callAction('completeTask', arguments: ['task' => $task->id])
        ->assertNotified(taskCompletedNotice($task, 'Send a renewal letter · Ada Lovelace'))
        ->assertSee('Completed Dec 12, 2026');

    expect($task->refresh()->completed_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');

    $page->dispatch('undo-complete-task', task: $task->id)
        ->assertNotified(Notification::make()->success()->title('Task reopened')->body('Send a renewal letter · Ada Lovelace'))
        ->assertSeeInOrder(['Send a renewal letter', 'Due Dec 19, 2026', 'Complete'])
        ->assertDontSee('Completed Dec 12, 2026');

    expect($task->refresh()->completed_at)->toBeNull();
});

it('needs something written, and a due date for a task', function (array $note, array $errors) {
    viewProfile(Constituent::factory()->create())
        ->fillForm($note, 'composer')
        ->call('logInteraction')
        ->assertHasFormErrors($errors, 'composer');

    $this->assertDatabaseCount('interactions', 0);
})->with([
    'an empty note' => [[], ['body']],
    'a task with no due date' => [['type' => 'task', 'subject' => 'Call back'], ['due_on' => 'required']],
]);

it('shows consent, status, and tags in the header', function () {
    $ada = Constituent::factory()->deceased()->create(['do_not_email' => true, 'do_not_mail' => true, 'anonymous_donor' => true]);
    $ada->tags()->attach(Tag::factory()->create(['name' => 'Board member']));

    viewProfile($ada)->assertSeeInOrder(['Individual', 'Deceased', 'Anonymous', 'Do Not Email', 'Do Not Mail', 'Board member']);
});

it('leaves out the badges that do not apply', function () {
    viewProfile(Constituent::factory()->create())
        ->assertDontSee(['Deceased', 'Anonymous', 'Do Not Email', 'Do Not Mail', 'Do Not Call', 'Archived']);
});

it('shows recurring giving, pledge progress, and contact details in the rail', function () {
    $ada = Constituent::factory()->create();
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'ada@example.org', 'is_primary' => true]);
    RecurringPlan::factory()->create(['constituent_id' => $ada->id, 'amount_cents' => 2_500]);
    $pledge = Pledge::factory()->create(['constituent_id' => $ada->id, 'total_cents' => 120_000]);
    recordGift($ada, 30_000, pledge: $pledge);

    viewProfile($ada)
        ->assertSeeInOrder(['Recurring giving', '$25.00', 'monthly', 'Active'])
        ->assertSeeInOrder(['Open pledges', '$1,200.00 pledged', '25%', '$300.00 paid', '$900.00 remaining'])
        ->assertSeeInOrder(['Contact', 'ada@example.org', 'No phone on file', 'No address on file']);
});

it('edits a constituent and their primary contact details', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Byron']);
    EmailAddress::factory()->create(['constituent_id' => $ada->id, 'email' => 'old@example.org', 'is_primary' => true]);

    viewProfile($ada)
        ->mountAction('edit')
        ->assertSchemaStateSet(['first_name' => 'Ada', 'last_name' => 'Byron', 'email' => 'old@example.org'])
        ->fillForm(['last_name' => 'Lovelace', 'email' => 'ada@example.org', 'do_not_call' => true])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Changes saved')
        ->assertRedirect(ConstituentResource::getUrl('view', ['record' => $ada, 'scope' => 'individual']));

    expect($ada->refresh()->only(['display_name', 'sort_name', 'do_not_call']))->toBe(['display_name' => 'Ada Lovelace', 'sort_name' => 'Lovelace, Ada', 'do_not_call' => true])
        ->and($ada->primaryEmail?->email)->toBe('ada@example.org')
        ->and($ada->emailAddresses()->count())->toBe(2);
});

it('adds a person to the household, changes their role, and removes them', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $william = Constituent::factory()->create(['first_name' => 'William', 'last_name' => 'King']);
    $formerHouseholdId = $william->household_id;
    recordGift($william, 2_500);

    viewProfile($ada)
        ->callAction('addHouseholdMember', data: ['member_id' => $william->id, 'role' => HouseholdRole::Spouse->value])
        ->assertHasNoErrors()
        ->assertNotified('Household updated');

    expect($william->refresh()->only(['household_id', 'household_role']))->toBe(['household_id' => $ada->household_id, 'household_role' => HouseholdRole::Spouse]);
    $this->assertDatabaseMissing('households', ['id' => $formerHouseholdId]);

    viewProfile($ada, ProfileScope::Household)
        ->assertSeeInOrder(['Household lifetime giving', '$25.00'])
        ->callAction('changeHouseholdRole', data: ['role' => HouseholdRole::Child->value], arguments: ['member' => $william->id])
        ->assertHasNoErrors();

    expect($william->refresh()->household_role)->toBe(HouseholdRole::Child);

    viewProfile($ada)->callAction('removeHouseholdMember', arguments: ['member' => $william->id])->assertNotified('Household updated');

    expect($william->refresh()->household_id)->not->toBe($ada->household_id)
        ->and($william->household?->members()->count())->toBe(1)
        ->and(Gift::query()->sole()->donor_id)->toBe($william->id);

    viewProfile($ada)->assertDontSeeHtml('aria-label="View as"');
});

it('shows why a household change was refused', function () {
    [$ada, $william] = lovelaces();

    viewProfile($william)
        ->callAction('changeHouseholdRole', data: ['role' => HouseholdRole::Other->value], arguments: ['member' => $ada->id])
        ->assertNotified('That could not be saved')
        ->assertActionHalted('changeHouseholdRole');

    expect($ada->refresh()->household_role)->toBe(HouseholdRole::Primary);
});

it('does not act on someone outside the household', function () {
    [$ada] = lovelaces();
    [$stranger, $strangerSpouse] = couple();

    viewProfile($ada)->callAction('removeHouseholdMember', arguments: ['member' => $strangerSpouse->id]);

    expect($strangerSpouse->refresh()->household_id)->toBe($stranger->household_id);
});

it('merges a duplicate into the record without changing revenue', function () {
    $staff = User::factory()->create();
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $duplicate = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->create(['constituent_id' => $duplicate->id, 'email' => 'countess@example.org', 'is_primary' => true]);
    recordGift($ada, 10_000);
    recordGift($duplicate, 2_500);

    viewProfile($ada, staff: $staff)
        ->callAction('merge', data: ['duplicate_id' => $duplicate->id])
        ->assertHasNoErrors()
        ->assertNotified('Records merged');

    expect($duplicate->refresh()->isArchived())->toBeTrue()
        ->and($ada->emailAddresses()->pluck('email')->all())->toBe(['countess@example.org'])
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(12_500);

    viewProfile($ada)->assertSeeInOrder(['Lifetime giving', '$125.00', '2 gifts']);
});

it('offers only records of the same type, other than itself, as the duplicate', function (Closure $duplicate) {
    $ada = Constituent::factory()->create();

    viewProfile($ada)
        ->callAction('merge', data: ['duplicate_id' => $duplicate($ada)->id])
        ->assertHasFormErrors(['duplicate_id']);

    expect($ada->refresh()->isArchived())->toBeFalse();
})->with([
    'the record itself' => [fn (Constituent $ada) => $ada],
    'an organization for a person' => [fn () => Constituent::factory()->organization()->create()],
]);

it('archives a constituent and restores them', function () {
    $ada = Constituent::factory()->create();
    recordGift($ada, 10_000);

    viewProfile($ada)
        ->assertActionVisible('archive')
        ->assertActionHidden('restore')
        ->callAction('archive')
        ->assertNotified('Archived');

    expect($ada->refresh()->isArchived())->toBeTrue()
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(10_000);

    viewProfile($ada)
        ->assertSee('Archived')
        ->assertActionHidden('archive')
        ->assertActionHidden('merge')
        ->callAction('restore')
        ->assertNotified('Restored');

    expect($ada->refresh()->isArchived())->toBeFalse();
});

it('does not offer household actions on an organization', function () {
    viewProfile(Constituent::factory()->organization()->create())
        ->assertActionHidden('addHouseholdMember')
        ->assertActionVisible('merge');
});

it('lists a person\'s own addresses, then the household\'s, with the primary of each first', function () {
    [$ada, $william] = lovelaces();
    Address::factory()->create(['household_id' => $ada->household_id, 'line1' => '8 Lake Road', 'city' => 'Bend', 'region' => 'OR', 'postal_code' => '97701', 'type' => AddressType::Seasonal]);
    Address::factory()->primary()->create(['household_id' => $ada->household_id, 'line1' => '12 Analytical Way', 'line2' => 'Unit 3', 'city' => 'Portland', 'region' => 'OR', 'postal_code' => '97205']);
    Address::factory()->ownedBy($ada)->primary()->create(['line1' => '1 Office Park', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 2T6', 'country' => 'CA', 'type' => AddressType::Work]);

    viewProfile($ada)->assertSeeInOrder([
        'Addresses',
        '1 Office Park', 'Toronto, ON M5V 2T6', 'CA', 'Work', 'Primary', 'This person only',
        '12 Analytical Way', 'Unit 3', 'Portland, OR 97205', 'Home', 'Primary', 'Household',
        '8 Lake Road', 'Bend, OR 97701', 'Seasonal', 'Household', 'Make primary',
    ]);

    viewProfile($ada, ProfileScope::Household)->assertSeeInOrder(['12 Analytical Way', '8 Lake Road'])->assertDontSee('1 Office Park');
    viewProfile($william)->assertSeeInOrder(['12 Analytical Way', '8 Lake Road'])->assertDontSee('1 Office Park');
});

it('adds a person\'s first address to their household as its primary address', function () {
    $ada = Constituent::factory()->create();

    viewProfile($ada)
        ->assertSee('No address on file')
        ->mountAction('addAddress')
        ->assertFormFieldHidden('owner')
        ->fillForm(['line1' => '12 Analytical Way', 'line2' => 'Unit 3', 'city' => 'Portland', 'region' => 'OR', 'postal_code' => '97205', 'country' => 'us'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Address added')
        ->assertRedirect(ConstituentResource::getUrl('view', ['record' => $ada, 'scope' => 'individual']));

    expect(Address::query()->sole()->only(['household_id', 'constituent_id', 'type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary']))->toBe([
        'household_id' => $ada->household_id,
        'constituent_id' => null,
        'type' => AddressType::Home,
        'line1' => '12 Analytical Way',
        'line2' => 'Unit 3',
        'city' => 'Portland',
        'region' => 'OR',
        'postal_code' => '97205',
        'country' => 'US',
        'is_primary' => true,
    ]);
});

it('adds an address for the household or for one of its members', function () {
    [$ada] = lovelaces();

    viewProfile($ada)
        ->callAction('addAddress', data: ['line1' => '12 Analytical Way'])
        ->assertHasNoErrors();
    viewProfile($ada)
        ->callAction('addAddress', data: ['owner' => AddressOwner::Constituent->value, 'line1' => '1 Office Park', 'type' => AddressType::Work->value])
        ->assertHasNoErrors();

    expect($ada->household?->addresses()->sole()->only(['line1', 'type', 'is_primary']))->toBe(['line1' => '12 Analytical Way', 'type' => AddressType::Home, 'is_primary' => true])
        ->and($ada->addresses()->sole()->only(['line1', 'type', 'is_primary']))->toBe(['line1' => '1 Office Park', 'type' => AddressType::Work, 'is_primary' => true]);
});

it('adds an address to the household from the household view', function () {
    [$ada] = lovelaces();

    viewProfile($ada, ProfileScope::Household)
        ->mountAction('addAddress')
        ->assertFormFieldHidden('owner')
        ->fillForm(['line1' => '12 Analytical Way'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertRedirect(ConstituentResource::getUrl('view', ['record' => $ada, 'scope' => 'household']));

    expect(Address::query()->sole()->household_id)->toBe($ada->household_id);
});

it('keeps an organization\'s addresses on the organization', function () {
    $employer = Constituent::factory()->organization()->create();

    viewProfile($employer)
        ->mountAction('addAddress')
        ->assertFormFieldHidden('owner')
        ->fillForm(['line1' => '1 Office Park'])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Address::query()->sole()->only(['household_id', 'constituent_id', 'type', 'is_primary']))->toBe([
        'household_id' => null,
        'constituent_id' => $employer->id,
        'type' => AddressType::Work,
        'is_primary' => true,
    ]);
});

it('edits an address', function () {
    $ada = Constituent::factory()->create();
    $home = Address::factory()->primary()->create(['household_id' => $ada->household_id, 'line1' => '12 Analytical Way', 'city' => 'Portland', 'region' => 'OR', 'postal_code' => '97205']);

    viewProfile($ada)
        ->mountAction('editAddress', ['address' => $home->id])
        ->assertSchemaStateSet(['line1' => '12 Analytical Way', 'city' => 'Portland', 'region' => 'OR', 'postal_code' => '97205', 'country' => 'US'])
        ->fillForm(['line1' => '14 Analytical Way', 'line2' => 'Unit 3', 'city' => 'Salem', 'postal_code' => '97301', 'type' => AddressType::Other->value])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Address saved');

    expect($home->refresh()->only(['household_id', 'type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'is_primary']))->toBe([
        'household_id' => $ada->household_id,
        'type' => AddressType::Other,
        'line1' => '14 Analytical Way',
        'line2' => 'Unit 3',
        'city' => 'Salem',
        'region' => 'OR',
        'postal_code' => '97301',
        'country' => 'US',
        'is_primary' => true,
    ]);
});

it('adds a primary address, switches the primary address back, and removes it', function () {
    $ada = Constituent::factory()->create();
    $home = Address::factory()->primary()->create(['household_id' => $ada->household_id, 'line1' => '12 Analytical Way']);

    viewProfile($ada)
        ->callAction('addAddress', data: ['line1' => '8 Lake Road', 'type' => AddressType::Seasonal->value, 'is_primary' => true])
        ->assertHasNoErrors();

    $cabin = Address::query()->where('line1', '8 Lake Road')->sole();

    expect([$home->refresh()->is_primary, $cabin->is_primary])->toBe([false, true]);

    viewProfile($ada)
        ->callAction('makeAddressPrimary', arguments: ['address' => $home->id])
        ->assertNotified('Primary address changed');

    expect([$home->refresh()->is_primary, $cabin->refresh()->is_primary])->toBe([true, false]);

    viewProfile($ada)
        ->callAction('removeAddress', arguments: ['address' => $home->id])
        ->assertNotified('Address removed');

    $this->assertModelMissing($home);
    expect($cabin->refresh()->is_primary)->toBeTrue();
});

it('needs a street address and a two-letter country', function (array $data, array $errors) {
    $ada = Constituent::factory()->create();

    viewProfile($ada)
        ->callAction('addAddress', data: $data)
        ->assertHasFormErrors($errors);

    $this->assertDatabaseCount('addresses', 0);
})->with([
    'no street address' => [['city' => 'Portland'], ['line1' => 'required']],
    'a country name' => [['line1' => '12 Analytical Way', 'country' => 'Canada'], ['country' => 'size']],
    'a country code with a digit' => [['line1' => '12 Analytical Way', 'country' => 'U1'], ['country' => 'alpha']],
    'no country' => [['line1' => '12 Analytical Way', 'country' => ''], ['country' => 'required']],
    'a postal code that is too long' => [['line1' => '12 Analytical Way', 'postal_code' => str_repeat('9', 21)], ['postal_code' => 'max']],
]);

it('shows why an address was refused', function () {
    $ada = Constituent::factory()->create();

    viewProfile($ada)
        ->callAction('addAddress', data: ['line1' => '12 Analytical Way', 'country' => 'éé'])
        ->assertNotified('That could not be saved')
        ->assertActionHalted('addAddress');

    $this->assertDatabaseCount('addresses', 0);
});

it('does not act on an address that belongs to someone else', function () {
    $ada = Constituent::factory()->create();
    $strangers = Address::factory()->create(['line1' => '99 Elsewhere Road']);

    viewProfile($ada)->mountAction('makeAddressPrimary', ['address' => $strangers->id]);
    viewProfile($ada)->mountAction('editAddress', ['address' => $strangers->id]);
    viewProfile($ada)->callAction('removeAddress', arguments: ['address' => $strangers->id]);

    expect($strangers->refresh()->only(['line1', 'is_primary']))->toBe(['line1' => '99 Elsewhere Road', 'is_primary' => false]);
});

it('marks a note logged through an AI connection, beside its author', function () {
    $ada = Constituent::factory()->create();
    $author = User::factory()->create(['name' => 'Dana Reyes']);
    Interaction::factory()->create(['constituent_id' => $ada->id, 'subject' => 'Coffee', 'created_by' => $author->id, 'created_via' => 'Claude']);
    Interaction::factory()->create(['constituent_id' => $ada->id, 'subject' => 'Typed by hand', 'created_by' => $author->id]);

    $html = viewProfile($ada)->assertSeeInOrder(['Coffee', 'by Dana Reyes', 'via Claude'])->html();

    expect(substr_count($html, 'via Claude'))->toBe(1);
});

it('lists an organization\'s people, the primary contact first and those who have left last', function () {
    $bakery = Constituent::factory()->organization()->create(['organization_name' => 'Northside Bakery']);
    $at = fn (string $name, array $attributes = []): Affiliation => Affiliation::factory()->create([
        'constituent_id' => Constituent::factory()->create(['first_name' => $name, 'last_name' => 'Vale', 'display_name' => "{$name} Vale", 'sort_name' => "Vale, {$name}"])->id,
        'organization_id' => $bakery->id,
        ...$attributes,
    ]);
    $at('Abel', ['ended_on' => '2024-03-31', 'title' => 'Baker']);
    $at('Cora');
    $at('Bea', ['role' => AffiliationRole::BoardMember, 'title' => 'Board Member']);
    $at('Dov', ['role' => AffiliationRole::Owner, 'title' => 'Founder', 'is_primary_contact' => true]);

    viewProfile($bakery)
        ->assertSeeInOrder(['People', 'Dov Vale', 'Founder · Owner · Primary contact', 'Bea Vale', 'Board member', 'Cora Vale', 'Employee', 'Abel Vale', 'Baker · Employee · Ended Mar 31, 2024'])
        ->assertDontSee('Board Member · Board member')
        ->assertDontSeeHtml('data-connections')
        ->assertActionHidden('addConnection');
});

it('lists a few of an organization\'s people, and more on request', function () {
    $bakery = Constituent::factory()->organization()->create();

    foreach (range(1, 40) as $number) {
        $name = sprintf('Person %02d', $number);
        Affiliation::factory()->create(['constituent_id' => Constituent::factory()->create(['display_name' => $name, 'sort_name' => $name])->id, 'organization_id' => $bakery->id]);
    }

    viewProfile($bakery)
        ->assertSee('Person 08')
        ->assertDontSee('Person 09')
        ->assertSee('Show more of 40')
        ->call('showMoreAffiliations')
        ->assertSee('Person 33')
        ->assertDontSee('Person 34')
        ->call('showMoreAffiliations')
        ->assertSee('Person 40')
        ->assertDontSee('Show more of');
});

it('adds a role from a person\'s profile, edits it, ends it, and removes it', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $bakery = Constituent::factory()->organization()->create(['organization_name' => 'Northside Bakery', 'display_name' => 'Northside Bakery']);
    $profile = ConstituentResource::getUrl('view', ['record' => $ada, 'scope' => 'individual']);

    viewProfile($ada)
        ->assertSee('No organizations added')
        ->callAction('addAffiliation', data: ['other_id' => $bakery->id, 'role' => AffiliationRole::Employee->value, 'title' => 'Controller', 'started_on' => '2021-02-01', 'is_primary_contact' => true])
        ->assertHasNoErrors()
        ->assertNotified('Northside Bakery added')
        ->assertRedirect($profile);

    $affiliation = Affiliation::query()->sole();
    expect($affiliation->only(['constituent_id', 'organization_id', 'role', 'title', 'is_primary_contact']))->toBe([
        'constituent_id' => $ada->id, 'organization_id' => $bakery->id, 'role' => AffiliationRole::Employee, 'title' => 'Controller', 'is_primary_contact' => true,
    ]);

    viewProfile($ada)
        ->mountAction('editAffiliation', ['affiliation' => $affiliation->id])
        ->assertSchemaStateSet(['role' => AffiliationRole::Employee, 'title' => 'Controller', 'started_on' => '2021-02-01', 'ended_on' => null, 'is_primary_contact' => true])
        ->fillForm(['ended_on' => '2023-06-30'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Role saved');

    expect($affiliation->refresh()->ended_on?->toDateString())->toBe('2023-06-30')
        ->and($affiliation->is_primary_contact)->toBeFalse();

    viewProfile($ada)->assertSee('Ended Jun 30, 2023')->callAction('removeAffiliation', arguments: ['affiliation' => $affiliation->id])->assertNotified('Role removed');

    $this->assertDatabaseCount('affiliations', 0);
});

it('adds a person from an organization\'s profile, and offers no organization there', function () {
    $bakery = Constituent::factory()->organization()->create();
    $ada = Constituent::factory()->create();
    $other = Constituent::factory()->organization()->create();

    viewProfile($bakery)->callAction('addAffiliation', data: ['other_id' => $other->id, 'role' => AffiliationRole::Contact->value])->assertHasActionErrors(['other_id']);
    viewProfile($bakery)->callAction('addAffiliation', data: ['other_id' => $ada->id, 'role' => AffiliationRole::Contact->value])->assertHasNoErrors();

    expect(Affiliation::query()->sole()->only(['constituent_id', 'organization_id']))->toBe(['constituent_id' => $ada->id, 'organization_id' => $bakery->id]);
});

it('shows why a role was refused', function () {
    $affiliation = Affiliation::factory()->create();

    viewProfile($affiliation->constituent)
        ->callAction('addAffiliation', data: ['other_id' => $affiliation->organization_id, 'role' => AffiliationRole::Employee->value])
        ->assertNotified('That could not be saved')
        ->assertActionHalted('addAffiliation');

    $this->assertDatabaseCount('affiliations', 1);
});

it('connects two people, and shows each what the other is to them', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'display_name' => 'Ada Lovelace']);
    $byron = Constituent::factory()->create(['first_name' => 'Byron', 'last_name' => 'King', 'display_name' => 'Byron King']);

    viewProfile($ada)
        ->assertSee('No family, friends, or introductions added')
        ->callAction('addConnection', data: ['other_id' => $byron->id, 'role' => ConnectionRole::Child->value, 'description' => 'Eldest'])
        ->assertHasNoErrors()
        ->assertNotified('Byron King connected');

    $connection = ConstituentConnection::query()->sole();

    viewProfile($ada)->assertSeeInOrder(['Connections', 'Byron King', 'Child · Eldest']);
    viewProfile($byron)
        ->assertSeeInOrder(['Connections', 'Ada Lovelace', 'Parent · Eldest'])
        ->mountAction('editConnection', ['connection' => $connection->id])
        ->assertSchemaStateSet(['role' => ConnectionRole::Parent, 'description' => 'Eldest'])
        ->fillForm(['role' => ConnectionRole::Introducer->value, 'description' => null])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Connection saved');

    viewProfile($ada)->assertSeeInOrder(['Byron King', 'Introduced by this person']);
    viewProfile($byron)
        ->assertSeeInOrder(['Ada Lovelace', 'Introduced this person'])
        ->callAction('removeConnection', arguments: ['connection' => $connection->id])
        ->assertNotified('Connection removed');

    $this->assertDatabaseCount('constituent_connections', 0);
});

it('does not act on a role or a connection of someone else', function () {
    $ada = Constituent::factory()->create();
    $affiliation = Affiliation::factory()->create();
    $connection = ConstituentConnection::factory()->create();

    viewProfile($ada)->mountAction('editAffiliation', ['affiliation' => $affiliation->id]);
    viewProfile($ada)->mountAction('editConnection', ['connection' => $connection->id]);
    viewProfile($ada)->callAction('removeAffiliation', arguments: ['affiliation' => $affiliation->id]);
    viewProfile($ada)->callAction('removeConnection', arguments: ['connection' => $connection->id]);

    $this->assertModelExists($affiliation);
    $this->assertModelExists($connection);
});
