<?php

declare(strict_types=1);

use App\Filament\Pages\DataHealth;
use App\Filament\Pages\Duplicates;
use App\Jobs\BuildMatchKeys;
use App\Livewire\DataHealthCount;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\OrganizationSetting;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The checks of the records on file: a count for each, the list behind
 * one, and its export.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    OrganizationSetting::factory()->create();
});

function openDataHealth(string $check = ''): Testable
{
    return Livewire::actingAs(User::factory()->create())->withQueryParams(array_filter(['check' => $check]))->test(DataHealth::class);
}

it('shows what each check found, with a way into its list', function () {
    Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    personOnFile('Elena', 'Morales', email: 'elena@example.org');
    personOnFile('Elena', 'Morales', email: 'elena@example.org');
    buildMatchKeys();

    Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(DataHealth::class)
        ->assertOk()
        ->assertSeeInOrder(['Likely duplicates', 'Cannot be sent a receipt', 'Deceased with open items', 'No way to reach', 'Household role not set', 'Incomplete name', 'Dormant'])
        ->assertSeeHtml('href="'.Duplicates::getUrl().'"')
        ->assertSeeHtml('href="'.DataHealth::getUrl(['check' => 'incomplete-name']).'"')
        ->assertSeeInOrder(['data-check="likely-duplicates"', 'data-count="1"', 'pair', 'data-check="cannot-be-receipted"', 'data-count="0"', 'None', 'data-check="incomplete-name"', 'data-count="1"', 'record'], false)
        ->assertActionHidden('export')
        ->assertDontSee('still comparing');
});

it('names the checks before it counts them', function () {
    Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);

    $this->actingAs(User::factory()->create())
        ->get('/data-health')
        ->assertOk()
        ->assertSeeInOrder(['Likely duplicates', 'Cannot be sent a receipt', 'Incomplete name', 'Dormant'])
        ->assertSeeHtml('data-counting')
        ->assertDontSeeHtml('data-count=');
});

it('counts a check only for someone who may see the records, and only a check there is', function () {
    Livewire::withoutLazyLoading()->test(DataHealthCount::class, ['check' => 'incomplete-name'])->assertForbidden();
    Livewire::actingAs(User::factory()->viewer()->create())->withoutLazyLoading()->test(DataHealthCount::class, ['check' => 'incomplete-name'])->assertForbidden();
    Livewire::actingAs(User::factory()->create())->withoutLazyLoading()->test(DataHealthCount::class, ['check' => 'everything'])->assertForbidden();

    Constituent::factory()->count(2)->create(['last_name' => null]);

    Livewire::actingAs(User::factory()->finance()->create())->withoutLazyLoading()->test(DataHealthCount::class, ['check' => 'incomplete-name'])
        ->assertSeeHtml('data-count="2"')
        ->assertSee('records')
        ->assertDontSeeHtml('wire:poll');
});

it('counts the duplicates again while the records are still being compared', function () {
    Queue::fake();
    personOnFile('Elena', 'Morales', email: 'elena@example.org');
    OrganizationSetting::query()->update(['match_keys_built_at' => null]);
    $staff = User::factory()->create();

    Livewire::actingAs($staff)->withoutLazyLoading()->test(DataHealthCount::class, ['check' => 'likely-duplicates'])->assertSeeHtml('wire:poll.15s');
    Livewire::actingAs($staff)->withoutLazyLoading()->test(DataHealthCount::class, ['check' => 'dormant'])->assertDontSeeHtml('wire:poll');
});

it('lists the records one check found, with what is particular to each', function () {
    $noLast = Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    $noFirst = Constituent::factory()->create(['first_name' => null, 'last_name' => 'Okafor']);
    $complete = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    recordGift($noLast, 12_500, giftDate: '2026-03-01');

    openDataHealth('incomplete-name')
        ->assertSee('People with no first name or no last name')
        ->assertCanSeeTableRecords([$noLast, $noFirst])
        ->assertCanNotSeeTableRecords([$complete])
        ->assertTableColumnExists('detail')
        ->assertTableColumnStateSet('detail', 'No last name', record: $noLast)
        ->assertTableColumnStateSet('detail', 'No first name', record: $noFirst)
        ->assertTableColumnFormattedStateSet('lifetime_cents', '$125.00', record: $noLast)
        ->assertActionVisible('export');
});

it('leaves out the column of particulars for a check that has none', function () {
    $unreachable = Constituent::factory()->create();

    openDataHealth('no-way-to-reach')
        ->assertCanSeeTableRecords([$unreachable])
        ->assertTableColumnHidden('detail');
});

it('exports a check\'s list as CSV', function () {
    $cher = Constituent::factory()->create(['first_name' => 'Cher', 'last_name' => null]);
    EmailAddress::factory()->primary()->create(['constituent_id' => $cher->id, 'email' => 'cher@example.org']);
    $abel = Constituent::factory()->create(['first_name' => null, 'last_name' => '=Abel']);
    recordGift($cher, 125_050, giftDate: '2026-03-01');

    openDataHealth('incomplete-name')
        ->assertExports('data-health-incomplete-name-2026-12-12.csv', implode("\n", [
            'Record,Name,Type,Missing,Email,Phone,Lifetime,"Last gift"',
            $abel->id.',\'=Abel,Individual,"No first name",,,0.00,',
            $cher->id.',Cher,Individual,"No last name",cher@example.org,,1250.50,2026-03-01',
            '',
        ]));
});

it('says so when a check finds nothing', function () {
    openDataHealth('dormant')->assertCountTableRecords(0)->assertSee('Nothing to fix here');
});

it('sends the duplicates check to the page where pairs are reviewed', function () {
    openDataHealth('likely-duplicates')->assertRedirect(Duplicates::getUrl());
});

it('shows every check when asked for one that does not exist', function () {
    openDataHealth('everything')->assertSet('check', '')->assertSee('Incomplete name')->assertSee('Dormant');
});

it('says so while the records on file are still being compared, and queues the comparison', function () {
    Queue::fake();
    OrganizationSetting::query()->update(['match_keys_built_at' => null]);

    openDataHealth()->assertSee('still comparing the records on file');

    Queue::assertPushed(BuildMatchKeys::class, 1);
});

it('is reached from People & Households, which stays highlighted', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/people')->assertOk()->assertSee('Data health')->assertSee(DataHealth::getUrl(), false);

    foreach (['/data-health', '/data-health?check=dormant', '/data-health/duplicates'] as $address) {
        $page = (string) $this->actingAs($user)->get($address)->assertOk()->getContent();

        expect(preg_match('~fi-sidebar-item fi-active[^>]*>.*?fi-sidebar-item-label"\s*>\s*([^<]+?)\s*<~s', $page, $active))->toBe(1)
            ->and(html_entity_decode($active[1]))->toBe('People & Households');
    }
});
