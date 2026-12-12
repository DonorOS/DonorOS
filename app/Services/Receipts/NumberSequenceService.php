<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use Illuminate\Support\Facades\DB;

/**
 * Issues numbers from a named sequence without gaps.
 *
 * The sequence row is locked and incremented inside the caller's transaction,
 * so a number is consumed only if the work that used it is committed.
 */
final class NumberSequenceService
{
    public const string RECEIPT = 'receipt';

    /**
     * Take the next number in the sequence.
     */
    public function next(string $name): int
    {
        return DB::transaction(function () use ($name): int {
            DB::table('number_sequences')->insertOrIgnore(['name' => $name, 'next_value' => 1]);

            $value = (int) DB::table('number_sequences')
                ->where('name', $name)
                ->lockForUpdate()
                ->value('next_value');

            DB::table('number_sequences')
                ->where('name', $name)
                ->update(['next_value' => $value + 1]);

            return $value;
        });
    }
}
