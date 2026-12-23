<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use DonorOS\NeonCrm\Mapping\Record;
use DonorOS\NeonCrm\Mapping\SoftCredit;
use Illuminate\Contracts\Cache\Repository;

/**
 * The soft credits on each donation.
 *
 * Neon CRM keeps soft credits in a list of their own, so they are read
 * before the donations, a page at a time, and kept in the cache under a key
 * the run's cursor holds. Only identifiers and amounts are kept.
 */
final class SoftCreditDirectory
{
    private const string PREFIX = 'donoros-neon-crm:soft-credits:';

    /**
     * How long the directory is kept, in seconds. A run that stops for longer
     * reads it again.
     */
    private const int KEPT_FOR = 7 * 24 * 60 * 60;

    /**
     * How many parts the credits are kept in, so that a page of donations
     * need not read them all at once.
     */
    private const int PARTS = 64;

    /**
     * The parts read in this request, by their directory and number.
     *
     * @var array<string, array<int, array<mixed>>>
     */
    private array $parts = [];

    public function __construct(private readonly Repository $cache) {}

    /**
     * Keep a page of soft credits as Neon CRM gave it.
     *
     * @param  list<Record>  $credits
     */
    public function add(string $token, int $page, array $credits): void
    {
        $this->cache->put($this->key($token, "page:{$page}"), array_map(fn (Record $credit): array => [
            $credit->id('id'),
            $credit->id('donationId'),
            $credit->id('recipientAccountId'),
            $credit->text('amount'),
        ], $credits), self::KEPT_FOR);
    }

    /**
     * Put the pages together by donation, each credit once.
     *
     * @return int How many soft credits there are, on donations and on anything else.
     *
     * @throws DirectoryLost
     */
    public function finish(string $token, int $pages): int
    {
        $seen = [];
        $parts = array_fill(0, self::PARTS, []);

        for ($page = 0; $page < $pages; $page++) {
            foreach ($this->read($token, "page:{$page}") as $credit) {
                [$id, $donation, $recipient, $amount] = is_array($credit) ? array_pad(array_map(fn (mixed $value): string => is_string($value) ? $value : '', array_values($credit)), 4, '') : ['', '', '', ''];

                if ($id === '' || isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;

                if ($donation !== '' && $recipient !== '') {
                    $parts[(int) $donation % self::PARTS][$donation][] = [$recipient, $amount];
                }
            }
        }

        foreach ($parts as $number => $part) {
            $this->cache->put($this->key($token, "part:{$number}"), $part, self::KEPT_FOR);
        }

        for ($page = 0; $page < $pages; $page++) {
            $this->cache->forget($this->key($token, "page:{$page}"));
        }

        return count($seen);
    }

    /**
     * The soft credits on a donation, or on a payment toward a pledge.
     *
     * @return list<SoftCredit>
     *
     * @throws DirectoryLost
     */
    public function on(string $token, string $donationId): array
    {
        $number = (int) $donationId % self::PARTS;
        $credits = ($this->parts[$token][$number] ??= $this->read($token, "part:{$number}"))[$donationId] ?? [];
        $found = [];

        foreach (is_array($credits) ? $credits : [] as $credit) {
            if (is_array($credit) && is_string($credit[0] ?? null) && is_string($credit[1] ?? null)) {
                $found[] = new SoftCredit($credit[0], $credit[1]);
            }
        }

        return $found;
    }

    public function forget(string $token): void
    {
        for ($number = 0; $number < self::PARTS; $number++) {
            $this->cache->forget($this->key($token, "part:{$number}"));
        }

        unset($this->parts[$token]);
    }

    /**
     * @return array<mixed>
     *
     * @throws DirectoryLost
     */
    private function read(string $token, string $what): array
    {
        $kept = $this->cache->get($this->key($token, $what));

        return is_array($kept) ? $kept : throw new DirectoryLost("The soft credits kept as [{$what}] are no longer there.");
    }

    private function key(string $token, string $what): string
    {
        return self::PREFIX.$token.':'.$what;
    }
}
