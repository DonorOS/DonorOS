<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions;

use App\Contracts\Extensions\PublicDemo;
use App\Enums\ConstituentType;
use App\Enums\PaymentMethod;
use App\Models\Constituent;
use App\Models\Gift;
use Carbon\CarbonImmutable;
use DonorOS\MatchingGifts\Actions\Data\MatchReceipt;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gives a public demo a few matches to look at, one at each stage: expected,
 * submitted, received, and not coming.
 *
 * They are made through the extension's own actions, from the sample
 * nonprofit's latest gifts and the organizations first on its file, so the
 * one that was received adds the employer's gift to the ledger as any other
 * would. Nothing is made anywhere but a demo, or where a match is already
 * on file, or where the sample records are too few.
 */
final class SeedDemoMatchesAction
{
    public const string CHECK_NUMBER = '20417';

    public const string NOT_COMING = 'The employer matches up to a yearly limit, which was reached.';

    public function __construct(
        private readonly PublicDemo $demo,
        private readonly ExpectMatchAction $expect,
        private readonly MarkMatchSubmittedAction $submit,
        private readonly RecordMatchReceivedAction $receive,
        private readonly CloseMatchAction $close,
    ) {}

    /**
     * @return int How many matches were added.
     */
    public function handle(): int
    {
        if (! $this->demo->isEnabled() || GiftMatch::query()->exists()) {
            return 0;
        }

        $employers = Constituent::query()
            ->active()
            ->where('type', ConstituentType::Organization)
            ->orderBy('id')
            ->limit(3)
            ->get();

        $gifts = Gift::query()
            ->standing()
            ->where('amount_cents', '>', 0)
            ->whereHas('donor', fn (Builder $donor) => $donor->where('type', ConstituentType::Individual))
            ->with('designations.fund')
            ->orderByDesc('gift_date')
            ->orderByDesc('id')
            ->limit(4)
            ->get();

        if ($employers->count() < 3 || $gifts->count() < 4) {
            return 0;
        }

        return DB::transaction(function () use ($employers, $gifts): int {
            $today = CarbonImmutable::today();

            $this->expect->handle($gifts[0], $employers[0]);

            $this->submit->handle(
                $this->expect->handle($gifts[1], $employers[1]),
                $today->min($gifts[1]->gift_date),
            );

            $received = $this->expect->handle($gifts[2], $employers[0]);
            $this->receive->handle($received, new MatchReceipt(
                amountCents: $received->amount_cents,
                receivedOn: $today,
                paymentMethod: PaymentMethod::Check,
                fund: $gifts[2]->designations->firstOrFail()->fund,
                checkNumber: self::CHECK_NUMBER,
            ));

            $this->close->handle($this->expect->handle($gifts[3], $employers[2]), self::NOT_COMING);

            return 4;
        });
    }
}
