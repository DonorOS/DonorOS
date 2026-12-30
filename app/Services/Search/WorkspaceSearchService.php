<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Models\Constituent;
use App\Models\ExternalReference;
use App\Models\Gift;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The search in the top bar, for the records it finds by more than one
 * column: constituents by name or email address, and gifts by the donor's
 * name, the check number, the gateway's payment id, the number of a receipt
 * that lists the gift, or an id the gift had in another system.
 *
 * Each word of a search must name the record through one of these. The
 * records a word names are gathered first, a lookup for each place it can
 * appear, and only those are then read in order. On PostgreSQL each lookup
 * has a trigram index, and the gifts every word names are handed over as a
 * list of ids, so a search reads the gifts it found and not the ledger.
 */
final readonly class WorkspaceSearchService
{
    /**
     * A search of more words than this is looked for whole, as the panel's
     * own search does.
     */
    private const int MOST_WORDS = 50;

    public function __construct(
        private LiteralSearchService $search,
    ) {}

    /**
     * Keep the constituents that every word of the search names.
     *
     * @param  Builder<Constituent>  $constituents
     */
    public function constituents(Builder $constituents, string $search): void
    {
        foreach ($this->words($search) as $word) {
            $constituents->search($word);
        }
    }

    /**
     * Keep the gifts that every word of the search names.
     *
     * @param  Builder<Gift>  $gifts
     */
    public function gifts(Builder $gifts, string $search): void
    {
        $words = $this->words($search);

        if (! $gifts->getQuery()->getConnection() instanceof PostgresConnection) {
            foreach ($words as $word) {
                $gifts->whereIn($gifts->qualifyColumn('id'), $this->giftsNamedBy($word));
            }

            return;
        }

        if ($words === []) {
            return;
        }

        $named = new IdsOfEveryLookupExpression(
            $gifts->qualifyColumn('id'),
            array_map(fn (string $word): QueryBuilder => $this->giftsNamedBy($word)->toBase(), $words),
        );

        $gifts->whereRaw($named, $named->bindings());
    }

    /**
     * The ids of the gifts one word names.
     *
     * @return Builder<Gift>
     */
    private function giftsNamedBy(string $word): Builder
    {
        $donors = $this->search->whereContains(Constituent::query()->select('id'), 'display_name', $word);

        $gifts = Gift::query()->select('id')->whereIn('donor_id', $donors)
            ->union($this->search->whereContains(Gift::query()->select('id')->whereNotNull('check_number'), 'check_number', $word))
            ->union($this->search->whereContains(Gift::query()->select('id')->whereNotNull('processor_payment_id'), 'processor_payment_id', $word))
            ->union($this->search->whereContains(
                ExternalReference::query()->select('referenceable_id')->where('referenceable_type', (new Gift)->getMorphClass()),
                'external_id',
                $word,
            ));

        // A receipt number is a whole number, so only a word of digits is part of one.
        if (ctype_digit($word)) {
            $gifts->union(
                Receipt::query()
                    ->join('gift_receipt', 'gift_receipt.receipt_id', '=', 'receipts.id')
                    ->select('gift_receipt.gift_id')
                    ->whereRaw('cast(receipts.receipt_number as text) like ?', ['%'.$word.'%']),
            );
        }

        return $gifts;
    }

    /**
     * The words of a search, split as the panel's own search splits them:
     * at spaces, keeping a quoted phrase whole.
     *
     * @return list<string>
     */
    private function words(string $search): array
    {
        $search = mb_substr($search, 0, 1000, 'UTF-8');
        $spaced = (string) preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $search);

        $words = array_values(array_filter(
            array_map(fn (?string $word): string => trim((string) $word), str_getcsv($spaced, separator: ' ', escape: '\\')),
            fn (string $word): bool => $word !== '',
        ));

        return count($words) > self::MOST_WORDS ? [trim($search)] : $words;
    }
}
