<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Contracts\Imports\Data\SourcePage;
use App\Exceptions\ImportSourceChangedException;
use Carbon\CarbonImmutable;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Api\Reply;
use DonorOS\NeonCrm\Mapping\GiftRows;
use DonorOS\NeonCrm\Mapping\Mapped;
use DonorOS\NeonCrm\Mapping\Record;
use DonorOS\NeonCrm\Mapping\Tenders;
use RuntimeException;

/**
 * Reads the gifts: the donations of each account, and the payments toward
 * its pledges.
 *
 * Neon CRM has no list of every donation, so they are read account by
 * account, in order of the accounts' IDs. Before them come the names of the
 * organization's tenders and the soft credits, which are a list of their
 * own.
 */
final readonly class GiftReader
{
    public const string PLEDGES = 'pledges, which are promises and not gifts';

    public const string SCHEDULES = 'recurring gift schedules';

    public const string MERGED = 'accounts merged into another, whose gifts are read with that one';

    public const string GONE = 'accounts whose gifts Neon CRM no longer had';

    public const string LISTED_ELSEWHERE = 'donations and pledges listed for an account that did not give them, read with the one that did';

    public const string OTHER_SOFT_CREDITS = 'soft credits on pledges, events, memberships, and gifts not brought over';

    public function __construct(
        private NeonCrmApi $api,
        private IdSearch $search,
        private SoftCreditDirectory $credits,
        private GiftRows $rows,
        private Pace $pace,
    ) {}

    /**
     * @param  array<mixed>|null  $cursor
     */
    public function page(?array $cursor): SourcePage
    {
        if ($cursor === null) {
            return $this->begin();
        }

        $state = GiftCursor::from($cursor);

        try {
            return $state->creditsHeld === null ? $this->readCredits($state) : $this->readAccounts($state);
        } catch (DirectoryLost) {
            // The cache let the soft credits go while the run waited. Nothing of this page is handed over: it is read again once they are.
            return (new Gathered)->page($state->withoutCredits()->toCursor());
        }
    }

    private function begin(): SourcePage
    {
        $gathered = new Gathered;
        $gathered->leaveOut(self::SCHEDULES, $this->api->get('/recurring', ['currentPage' => 0, 'pageSize' => 1])->listing('recurringDonations')->total);

        return $gathered->page((new GiftCursor(
            methods: Tenders::methods($this->api->get('/payments/tenders')->records()),
            token: GiftCursor::token(),
        ))->toCursor());
    }

    /**
     * Read the soft credits, by page number, as the list offers no other
     * way: each is counted once, and the count compared with Neon CRM's.
     *
     * @throws ImportSourceChangedException
     */
    private function readCredits(GiftCursor $state): SourcePage
    {
        $deadline = $this->pace->deadline();
        $pages = $state->creditPages;

        do {
            $numbers = $this->next($state->creditPage, $pages);
            $total = 0;

            foreach ($this->api->several(array_map(fn (int $page): array => ['/softCredits', ['currentPage' => $page, 'pageSize' => $this->pace->pageSize]], $numbers)) as $index => $reply) {
                $listing = $reply->listing('softCredits');
                $this->credits->add($state->token, $numbers[$index], $listing->records);
                $pages = $listing->pages;
                $total = max($total, $listing->total);
            }

            $state = $state->withCreditPages(count($numbers), (int) $pages, $total);
            $isLast = $state->creditPage >= $pages;
        } while (! $isLast && ! Pace::isOver($deadline));

        if ($isLast) {
            $held = $this->credits->finish($state->token, $state->creditPage);

            if ($held < $state->creditsExpected) {
                throw new ImportSourceChangedException(sprintf(
                    'Neon CRM said it held %s soft credits, and %s were read, so they changed in Neon CRM while they were read.',
                    number_format($state->creditsExpected),
                    number_format($held),
                ));
            }

            $state = $state->withCreditsHeld($held);
        }

        return (new Gathered)->page($state->toCursor());
    }

    /**
     * @throws DirectoryLost
     */
    private function readAccounts(GiftCursor $state): SourcePage
    {
        $deadline = $this->pace->deadline();
        $gathered = new Gathered;
        $position = $state->accounts ?? $this->search->begin(IdSearch::ACCOUNTS);

        // An account the last page ended in the middle of comes first. It has been counted among those read.
        if ($state->open !== null) {
            $state = $this->readAccount($state, $state->open, [], $deadline, $gathered);

            if ($state->open !== null) {
                return $gathered->page($state->toCursor());
            }
        }

        $found = $this->search->after(IdSearch::ACCOUNTS, $position, $this->pace->pageSize);
        $position = $found->position;

        foreach (array_chunk($found->ids, $this->pace->atOnce) as $number => $ids) {
            if ($number > 0 && Pace::isOver($deadline)) {
                return $gathered->page($state->at($position)->toCursor());
            }

            $firsts = $this->firstPages($ids);

            foreach ($ids as $id) {
                $position = $position->past([$id]);
                $state = $this->readAccount($state, OpenAccount::at($id), $firsts[$id], $deadline, $gathered);

                if ($state->open !== null) {
                    return $gathered->page($state->at($position)->toCursor());
                }
            }
        }

        if (! $found->isLast) {
            return $gathered->page($state->at($position)->toCursor());
        }

        $this->search->refuseGap(IdSearch::ACCOUNTS, $position);
        $this->credits->forget($state->token);
        $gathered->leaveOut(self::OTHER_SOFT_CREDITS, (int) $state->creditsHeld - $state->creditsPlaced);

        return $gathered->page(next: null);
    }

    /**
     * The first page of each account's pledges and donations. Most accounts
     * have no more.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, Reply>>
     */
    private function firstPages(array $ids): array
    {
        $requests = [];

        foreach ($ids as $id) {
            foreach ([OpenAccount::PLEDGES, OpenAccount::DONATIONS] as $list) {
                $requests["{$id} {$list}"] = $this->request($id, $list, 0);
            }
        }

        $firsts = [];

        foreach ($this->api->several($requests) as $key => $reply) {
            [$id, $list] = explode(' ', $key);
            $firsts[$id][$list] = $reply;
        }

        return $firsts;
    }

    /**
     * Read an account to its end, or until the page is out of time.
     *
     * @param  array<string, Reply>  $firsts  The first page of each of its lists, when it was read already.
     *
     * @throws DirectoryLost
     */
    private function readAccount(GiftCursor $state, OpenAccount $account, array $firsts, CarbonImmutable $deadline, Gathered $gathered): GiftCursor
    {
        while (true) {
            $first = $account->page === 0 ? ($firsts[$account->list] ?? null) : null;
            $numbers = $this->next($account->page, $account->pages);
            $replies = $first === null
                ? $this->api->several(array_map(fn (int $page): array => $this->request($account->id, $account->list, $page), $numbers))
                : [$first];

            foreach ($replies as $reply) {
                if ($reply->isGone() || $reply->isMerged()) {
                    $gathered->leaveOut($reply->isGone() ? self::GONE : self::MERGED);

                    return $state->withOpen(null);
                }

                $records = $account->take($reply->listing($account->list));
                $state = $account->list === OpenAccount::PLEDGES
                    ? $this->readPledges($state, $account, $records, $gathered)
                    : $this->readDonations($state, $account, $records, $gathered);
            }

            if ($account->isAtItsEnd()) {
                if ($account->list === OpenAccount::DONATIONS) {
                    $account->finish();

                    return $state->withOpen(null);
                }

                $account->turnToDonations();
            }

            // The donations of an account whose first page is here are read before the time is looked at.
            if (Pace::isOver($deadline) && ! ($account->page === 0 && isset($firsts[$account->list]))) {
                return $state->withOpen($account);
            }
        }
    }

    /**
     * The payments toward each pledge. The pledge itself is counted.
     *
     * @param  list<Record>  $pledges
     *
     * @throws DirectoryLost
     */
    private function readPledges(GiftCursor $state, OpenAccount $account, array $pledges, Gathered $gathered): GiftCursor
    {
        $pledges = $this->givenBy($account, $pledges, $gathered);
        $gathered->leaveOut(self::PLEDGES, count($pledges));

        foreach ($pledges as $pledge) {
            $account->rememberPledged($pledge->id('id'));
        }

        $replies = $this->api->several(array_map(fn (Record $pledge): array => ["/pledges/{$pledge->id('id')}/pledgePayments", []], $pledges));

        foreach ($replies as $index => $reply) {
            foreach ($reply->isGone() ? [] : $reply->records() as $payment) {
                $id = $payment->id('id');

                if ($id === '') {
                    throw new RuntimeException('Neon CRM gave a payment toward a pledge without an ID.');
                }

                if ($account->isPledged($id)) {
                    continue;
                }

                $account->rememberPledged($id);
                $credits = $this->credits->on($state->token, $id);
                $state = $this->keep($state, $this->rows->pledgePayment($pledges[$index], $payment, $account->id, $state->methods, $credits), count($credits), $gathered);
            }
        }

        return $state;
    }

    /**
     * @param  list<Record>  $donations
     *
     * @throws DirectoryLost
     */
    private function readDonations(GiftCursor $state, OpenAccount $account, array $donations, Gathered $gathered): GiftCursor
    {
        // A pledge, and a payment toward one, has been read already.
        $donations = array_values(array_filter($donations, fn (Record $donation): bool => ! $account->isPledged($donation->id('id'))));

        foreach ($this->withPayments($this->givenBy($account, $donations, $gathered)) as $donation) {
            $credits = $this->credits->on($state->token, $donation->id('id'));
            $state = $this->keep($state, $this->rows->donation($donation, $account->id, $state->methods, $credits), count($credits), $gathered);
        }

        return $state;
    }

    /**
     * The records the account gave. One that another account gave is read
     * with that account, so that it is one gift.
     *
     * @param  list<Record>  $records
     * @return list<Record>
     */
    private function givenBy(OpenAccount $account, array $records, Gathered $gathered): array
    {
        $given = array_values(array_filter($records, fn (Record $record): bool => in_array($record->text('accountId'), ['', $account->id], true)));
        $gathered->leaveOut(self::LISTED_ELSEWHERE, count($records) - count($given));

        return $given;
    }

    /**
     * The donations, each with its payments. One that the list gives without
     * any is read again on its own: only a payment says whether some of it
     * was refunded.
     *
     * @param  list<Record>  $donations
     * @return list<Record>
     */
    private function withPayments(array $donations): array
    {
        $bare = array_filter($donations, fn (Record $donation): bool => $donation->records('payments') === []);

        foreach ($this->api->several(array_map(fn (Record $donation): array => ["/donations/{$donation->id('id')}", []], $bare)) as $index => $reply) {
            if (! $reply->isGone()) {
                $donations[$index] = $reply->record();
            }
        }

        return array_values($donations);
    }

    private function keep(GiftCursor $state, Mapped $mapped, int $credits, Gathered $gathered): GiftCursor
    {
        $gathered->add($mapped);

        // What became of the soft credits of a gift that is handed over has been said with it.
        return $mapped->rows === [] ? $state : $state->withCreditsPlaced($credits);
    }

    /**
     * @return array{0: string, 1: array<string, string|int>}
     */
    private function request(string $accountId, string $list, int $page): array
    {
        return ["/accounts/{$accountId}/{$list}", ['currentPage' => $page, 'sortColumn' => 'date', 'sortDirection' => 'ASC']];
    }

    /**
     * The next pages of a list to ask for: one until it is known how many
     * there are, and then as many as are asked for at once.
     *
     * @return non-empty-list<int>
     */
    private function next(int $page, ?int $pages): array
    {
        return range($page, $pages === null ? $page : max($page, min($page + $this->pace->atOnce, $pages) - 1));
    }
}
