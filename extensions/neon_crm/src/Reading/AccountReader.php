<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Contracts\Imports\Data\SourcePage;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Api\Reply;
use DonorOS\NeonCrm\Mapping\AccountRows;
use DonorOS\NeonCrm\Mapping\Record;

/**
 * Reads the accounts in order of their IDs. A search finds the IDs, and
 * each account is then read on a request of its own, and each individual's
 * household on another.
 */
final readonly class AccountReader
{
    public const string NOT_FOUND = 'accounts that Neon CRM lists and its search does not find';

    public const string MERGED = 'accounts merged into another, which is brought over';

    public const string GONE = 'accounts deleted while they were read';

    public const string FURTHER_HOUSEHOLDS = 'households beyond the first that a person belongs to';

    public function __construct(
        private NeonCrmApi $api,
        private IdSearch $search,
        private AccountRows $rows,
        private Pace $pace,
    ) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public function page(?array $cursor): SourcePage
    {
        $deadline = $this->pace->deadline();
        $gathered = new Gathered;
        $found = $this->search->after(
            IdSearch::ACCOUNTS,
            $cursor === null ? $this->search->begin(IdSearch::ACCOUNTS) : IdPosition::from($cursor),
            $this->pace->pageSize,
        );
        $position = $found->position;

        if ($cursor === null) {
            $gathered->leaveOut(self::NOT_FOUND, $this->listed() - (int) $position->total);
        }

        foreach (array_chunk($found->ids, $this->pace->atOnce) as $number => $ids) {
            if ($number > 0 && Pace::isOver($deadline)) {
                return $gathered->page($position->toCursor(), $position->total);
            }

            $this->read($ids, $gathered);
            $position = $position->past($ids);
        }

        if (! $found->isLast) {
            return $gathered->page($position->toCursor(), $position->total);
        }

        $this->search->refuseGap(IdSearch::ACCOUNTS, $position);

        return $gathered->page(next: null, total: $position->total);
    }

    /**
     * How many accounts Neon CRM's own list holds, to compare the search with.
     */
    private function listed(): int
    {
        $lists = $this->api->several(array_map(
            fn (string $type): array => ['/accounts', ['userType' => $type, 'currentPage' => 0, 'pageSize' => 1]],
            ['INDIVIDUAL', 'COMPANY'],
        ));

        return array_sum(array_map(fn (Reply $reply): int => $reply->listing('accounts')->total, $lists));
    }

    /**
     * @param  list<string>  $ids
     */
    private function read(array $ids, Gathered $gathered): void
    {
        $accounts = [];
        $households = [];

        foreach ($this->api->several(array_map(fn (string $id): array => ["/accounts/{$id}", []], $ids)) as $index => $reply) {
            $id = $ids[$index];

            if ($reply->isGone()) {
                $gathered->leaveOut(self::GONE);

                continue;
            }

            $individual = $reply->record()->record('individualAccount');
            $account = $individual ?? $reply->record()->record('companyAccount') ?? throw Reply::unreadable($reply->asked);

            // Neon CRM answers for an account that was merged with the one it was merged into.
            if ($reply->isMerged() || $account->id('accountId') !== $id) {
                $gathered->leaveOut(self::MERGED);

                continue;
            }

            $accounts[] = [$account, $individual === null];

            if ($individual !== null) {
                $households[$id] = ['/households/listHouseholds', ['accountId' => $id]];
            }
        }

        $households = $this->api->several($households);

        foreach ($accounts as [$account, $isCompany]) {
            $id = $account->id('accountId');
            $ofAccount = isset($households[$id]) ? $this->householdsOf($id, $households[$id]) : [];

            $gathered->leaveOut(self::FURTHER_HOUSEHOLDS, count($ofAccount) - 1);
            $gathered->add($this->rows->map($account, $isCompany, $ofAccount[0] ?? ''));
        }
    }

    /**
     * The IDs of the households that name the account among their members.
     *
     * @return list<string>
     */
    private function householdsOf(string $accountId, Reply $reply): array
    {
        $households = $reply->isGone() ? [] : array_filter(
            $reply->records(),
            fn (Record $household): bool => $household->text('id') !== ''
                && array_any($household->records('contacts'), fn (Record $contact): bool => $contact->id('accountId') === $accountId),
        );

        return array_values(array_unique(array_map(fn (Record $household): string => $household->text('id'), $households)));
    }
}
