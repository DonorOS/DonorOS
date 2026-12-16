<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * The checks on an import run. Its kind and its stage were first checked by
 * constraints with no name of their own, which a migration replaced with
 * named ones when the lists grew.
 */

it('checks a run\'s kind and stage by name, and keeps none of the checks they replaced', function () {
    $checks = DB::select(<<<'SQL'
        select c.conname as name, pg_get_constraintdef(c.oid) as definition
        from pg_constraint c
        where c.conrelid = 'import_runs'::regclass and c.contype = 'c'
        order by c.conname
        SQL);

    expect(array_column($checks, 'name'))->toBe(['import_runs_duplicate_policy_check', 'import_runs_status_known', 'import_runs_type_known']);

    $definitions = array_column($checks, 'definition', 'name');

    foreach (['funds', 'campaigns', 'constituents', 'gifts', 'notes'] as $type) {
        expect($definitions['import_runs_type_known'])->toContain("'{$type}'");
    }

    foreach (['staging', 'mapping', 'checking', 'ready', 'importing', 'finished', 'failed', 'canceled'] as $status) {
        expect($definitions['import_runs_status_known'])->toContain("'{$status}'");
    }
});

it('points an import row at the fund and the campaign it names, and lets go of either that is deleted', function () {
    $keys = DB::select(<<<'SQL'
        select a.attname as "column", c.confrelid::regclass::text as "table", c.confdeltype as on_delete
        from pg_constraint c
        join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any (c.conkey)
        where c.conrelid = 'import_run_rows'::regclass and c.contype = 'f' and a.attname in ('fund_id', 'campaign_id')
        order by a.attname
        SQL);

    expect(array_map(fn (object $key): array => (array) $key, $keys))->toBe([
        ['column' => 'campaign_id', 'table' => 'campaigns', 'on_delete' => 'n'],
        ['column' => 'fund_id', 'table' => 'funds', 'on_delete' => 'n'],
    ]);
});
