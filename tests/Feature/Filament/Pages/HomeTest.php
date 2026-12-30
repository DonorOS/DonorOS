<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\InteractionType;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Filament\Pages\DataHealth;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\Home;
use App\Filament\Pages\Reports\ExpiringCards;
use App\Filament\Pages\Reports\FirstTimeDonors;
use App\Filament\Pages\Reports\Lybunt;
use App\Filament\Pages\Reports\RecurringAttention;
use App\Filament\Resources\Gifts\GiftResource;
use App\Jobs\BuildMatchKeys;
use App\Livewire\DataHealthSummary;
use App\Livewire\HomeFigures;
use App\Livewire\StewardshipCues;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Household;
use App\Models\Interaction;
use App\Models\OrganizationSetting;
use App\Models\RecurringPlan;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The Home page on 12 December 2026, opened by a signed-in member of staff,
 * with the sections it counts after it is drawn already in place.
 */
function openHome(?User $staff = null): Testable
{
    test()->travelTo('2026-12-12 10:00:00');

    return Livewire::actingAs($staff ?? User::factory()->create())->withoutLazyLoading()->test(Home::class);
}

it('shows the year\'s revenue against the goal, retention, sustainers, and gifts to acknowledge', function () {
    OrganizationSetting::factory()->withGoal(100_000)->create();
    [$retained, $lapsed] = Constituent::factory()->count(2)->create()->all();
    recordGift($retained, 40_000, giftDate: '2026-02-01');
    recordGift($retained, 9_950, giftDate: '2026-12-12');
    recordGift($retained, 70_000, giftDate: '2025-12-31');
    recordGift($lapsed, 5_000, giftDate: '2025-06-01');
    recordGift($retained, 80_000, giftDate: '2026-02-01', asDraft: true);
    app(ReverseGiftAction::class)->handle(recordGift($retained, 20_000, giftDate: '2026-03-01'), ReversalReason::Refund, amountCents: 5_000, reversedOn: '2026-03-02');
    acknowledge(recordGift($retained, 1_000, giftDate: '2026-04-01'));
    RecurringPlan::factory()->create(['amount_cents' => 2_500]);

    openHome()
        ->assertSee('Today')
        ->assertSee('Saturday, December 12, 2026')
        ->assertSeeInOrder([
            '2026 revenue', '$659.50', '65% of the $1,000 goal',
            'Donor retention', '50%', '1 of last year\'s 2 donors have given again',
            'Monthly sustainers', '1', '$25.00 each month',
            'Unacknowledged gifts', '5', 'Review the queue',
        ], false)
        ->assertSeeHtml('href="'.e(GiftResource::getUrl('index', ['filters' => ['acknowledgment' => ['value' => 'unacknowledged']]])).'"');
});

it('measures the year from the month the fiscal year starts', function () {
    OrganizationSetting::factory()->fiscalYearStartingIn(7)->withGoal(100_000)->create();
    $donor = Constituent::factory()->create();
    recordGift($donor, 30_000, giftDate: '2026-06-30');
    recordGift($donor, 12_000, giftDate: '2026-07-01');

    openHome()->assertSeeInOrder(['FY 2026–27 revenue', '$120', '12% of the $1,000 goal']);
});

it('invites setting a goal when there is none and says when nothing is waiting', function () {
    openHome()
        ->assertSeeInOrder([
            '2026 revenue', '$0', 'Set an annual goal',
            'Donor retention', '—', 'No donors last year to compare with',
            'Monthly sustainers', '0', '$0.00 each month',
            'Unacknowledged gifts', '0', 'Every gift has been thanked',
            'Stewardship queue', '0 items', 'Nothing needs attention today.',
            'Recent gifts', 'No gifts have been posted yet.',
        ]);
});

