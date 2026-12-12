<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Enums\PaymentMethod;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\OrganizationSetting;
use App\Models\Receipt;
use App\Services\Organization\OrganizationSettingsService;
use Database\Seeders\DemoNonprofitSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
 * Check constraints and ledger triggers exist only on PostgreSQL. Their tests
 * are grouped so that the SQLite run can leave them out, and the PostgreSQL
 * run is expected to finish with none skipped.
 */
pest()->group('pgsql')
    ->beforeEach(function (): void {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Runs on PostgreSQL only.');
        }
    })
    ->in('Feature/Database/Postgres');

/**
 * Record a gift through the application's own action. Unless told otherwise
 * it is a posted check, dated 15 March 2026 and designated in full to a new
 * fund. `$details` are `GiftData` arguments by name.
 */
function recordGift(Constituent $donor, int $amountCents, mixed ...$details): Gift
{
    $details['designations'] ??= [new DesignationData(Fund::factory()->create())];

    return app(RecordGiftAction::class)->handle(new GiftData(...[
        'donor' => $donor,
        'giftDate' => '2026-03-15',
        'amountCents' => $amountCents,
        'paymentMethod' => PaymentMethod::Check,
        ...$details,
    ]));
}

/**
 * Seed the demo nonprofit as of a fixed moment, so its figures are known.
 */
function seedDemoNonprofit(string $now = '2026-12-12 10:00:00'): void
{
    test()->travelTo($now);
    test()->seed(DemoNonprofitSeeder::class);
}

/**
 * Two people who share a household: its primary member and their spouse.
 *
 * @return array{Constituent, Constituent}
 */
function couple(): array
{
    $primary = Constituent::factory()->create();
    $spouse = Constituent::factory()->inHousehold($primary->household)->create();

    return [$primary, $spouse];
}

/**
 * Acknowledge a gift with a receipt that is in force.
 */
function acknowledge(Gift $gift): Receipt
{
    $receipt = Receipt::factory()->create(['constituent_id' => $gift->donor_id]);
    $receipt->gifts()->attach($gift);

    return $receipt;
}

/**
 * Give the organization what a receipt needs: Riverbend Community Fund,
 * Inc., EIN 12-3456789, at 200 Mill Street, signed by Jordan Ellis.
 */
function organizationReadyForReceipts(mixed ...$attributes): OrganizationSetting
{
    $settings = OrganizationSetting::factory()->readyForReceipts()->create(['name' => 'Riverbend Community Fund', ...$attributes]);

    app(OrganizationSettingsService::class)->forget();

    return $settings;
}

/**
 * Expect the database to refuse a statement, optionally with a message that
 * names the constraint or quotes the trigger. The statement runs in a
 * savepoint, so the refusal does not end the transaction the test runs in.
 *
 * @param  class-string<Throwable>  $exception
 */
function expectDatabaseToRefuse(Closure $statement, ?string $because = null, string $exception = QueryException::class): void
{
    expect(fn () => DB::transaction($statement))->toThrow($exception, $because);
}
