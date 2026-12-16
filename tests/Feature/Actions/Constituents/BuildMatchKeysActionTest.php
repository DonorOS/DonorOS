<?php

declare(strict_types=1);

use App\Actions\Constituents\BuildMatchKeysAction;
use App\Actions\Setup\CompleteSetupAction;
use App\Actions\Setup\Data\SetupData;
use App\Jobs\BuildMatchKeys;
use App\Models\Constituent;
use App\Models\ConstituentMatchKey;
use App\Models\EmailAddress;
use App\Models\OrganizationSetting;
use App\Services\Constituents\MatchKeyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\Queue;

/*
 * The one-time building of match keys for the constituents an installation
 * already had: in slices, from where it stopped, and once.
 */

/**
 * Constituents written without an action, as they were before keys were
 * kept, each with an email address.
 *
 * @return list<int> Their ids, in order.
 */
function constituentsWithoutKeys(int $count): array
{
    return Constituent::factory()->count($count)->create()
        ->each(fn (Constituent $constituent) => EmailAddress::factory()->create(['constituent_id' => $constituent->id]))
        ->modelKeys();
}

function settingsOnFile(): OrganizationSetting
{
    return OrganizationSetting::query()->findOrFail(OrganizationSetting::SINGLETON_ID);
}

it('builds the keys a slice at a time, and says when it has finished', function () {
    OrganizationSetting::factory()->withoutMatchKeys()->create();
    $ids = constituentsWithoutKeys(5);
    $build = app(BuildMatchKeysAction::class);
    $withKeys = fn (): array => ConstituentMatchKey::query()->distinct()->orderBy('constituent_id')->pluck('constituent_id')->all();

    expect(app(MatchKeyService::class)->isBuilt())->toBeFalse()
        ->and($build->handle(2))->toBeFalse()
        ->and($withKeys())->toBe([$ids[0], $ids[1]])
        ->and(settingsOnFile()->match_keys_cursor)->toBe($ids[1])
        ->and($build->handle(2))->toBeFalse()
        ->and($withKeys())->toBe([$ids[0], $ids[1], $ids[2], $ids[3]])
        ->and(app(MatchKeyService::class)->isBuilt())->toBeFalse()
        ->and($build->handle(2))->toBeTrue()
        ->and($withKeys())->toBe($ids)
        ->and(settingsOnFile()->match_keys_cursor)->toBeNull()
        ->and(settingsOnFile()->match_keys_built_at)->not->toBeNull()
        ->and(app(MatchKeyService::class)->isBuilt())->toBeTrue();
});

it('changes nothing when a slice is done again', function () {
    OrganizationSetting::factory()->withoutMatchKeys()->create();
    constituentsWithoutKeys(3);
    $build = app(BuildMatchKeysAction::class);

    $build->handle(2);
    $first = ConstituentMatchKey::query()->orderBy('id')->pluck('key', 'id')->all();

    settingsOnFile()->forceFill(['match_keys_cursor' => null])->save();
    $build->handle(2);

    expect(ConstituentMatchKey::query()->orderBy('id')->pluck('key', 'id')->all())->toBe($first);
});

it('does nothing once the keys are built', function () {
    OrganizationSetting::factory()->create();
    constituentsWithoutKeys(2);

    expect(app(BuildMatchKeysAction::class)->handle())->toBeTrue()
        ->and(ConstituentMatchKey::query()->count())->toBe(0);
});

it('builds for an installation whose settings nobody has saved', function () {
    constituentsWithoutKeys(2);

    expect(app(BuildMatchKeysAction::class)->handle())->toBeTrue()
        ->and(ConstituentMatchKey::query()->distinct()->count('constituent_id'))->toBe(2)
        ->and(app(MatchKeyService::class)->isBuilt())->toBeTrue()
        ->and(app(OrganizationSettingsService::class)->current()->name)->toBe(config('app.name'));
});

it('queues the work once, however often it is asked for', function () {
    Queue::fake();
    OrganizationSetting::factory()->withoutMatchKeys()->create();
    $build = app(BuildMatchKeysAction::class);

    $build->start();
    $build->start();

    Queue::assertPushed(BuildMatchKeys::class, 1);
});

it('queues nothing once the keys are built', function () {
    Queue::fake();
    OrganizationSetting::factory()->create();

    app(BuildMatchKeysAction::class)->start();

    Queue::assertNothingPushed();
});

it('works through every constituent in short jobs, each queueing the next', function () {
    OrganizationSetting::factory()->withoutMatchKeys()->create();
    $ids = constituentsWithoutKeys(5);

    BuildMatchKeys::dispatch(2);

    expect(ConstituentMatchKey::query()->distinct()->orderBy('constituent_id')->pluck('constituent_id')->all())->toBe($ids)
        ->and(app(MatchKeyService::class)->isBuilt())->toBeTrue();
});

it('has nothing to build for an organization that is only now set up', function () {
    app(CompleteSetupAction::class)->handle(new SetupData('Ada Lovelace', 'ada@riverbend.example', 'correct horse battery', 'Riverbend Community Fund'));

    expect(app(MatchKeyService::class)->isBuilt())->toBeTrue();
});
