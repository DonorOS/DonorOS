<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Receipt;
use App\Services\Search\WorkspaceSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * The searches of the workspace, and whether a gift still stands, are
 * answered through indexes that only PostgreSQL has. These hold each
 * lookup to its index, so that neither reads the whole ledger once it
 * holds millions of gifts. The tables here are small, and would be read
 * whole, or through any index in order, unless that is ruled out. With
 * only bitmap scans left, a table is read through an index only where the
 * index fits the condition, so the plan names each index that does.
 */

/**
 * PostgreSQL's plan for a query, when it may read a table only through an
 * index that fits a condition.
 *
 * @param  Builder<*>  $query
 */
function indexedPlanFor(Builder $query): string
{
    DB::statement('set local enable_seqscan = off');
    DB::statement('set local enable_indexscan = off');
    DB::statement('set local enable_indexonlyscan = off');

    return implode("\n", array_column(DB::select('EXPLAIN '.$query->toRawSql()), 'QUERY PLAN'));
}

it('finds a constituent by name or email address through an index on each', function () {
    personOnFile('Ada', 'Lovelace', email: 'ada@example.org');

    expect(indexedPlanFor(Constituent::query()->search('lovelace')))
        ->toContain('constituents_display_name_trigram_index')
        ->toContain('constituents_sort_name_trigram_index')
        ->toContain('email_addresses_email_trigram_index');
});

it('finds a gift by its donor and by every number the top bar searches, through an index on each', function () {
    recordGift(Constituent::factory()->create(), 25_000, paymentMethod: PaymentMethod::Check, checkNumber: '774410', processor: 'stripe', processorPaymentId: 'pi_774410');

    // After a migration nearly every reference names a gift, so that only the index on the id itself narrows them.
    DB::statement("insert into external_references (referenceable_type, referenceable_id, source, external_id, created_at, updated_at) select 'gift', n, 'legacy_import', 'LEGACY-' || n, now(), now() from generate_series(1, 5000) as n");
    // Autovacuum moves new rows from a trigram index's list of pending entries into the index itself, in time.
    DB::select("select gin_clean_pending_list('external_references_external_id_trigram_index')");
    DB::statement('analyze external_references');

    $gifts = Gift::query();
    app(WorkspaceSearchService::class)->gifts($gifts, '774410');

    expect(indexedPlanFor($gifts))
        ->toContain('constituents_display_name_trigram_index')
        ->toContain('gifts_check_number_trigram_index')
        ->toContain('gifts_processor_payment_id_trigram_index')
        ->toContain('receipts_receipt_number_trigram_index')
        ->toContain('external_references_external_id_trigram_index');
});

it('finds the receipts whose email waits or could not be sent through an index that holds only those', function () {
    Receipt::factory()->create();

    expect(indexedPlanFor(Receipt::query()->waitingToBeEmailed()))->toContain('receipts_email_queued_index')
        ->and(indexedPlanFor(Receipt::query()->notEmailedSince(now()->subDays(30))))->toContain('receipts_email_failed_index');
});

it('tells whether a gift still stands from the index of posted reversals', function () {
    recordGift(Constituent::factory()->create(), 25_000);

    expect(indexedPlanFor(Gift::query()->standing()))->toContain('gifts_posted_reversals_index');
});
