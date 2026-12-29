<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\AffiliationRole;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\UserRole;
use App\Filament\Pages\Extensions;
use App\Filament\Pages\ViewsAndReports;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Filament\Pages\MatchingGifts;
use DonorOS\MatchingGifts\Livewire\GiftMatches;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * What Matching Gifts adds to the workspace: a section and an action on a
 * gift's page, and a view under Views & Reports.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    $this->fund = Fund::factory()->create(['name' => 'Scholarships']);
    $this->donor = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $this->employer = Constituent::factory()->organization()->create(['organization_name' => 'Halden Tool Works']);
    $this->gift = recordGift($this->donor, 10_000, designations: [new DesignationData($this->fund)]);
});

it('is found with DonorOS and enabled by its slug', function () {
    $registry = app(ExtensionRegistry::class);
    $package = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true);

    expect($registry->find('matching_gifts'))
        ->name()->toBe('Matching Gifts')
        ->version()->toBe($package['version'])
        ->and($registry->isEnabled('matching_gifts'))->toBeTrue();
});

it('is listed under Settings → Extensions with the roles that may follow a match', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(Extensions::class)
        ->assertSeeInOrder(['Matching Gifts', '1.0.0', 'Active', 'Follows an employer\'s match of a donor\'s gift', 'Follow employer matches', 'Admin, Development staff, Finance']);
});

it('adds its section and its action to a gift\'s page for the roles that follow matches', function (UserRole $role) {
    GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id]);
    $this->actingAs(User::factory()->role($role)->create());

    Livewire::test(ViewGift::class, ['record' => $this->gift->id])
        ->assertOk()
        ->assertSeeHtml('data-extension-section="matching_gifts-matches"')
        ->assertSee('Employer match')
        ->assertActionVisible('ext_matching_gifts_expect');
})->with([UserRole::Admin, UserRole::Development, UserRole::Finance]);

it('expects a match from a gift\'s page', function () {
    $this->actingAs($user = User::factory()->role(UserRole::Development)->create());

    Livewire::test(ViewGift::class, ['record' => $this->gift->id])
        ->mountAction('ext_matching_gifts_expect')
        ->assertSchemaStateSet(['amount' => '100.00'])
        ->fillForm(['employer_id' => $this->employer->id, 'amount' => '75.50'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('A match from Halden Tool Works is expected')
        ->assertDispatched('matching-gifts-changed');

    expect(GiftMatch::query()->sole())
        ->gift_id->toBe($this->gift->id)
        ->employer_id->toBe($this->employer->id)
        ->amount_cents->toBe(7_550)
        ->status->toBe(MatchStatus::Expected)
        ->created_by->toBe($user->id);
});

it('shows a refused rule and keeps the form open', function () {
    GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id]);
    $this->actingAs(User::factory()->create());

    Livewire::test(ViewGift::class, ['record' => $this->gift->id])
        ->mountAction('ext_matching_gifts_expect')
        ->fillForm(['employer_id' => $this->employer->id, 'amount' => '100.00'])
        ->callMountedAction()
        ->assertNotified('A match from Halden Tool Works is already awaited for this gift.')
        ->assertActionMounted('ext_matching_gifts_expect');

    expect(GiftMatch::query()->count())->toBe(1);
});

it('starts with where the donor works now, when their profile names one employer', function () {
    $this->actingAs(User::factory()->create());
    $opened = fn () => Livewire::test(ViewGift::class, ['record' => $this->gift->id])->mountAction('ext_matching_gifts_expect');
    $at = fn (Constituent $organization, array $attributes = []) => Affiliation::factory()->create(['constituent_id' => $this->gift->donor_id, 'organization_id' => $organization->id, ...$attributes]);
    $at(Constituent::factory()->organization()->create(), ['ended_on' => '2024-01-31']);
    $at(Constituent::factory()->organization()->create(), ['role' => AffiliationRole::BoardMember]);

    $opened()->assertSchemaStateSet(['employer_id' => null]);

    $at($this->employer);
    $opened()->assertSchemaStateSet(['employer_id' => $this->employer->id]);

    $at(Constituent::factory()->organization()->create());
    $opened()->assertSchemaStateSet(['employer_id' => null]);
});

it('offers only organizations as an employer, and never the donor', function () {
    $this->actingAs(User::factory()->create());
    $organizationGift = recordGift($this->employer, 5_000);

    Livewire::test(ViewGift::class, ['record' => $organizationGift->id])
        ->mountAction('ext_matching_gifts_expect')
        ->fillForm(['employer_id' => $this->employer->id, 'amount' => '50.00'])
        ->callMountedAction()
        ->assertHasFormErrors(['employer_id']);

    Livewire::test(ViewGift::class, ['record' => $this->gift->id])
        ->mountAction('ext_matching_gifts_expect')
        ->fillForm(['employer_id' => Constituent::factory()->create()->id, 'amount' => '50.00'])
        ->callMountedAction()
        ->assertHasFormErrors(['employer_id']);

    expect(GiftMatch::query()->count())->toBe(0);
});

