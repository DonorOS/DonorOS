<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Enums\PaymentMethod;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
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
