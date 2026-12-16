<?php

declare(strict_types=1);

use App\Enums\ConstituentType;
use App\Models\Constituent;
use App\Models\ImportRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/*
 * A long import is worked through a slice at a time. These hold the
 * queries a slice repeats to an index, so that a slice late in a run of
 * half a million rows costs what the first did.
 */

/**
 * PostgreSQL's plan for a query, as text.
 *
 * @param  Builder<*>|Relation<*, *, *>  $query
 */
function planFor(Builder|Relation $query): string
{
    return implode("\n", array_column(DB::select('EXPLAIN '.$query->toRawSql()), 'QUERY PLAN'));
}

it('reads the next rows of a run through the index on the row number, with nothing to sort', function () {
    [$other, $run] = [ImportRun::factory()->create(), ImportRun::factory()->create()];

    foreach ([$other, $run] as $each) {
        DB::statement(
            "insert into import_run_rows (import_run_id, row_number, cells, status) select ?, number, '[]', case when number % 9 = 0 then 'issue' else 'new' end from generate_series(2, 20001) as number",
            [$each->id],
        );
    }

    DB::statement('analyze import_run_rows');

    $run->forceFill(['row_cursor' => 12_000])->save();

    $plan = planFor($run->rowsAhead()->limit(250));

    expect($plan)->toContain('Index Scan using import_run_rows_import_run_id_row_number_unique')
        ->not->toContain('Sort')
        ->not->toContain('Seq Scan');
});

it('can find an organization by its name, whatever its case, through an index', function () {
    Constituent::factory()->organization()->create(['organization_name' => 'Difference Engines Ltd']);

    // A table this small is read whole unless that is ruled out. With it ruled out, the plan shows the index fits the search.
    DB::statement('set local enable_seqscan = off');

    $plan = planFor(Constituent::query()
        ->where('type', ConstituentType::Organization)
        ->whereRaw('lower(organization_name) = ?', ['difference engines ltd']));

    expect($plan)->toContain('constituents_organization_name_lower_index');
});