it('queues failed and past-due recurring gifts with open tasks, most urgent first', function () {
    $louis = Constituent::factory()->create(['first_name' => 'Louis', 'last_name' => 'Calloway']);
    $rafael = Constituent::factory()->create(['first_name' => 'Rafael', 'last_name' => 'Montoya']);
    RecurringPlan::factory()->failed()->create(['constituent_id' => $louis->id, 'amount_cents' => 2_500, 'failure_count' => 4, 'last_failure_reason' => 'expired_card']);
    RecurringPlan::factory()->pastDue()->create(['constituent_id' => $rafael->id, 'amount_cents' => 2_000, 'failure_count' => 1, 'last_failure_reason' => 'card_declined']);
    RecurringPlan::factory()->create();
    Interaction::factory()->task()->create(['constituent_id' => $rafael->id, 'subject' => 'Call about the missed monthly gift', 'due_on' => '2026-12-08']);
    Interaction::factory()->task()->create(['constituent_id' => $louis->id, 'subject' => 'Send a renewal letter', 'due_on' => '2026-12-19']);
    Interaction::factory()->task()->create(['subject' => 'Already handled', 'completed_at' => '2026-12-01 09:00:00']);

    openHome()
        ->assertSeeInOrder([
            'Stewardship queue', '4 items',
            'Call about the missed monthly gift', 'Overdue · Dec 8', 'Rafael Montoya', 'Complete', 'Log outreach', 'Open profile',
            'Monthly gift payment failed', '$25.00', 'Failed', 'Louis Calloway', 'Expired card · 4 failed attempts',
            'Monthly gift is past due', '$20.00', 'Past due', 'Rafael Montoya', 'Card declined · 1 failed attempt',
            'Send a renewal letter', 'Due Dec 19', 'Louis Calloway',
            'Recent gifts',
        ])
        ->assertDontSee('Already handled');
});

it('draws a long queue a page at a time', function () {
    foreach (range(1, Home::QUEUE_PAGE + 3) as $number) {
        Interaction::factory()->task()->create(['subject' => sprintf('Thank-you call %02d', $number), 'due_on' => sprintf('2026-12-%02d', min($number, 28))]);
    }

    openHome()
        ->assertSee([(Home::QUEUE_PAGE + 3).' items', 'Thank-you call 01', sprintf('Thank-you call %02d', Home::QUEUE_PAGE), 'Show 3 more'])
        ->assertDontSee(sprintf('Thank-you call %02d', Home::QUEUE_PAGE + 1))
        ->call('showMoreOfQueue')
        ->assertSee(sprintf('Thank-you call %02d', Home::QUEUE_PAGE + 3))
        ->assertDontSee('Show 3 more');
});