it('offers no match for a reversal, or for a gift reversed in full', function () {
    $this->actingAs(User::factory()->create());
    $reversal = app(ReverseGiftAction::class)->handle($this->gift, ReversalReason::Refund);

    Livewire::test(ViewGift::class, ['record' => $reversal->id])->assertActionHidden('ext_matching_gifts_expect');
    Livewire::test(ViewGift::class, ['record' => $this->gift->id])->assertActionHidden('ext_matching_gifts_expect');
});

it('refuses each step to a role that does not follow matches, however it is called', function (string $action) {
    $match = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id]);

    // A viewer may not open a gift, so the section is never drawn for one. The component still refuses.
    Livewire::actingAs(User::factory()->viewer()->create())
        ->test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->assertTableActionHidden($action, $match)
        ->call('mountAction', $action, [], ['table' => true, 'recordKey' => (string) $match->id])
        ->assertActionNotMounted()
        ->assertNotNotified();

    expect($match->refresh()->status)->toBe(MatchStatus::Expected)
        ->and(Gift::query()->count())->toBe(1);
})->with(['submitted', 'received', 'notComing']);

it('lists a gift\'s matches in its section, and what became of each', function () {
    $this->actingAs(User::factory()->finance()->create());
    $expected = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id, 'amount_cents' => 10_000]);
    $closed = GiftMatch::factory()->notComing('The yearly limit was reached.')->create(['gift_id' => $this->gift->id]);
    $elsewhere = GiftMatch::factory()->create();

    Livewire::test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->assertOk()
        ->assertCanSeeTableRecords([$expected, $closed])
        ->assertCanNotSeeTableRecords([$elsewhere])
        ->assertSeeInOrder(['Halden Tool Works', '$100.00', 'Expected'])
        ->assertSee('The yearly limit was reached.')
        ->assertTableActionVisible('submitted', $expected)
        ->assertTableActionVisible('received', $expected)
        ->assertTableActionVisible('notComing', $expected)
        ->assertTableActionHidden('submitted', $closed)
        ->assertTableActionHidden('received', $closed)
        ->assertTableActionHidden('notComing', $closed);
});

it('says so when no match is expected of a gift', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->assertSee('No employer match is expected');
});

it('follows a match from expected to received', function () {
    $this->actingAs($user = User::factory()->finance()->create());
    $match = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id, 'amount_cents' => 10_000]);

    Livewire::test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->callAction(TestAction::make('submitted')->table($match), ['submitted_on' => '2026-12-10'])
        ->assertNotified('Match marked submitted')
        ->mountAction(TestAction::make('received')->table($match))
        ->assertSchemaStateSet(['amount' => '100.00', 'received_on' => '2026-12-12', 'payment_method' => 'check', 'fund_id' => $this->fund->id])
        ->fillForm(['amount' => '80.00', 'received_on' => '2026-12-11', 'check_number' => '20417'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('The employer\'s gift is recorded')
        ->assertSee('$80.00 on Dec 11, 2026');

    expect($match->refresh())
        ->status->toBe(MatchStatus::Received)
        ->submitted_on->toDateString()->toBe('2026-12-10')
        ->and($match->receivedGift)
        ->donor_id->toBe($this->employer->id)
        ->amount_cents->toBe(8_000)
        ->payment_method->toBe(PaymentMethod::Check)
        ->check_number->toBe('20417')
        ->created_by->toBe($user->id)
        ->and($match->receivedGift->designations->sole()->fund_id)->toBe($this->fund->id)
        ->and($match->receivedGift->softCredits->sole()->constituent_id)->toBe($this->donor->id);
});

it('marks a match as not coming, with the reason', function () {
    $this->actingAs(User::factory()->role(UserRole::Development)->create());
    $match = GiftMatch::factory()->submitted()->create(['gift_id' => $this->gift->id]);

    Livewire::test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->callAction(TestAction::make('notComing')->table($match), ['reason' => 'The employer ended its program.'])
        ->assertNotified('Match marked as not coming');

    expect($match->refresh())
        ->status->toBe(MatchStatus::NotComing)
        ->closed_reason->toBe('The employer ended its program.')
        ->and(Gift::query()->count())->toBe(1);
});

