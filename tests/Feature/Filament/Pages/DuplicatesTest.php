<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Pages\Duplicates;
use App\Jobs\BuildMatchKeys;
use App\Models\Constituent;
use App\Models\DuplicateDismissal;
use App\Models\OrganizationSetting;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The review of possible duplicates: two records side by side, merged or
 * set aside by a person, and by no one who may only read.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    OrganizationSetting::factory()->create();
});

function openDuplicates(?User $as = null, string $tab = 'likely'): Testable
{
    return Livewire::actingAs($as ?? User::factory()->create())->withQueryParams(['tab' => $tab])->test(Duplicates::class);
}

it('shows each pair side by side with what the two share', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org', phone: '541-555-0101', street: '12 Mill St', postalCode: '97477');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    personOnFile('Marco', 'Diaz', email: 'family@example.org');
    personOnFile('Rosa', 'Diaz', email: 'family@example.org');
    recordGift($first, 12_500, giftDate: '2026-03-01');
    buildMatchKeys();

    openDuplicates()
        ->assertOk()
        ->assertSeeInOrder(['Likely', '1', 'Possible', '1', 'Set aside', '0'])
        ->assertSeeHtml('data-pair="'.$first->id.'-'.$second->id.'"')
        ->assertSee('Same name and email address')
        ->assertSee('541-555-0101')
        ->assertSee('12 Mill St')
        ->assertSee('$125.00 lifetime · last Mar 1, 2026')
        ->assertSee('No gifts')
        ->assertDontSee('Same email address')
        ->assertDontSee('still comparing');
});

it('shows the possible pairs on their own tab', function () {
    $marco = personOnFile('Marco', 'Diaz', email: 'family@example.org');
    $rosa = personOnFile('Rosa', 'Diaz', email: 'family@example.org');
    buildMatchKeys();

    openDuplicates(tab: 'possible')
        ->assertSeeHtml('data-pair="'.$marco->id.'-'.$rosa->id.'"')
        ->assertSee('Same email address');

    openDuplicates()->assertDontSeeHtml('data-pair=')->assertSee('No likely duplicates to review');
});

it('merges a pair into the record a person chooses to keep', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org', phone: '541-555-0101');
    buildMatchKeys();
    $user = User::factory()->create();

    openDuplicates($user)
        ->callAction('merge', data: ['keep' => $second->id], arguments: ['first' => $first->id, 'second' => $second->id])
        ->assertHasNoActionErrors()
        ->assertNotified('Records merged')
        ->assertDontSeeHtml('data-pair=');

    expect(Constituent::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and($second->refresh()->isArchived())->toBeFalse()
        ->and($second->emailAddresses()->pluck('email')->all())->toBe(['elena@example.org'])
        ->and($second->interactions()->sole()->created_by)->toBe($user->id);
});

it('shows the name in its notice as it was typed, not as markup', function () {
    $markup = '<a href="https://example.test/sign-in">Sign in again</a>';
    $first = personOnFile('Elena', $markup, email: 'elena@example.org');
    $second = personOnFile('Elena', $markup, email: 'elena@example.org');
    buildMatchKeys();

    openDuplicates()
        ->callAction('merge', data: ['keep' => $second->id], arguments: ['first' => $first->id, 'second' => $second->id])
        ->assertHasNoActionErrors()
        ->assertNotified(
            Notification::make()
                ->success()
                ->title('Records merged')
                ->body('Everything is now with Elena &lt;a href=&quot;https://example.test/sign-in&quot;&gt;Sign in again&lt;/a&gt;.'),
        );
});

it('asks which record to keep before it merges', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    buildMatchKeys();

    openDuplicates()
        ->callAction('merge', data: ['keep' => null], arguments: ['first' => $first->id, 'second' => $second->id])
        ->assertHasActionErrors(['keep' => 'required']);

    expect(Constituent::query()->count())->toBe(2);
});

it('sets a pair aside, and offers it again when asked', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    buildMatchKeys();
    $user = User::factory()->create(['name' => 'Jordan Ellis']);

    openDuplicates($user)
        ->callAction('dismiss', arguments: ['first' => $first->id, 'second' => $second->id])
        ->assertNotified('Set aside')
        ->assertDontSeeHtml('data-pair=');

    $dismissal = DuplicateDismissal::query()->sole();

    expect($dismissal->only(['constituent_id', 'other_constituent_id', 'dismissed_by']))
        ->toBe(['constituent_id' => $first->id, 'other_constituent_id' => $second->id, 'dismissed_by' => $user->id]);

    openDuplicates($user, Duplicates::SET_ASIDE)
        ->assertSeeHtml('data-dismissal="'.$dismissal->id.'"')
        ->assertSee('Set aside Dec 12, 2026 by Jordan Ellis')
        ->callAction('reviewAgain', arguments: ['dismissal' => $dismissal->id])
        ->assertSee('Nothing has been set aside');

    openDuplicates($user)->assertSeeHtml('data-pair="'.$first->id.'-'.$second->id.'"');
});

it('acts on nothing when a record it is asked about has been archived', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $archived = personOnFile('Elena', 'Morales', email: 'elena@example.org', attributes: ['archived_at' => now()]);

    openDuplicates()->callAction('dismiss', arguments: ['first' => $first->id, 'second' => $archived->id]);

    expect(DuplicateDismissal::query()->count())->toBe(0);
});

it('pages through more pairs than one page holds', function () {
    foreach (range(1, 12) as $family) {
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
        personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org");
    }

    buildMatchKeys();

    $page = openDuplicates()->assertSee('1 to 10 of 12 pairs');

    expect(substr_count($page->html(), 'data-pair='))->toBe(10);

    $page->call('showPage', 2)->assertSee('11 to 12 of 12 pairs');

    expect(substr_count($page->html(), 'data-pair='))->toBe(2);
});

it('steps back a page when the last pair on the last page is dealt with', function () {
    $pairs = [];

    foreach (range(1, 11) as $family) {
        $pairs[] = [personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org"), personOnFile('Elena', "Morales{$family}", email: "elena{$family}@example.org")];
    }

    buildMatchKeys();
    [$first, $second] = $pairs[10];

    $page = openDuplicates()
        ->call('showPage', 2)
        ->callAction('dismiss', arguments: ['first' => $first->id, 'second' => $second->id]);

    expect(substr_count($page->html(), 'data-pair='))->toBe(10);
});

it('says so while the records on file are still being compared, and queues the comparison', function () {
    Queue::fake();
    OrganizationSetting::query()->update(['match_keys_built_at' => null]);

    openDuplicates()->assertSee('still comparing the records on file');

    Queue::assertPushed(BuildMatchKeys::class, 1);
});

it('shows the pairs to someone who may only read, without the means to act', function () {
    $first = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    $second = personOnFile('Elena', 'Morales', email: 'elena@example.org');
    buildMatchKeys();
    $pair = ['first' => $first->id, 'second' => $second->id];

    $page = openDuplicates(User::factory()->role(UserRole::Finance)->create())
        ->assertOk()
        ->assertSeeHtml('data-pair="'.$first->id.'-'.$second->id.'"')
        ->assertDontSee('Not a duplicate')
        ->assertActionHidden('merge', $pair)
        ->assertActionHidden('dismiss', $pair);

    $page->call('mountAction', 'dismiss', $pair)->assertActionNotMounted();
    $page->call('mountAction', 'merge', $pair)->assertActionNotMounted();

    expect(DuplicateDismissal::query()->count())->toBe(0)
        ->and(Constituent::query()->count())->toBe(2);
});