it('completes a task from the queue, names it in the notice, and offers to undo it', function () {
    $grace = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Vance']);
    $task = Interaction::factory()->task()->create(['constituent_id' => $grace->id, 'subject' => 'Send a renewal letter', 'due_on' => '2026-12-19']);

    openHome()
        ->assertSee('Send a renewal letter')
        ->callAction('completeTask', arguments: ['task' => $task->id])
        ->assertNotified(taskCompletedNotice($task, 'Send a renewal letter · Grace Vance'))
        ->assertDontSee('Send a renewal letter')
        ->assertSee('Nothing needs attention today.');

    expect($task->refresh()->completed_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');
});

it('puts a completed task back in the queue from the Undo on its notice', function () {
    $grace = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Vance']);
    $task = Interaction::factory()->task()->create(['constituent_id' => $grace->id, 'subject' => 'Send a renewal letter', 'due_on' => '2026-12-19']);

    openHome()
        ->callAction('completeTask', arguments: ['task' => $task->id])
        ->assertSee('Nothing needs attention today.')
        ->dispatch('undo-complete-task', task: $task->id)
        ->assertNotified(Notification::make()->success()->title('Task reopened')->body('Send a renewal letter · Grace Vance'))
        ->assertSeeInOrder(['Send a renewal letter', 'Due Dec 19', 'Grace Vance', 'Complete'])
        ->assertDontSee('Nothing needs attention today.');

    expect($task->refresh()->completed_at)->toBeNull();
});

it('names whom a completed task concerns', function (Closure $concerning, ?string $subject, string $notice) {
    $task = Interaction::factory()->task()->state($concerning())->create(['subject' => $subject]);

    openHome()
        ->callAction('completeTask', arguments: ['task' => $task->id])
        ->assertNotified(taskCompletedNotice($task, $notice));
})->with([
    'a person' => [fn () => ['constituent_id' => Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace'])->id], 'Call to thank', 'Call to thank · Ada Lovelace'],
    'a household' => [fn () => ['constituent_id' => null, 'household_id' => Household::factory()->create(['name' => 'The Lovelace Household'])->id], 'Invite to the gala', 'Invite to the gala · The Lovelace Household'],
    'a gift' => [fn () => ['constituent_id' => null, 'gift_id' => recordGift(Constituent::factory()->create(['first_name' => 'Hugo', 'last_name' => 'Voss']), 5_000)->id], 'Send a photo of the bench', 'Send a photo of the bench · Hugo Voss'],
    'no subject' => [fn () => ['constituent_id' => Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace'])->id], null, 'Ada Lovelace'],
    'words that look like markup' => [fn () => ['constituent_id' => Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace'])->id], 'Thank <b>both</b> & renew', 'Thank &lt;b&gt;both&lt;/b&gt; &amp; renew · Ada Lovelace'],
]);

it('animates the queue only when a task leaves it or comes back', function () {
    $ada = Constituent::factory()->create();
    $task = Interaction::factory()->task()->create(['constituent_id' => $ada->id]);

    $page = openHome()->mountAction('logOutreach', ['constituent' => $ada->id, 'subject' => 'Follow up']);
    expect($page->effects['transition'] ?? null)->toBe(['skip' => true]);

    $page->unmountAction()->callAction('completeTask', arguments: ['task' => $task->id]);
    expect($page->effects)->not->toHaveKey('transition');

    $page->dispatch('undo-complete-task', task: $task->id);
    expect($page->effects)->not->toHaveKey('transition');
});

it('logs outreach about an item in the queue to the donor\'s timeline', function () {
    $staff = User::factory()->create();
    $louis = Constituent::factory()->create(['first_name' => 'Louis', 'last_name' => 'Calloway']);
    $plan = RecurringPlan::factory()->failed()->create(['constituent_id' => $louis->id]);

    openHome($staff)
        ->mountAction('logOutreach', ['constituent' => $louis->id, 'subject' => 'Monthly gift payment failed'])
        ->assertMountedActionModalSee('Log outreach to Louis Calloway')
        ->fillForm(['type' => InteractionType::Email->value, 'body' => 'Sent a link to update the card.'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified('Outreach logged')
        ->assertSee('Monthly gift payment failed');

    expect(Interaction::query()->sole()->only(['type', 'constituent_id', 'subject', 'body', 'created_by']))->toBe([
        'type' => InteractionType::Email,
        'constituent_id' => $louis->id,
        'subject' => 'Monthly gift payment failed',
        'body' => 'Sent a link to update the card.',
        'created_by' => $staff->id,
    ])->and($plan->refresh()->failure_count)->toBe($plan->failure_count);
});

it('needs to know what happened before it logs outreach', function () {
    $louis = Constituent::factory()->create();
    RecurringPlan::factory()->failed()->create(['constituent_id' => $louis->id]);

    openHome()
        ->callAction('logOutreach', data: ['body' => ''], arguments: ['constituent' => $louis->id])
        ->assertHasFormErrors(['body' => 'required']);

    $this->assertDatabaseCount('interactions', 0);
});

it('lists the latest posted gifts with their fund, campaign, and credit', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $william = Constituent::factory()->create(['first_name' => 'William', 'last_name' => 'King']);
    $fund = Fund::factory()->create(['name' => 'General Fund']);
    $campaign = Campaign::factory()->create(['name' => 'Year-End Appeal']);
    $older = recordGift($william, 2_500, giftDate: '2026-11-01', designations: [new DesignationData($fund)]);
    $newer = recordGift($ada, 50_000, giftDate: '2026-12-10', designations: [new DesignationData($fund, campaign: $campaign)], softCredits: [new SoftCreditData($william, SoftCreditType::HouseholdMember)]);
    recordGift($ada, 77_700, giftDate: '2026-12-11', asDraft: true);
    app(ReverseGiftAction::class)->handle($older, ReversalReason::Refund, amountCents: 500, reversedOn: '2026-12-11');

    openHome()
        ->assertSeeInOrder([
            'Recent gifts',
            'Ada Lovelace', '$500.00', 'General Fund', '· Year-End Appeal', 'Hard credit', 'Soft credit to William King', 'Dec 10, 2026',
            'William King', '$25.00', 'General Fund', 'Hard credit', 'Nov 1, 2026',
        ])
        ->assertSeeHtml('href="'.GiftResource::getUrl('view', ['record' => $newer]).'"')
        ->assertDontSee('$777.00')
        ->assertDontSee('-$5.00');
});

it('shows only the eight latest gifts', function () {
    $donor = Constituent::factory()->create();
    foreach (range(1, 9) as $day) {
        recordGift($donor, $day * 1_100, giftDate: "2026-12-0{$day}");
    }

    openHome()->assertSee('$99.00')->assertSee('$22.00')->assertDontSee('$11.00');
});

it('shows a gift recorded from Quick Gift without a reload', function () {
    $page = openHome()->assertSee('No gifts have been posted yet.');

    recordGift(Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), 12_300, giftDate: '2026-12-12');

    $page->dispatch('gift-recorded')
        ->assertSeeInOrder(['Recent gifts', 'Ada Lovelace', '$123.00']);
});

it('works out the figures again when a gift is recorded from Quick Gift', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $figures = Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(HomeFigures::class)
        ->assertSeeInOrder(['2026 revenue', '$0', 'Unacknowledged gifts', '0']);

    recordGift(Constituent::factory()->create(), 12_300, giftDate: '2026-12-12');

    $figures->dispatch('gift-recorded')->assertSeeInOrder(['2026 revenue', '$123', 'Unacknowledged gifts', '1', 'Review the queue']);
});

it('draws Home before it works out the figures, the cues, and the checks', function () {
    $this->travelTo('2026-12-12 10:00:00');

    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertSeeInOrder(['2026 revenue', 'Donor retention', 'Monthly sustainers', 'Unacknowledged gifts', 'Stewardship queue'])
        ->assertSeeHtml('data-figures-loading')
        ->assertDontSee('Every gift has been thanked')
        ->assertSeeInOrder(['Worth a look', 'Counting the donors worth a look…', 'Recent gifts', 'Data health', 'Checking the records on file…'])
        ->assertDontSeeHtml('data-cue=')
        ->assertDontSee('Every check is clear.');
});

it('works out the figures, the cues, and the checks only for someone who may see them', function () {
    Livewire::withoutLazyLoading()->test(StewardshipCues::class)->assertForbidden();
    Livewire::withoutLazyLoading()->test(HomeFigures::class)->assertForbidden();

    Livewire::actingAs(User::factory()->viewer()->create())->withoutLazyLoading()->test(DataHealthSummary::class)->assertForbidden();
});

it('counts the cues again when a gift is recorded from Quick Gift', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $cues = Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(StewardshipCues::class)->assertDontSee('Worth a look');

    recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-12-12');

    $cues->dispatch('gift-recorded')->assertSee('1 first-time donor from the last twelve months is not yet receipted');
});

it('cues the donors worth a look beside the queue, each with its list and what clears it', function () {
    recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-10-01');
    recordGift(Constituent::factory()->create(), 5_000, giftDate: '2026-11-01');
    acknowledge(recordGift(Constituent::factory()->create(), 5_000, giftDate: '2025-06-01'));

    openHome()
        ->assertSeeInOrder([
            'Worth a look',
            'data-cue="first-time-donors"', '2 first-time donors from the last twelve months are not yet receipted',
            'A receipt or a year-end statement that lists the gift takes them off this list. A call or a note does not.',
            'data-cue="lapsed-donors"', '1 donor gave last fiscal year and has not yet given this year',
            'Their next gift takes them off this list.',
        ], false)
        ->assertSeeHtml('href="'.FirstTimeDonors::getUrl().'"')
        ->assertSeeHtml('href="'.Lybunt::getUrl().'"')
        ->assertDontSeeHtml('data-cue="recurring-attention"');
});

it('cues a recurring gift whose card is about to expire, before its charge fails', function () {
    RecurringPlan::factory()->cardExpires('2027-01-31')->create();
    RecurringPlan::factory()->cardExpires('2029-06-30')->create();

    openHome()
        ->assertSeeInOrder([
            'data-cue="expiring-cards"', '1 recurring gift is paid by a card that has expired or expires within 60 days',
            'A newer card takes it off this list once the gateway reports it',
        ], false)
        ->assertSeeHtml('href="'.ExpiringCards::getUrl().'"')
        ->assertDontSeeHtml('data-cue="recurring-attention"');
});

it('leaves the cues out when no one is waiting', function () {
    openHome()->assertDontSee('Worth a look')->assertDontSeeHtml('data-cues');
});

it('shows a viewer the cues, and not the checks of records they may not open', function () {
    Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    RecurringPlan::factory()->failed()->create();

    openHome(User::factory()->viewer()->create())
        ->assertSee('1 recurring gift failed or is past due')
        ->assertSeeHtml('href="'.RecurringAttention::getUrl().'"')
        ->assertDontSee('Data health')
        ->assertDontSeeHtml('data-data-health');
});

it('shows what the checks of the records on file found, with a way into each list', function () {
    OrganizationSetting::factory()->create();
    Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    personOnFile('Elena', 'Morales', email: 'elena@example.org');
    personOnFile('Elena', 'Morales', email: 'elena@example.org');
    buildMatchKeys();

    openHome()
        ->assertSeeInOrder(['Data health', 'All checks', 'data-check="likely-duplicates"', 'Likely duplicates', '>1<', 'pair', 'data-check="incomplete-name"', 'Incomplete name', '>1<', 'record'], false)
        ->assertSeeHtml('href="'.DataHealth::getUrl().'"')
        ->assertSeeHtml('href="'.Duplicates::getUrl().'"')
        ->assertSeeHtml('href="'.DataHealth::getUrl(['check' => 'incomplete-name']).'"')
        ->assertDontSeeHtml('data-check="dormant"')
        ->assertDontSee('Every check is clear.')
        ->assertDontSee('Still comparing');
});

it('says so when every check of the records on file is clear', function () {
    OrganizationSetting::factory()->create();

    openHome()->assertSeeInOrder(['Data health', 'Every check is clear.'])->assertDontSeeHtml('data-check=');
});

it('says while the records on file are still being compared, and queues the comparison', function () {
    Queue::fake();
    OrganizationSetting::factory()->withoutMatchKeys()->create();

    openHome()->assertSeeInOrder(['Data health', 'Still comparing the records on file for duplicates.']);

    Queue::assertPushed(BuildMatchKeys::class, 1);
});

it('does not queue the comparison for someone who cannot open the checks', function () {
    Queue::fake();
    OrganizationSetting::factory()->withoutMatchKeys()->create();

    openHome(User::factory()->viewer()->create())->assertDontSee('Still comparing');

    Queue::assertNothingPushed();
});