it('shows a rule the core refuses, and records nothing', function () {
    $this->actingAs(User::factory()->create());
    $match = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id]);

    Livewire::test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->mountAction(TestAction::make('received')->table($match))
        ->fillForm(['amount' => '0.00'])
        ->callMountedAction()
        ->assertNotified('That could not be saved');

    expect($match->refresh()->status)->toBe(MatchStatus::Expected)
        ->and(Gift::query()->count())->toBe(1);
});

it('offers no gift to record once the employer is no longer on file', function () {
    $this->actingAs(User::factory()->create());
    $match = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => 987_654]);

    Livewire::test(GiftMatches::class, ['giftId' => $this->gift->id])
        ->assertSee('No longer on file')
        ->assertTableActionHidden('received', $match)
        ->assertTableActionVisible('notComing', $match);
});

it('adds its card to Views & Reports, after the core\'s', function () {
    $this->actingAs(User::factory()->finance()->create());

    Livewire::test(ViewsAndReports::class)
        ->assertSeeInOrder(['Open Pledges', 'Matching Gifts', 'Employer matches that are expected, submitted, or received.'])
        ->assertSeeHtml('data-extension-report="matching_gifts-matches"')
        ->assertSeeHtml('href="'.MatchingGifts::getUrl().'"');

    expect(MatchingGifts::getUrl())->toEndWith('/reports/matching-gifts');
});

it('shows its card and its view to those who follow matches, and to no one else', function (UserRole $role, bool $follows) {
    $this->actingAs(User::factory()->role($role)->create());

    $hub = Livewire::test(ViewsAndReports::class)->assertOk();
    $follows ? $hub->assertSee('Matching Gifts') : $hub->assertDontSee('Matching Gifts');

    $this->get(MatchingGifts::getUrl())->assertStatus($follows ? 200 : 403);
})->with([
    'admin' => [UserRole::Admin, true],
    'development' => [UserRole::Development, true],
    'finance' => [UserRole::Finance, true],
    'viewer' => [UserRole::Viewer, false],
]);

it('lists every match with what is awaited first, and says how much that is', function () {
    $this->actingAs(User::factory()->finance()->create());
    $received = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'status' => MatchStatus::Received, 'received_on' => '2026-12-01']);
    $submitted = GiftMatch::factory()->submitted()->create(['gift_id' => $this->gift->id, 'amount_cents' => 2_550]);
    $expected = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id, 'amount_cents' => 10_000]);

    $page = Livewire::test(MatchingGifts::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$expected, $submitted, $received], inOrder: true)
        ->assertSeeInOrder(['Ada Lovelace', '$100.00', 'Mar 15, 2026', 'Halden Tool Works'])
        ->filterTable('status', MatchStatus::Received->value)
        ->assertCanSeeTableRecords([$received])
        ->assertCanNotSeeTableRecords([$expected, $submitted]);

    expect($page->instance()->getSubheading())->toBe('2 matches are awaited: $125.50.')
        ->and($page->instance()->getBreadcrumbs())->toBe([
            ViewsAndReports::getUrl() => 'Views & Reports',
            '#' => 'Matching Gifts',
        ]);
});

it('says so when nothing is awaited, and names each currency on its own', function () {
    $this->actingAs(User::factory()->create());

    expect(Livewire::test(MatchingGifts::class)->instance()->getSubheading())->toBe('No employer match is awaited.');

    GiftMatch::factory()->create(['amount_cents' => 10_000]);

    expect(Livewire::test(MatchingGifts::class)->instance()->getSubheading())->toBe('1 match is awaited: $100.00.');

    GiftMatch::factory()->create(['amount_cents' => 4_000, 'currency' => 'CAD']);

    expect(Livewire::test(MatchingGifts::class)->instance()->getSubheading())->toContain('2 matches are awaited: ')->toContain(' and $100.00.');
});

it('records a match from the view as from the gift\'s page', function () {
    $this->actingAs(User::factory()->finance()->create());
    $match = GiftMatch::factory()->create(['gift_id' => $this->gift->id, 'employer_id' => $this->employer->id]);

    Livewire::test(MatchingGifts::class)
        ->callAction(TestAction::make('received')->table($match), ['amount' => '100.00', 'received_on' => '2026-12-12', 'payment_method' => 'ach', 'fund_id' => $this->fund->id])
        ->assertNotified('The employer\'s gift is recorded');

    expect($match->refresh()->receivedGift)
        ->payment_method->toBe(PaymentMethod::Ach)
        ->check_number->toBeNull();
});

it('loads as many queries for fifty matches as for five', function () {
    $this->actingAs(User::factory()->create());

    $count = function (int $matches): int {
        GiftMatch::query()->delete();
        GiftMatch::factory()->count($matches)->create();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $before = $queries;
        Livewire::test(MatchingGifts::class)->assertOk();

        return $queries - $before;
    };

    expect($count(50))->toBe($count(5));
});
