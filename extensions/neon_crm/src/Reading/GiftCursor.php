<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

/**
 * Where reading the gifts has got, kept in the run's cursor: the method of
 * each tender, how far the soft credits were read, and the account that is
 * read next. It holds identifiers and counts, and nothing of a donor.
 */
final readonly class GiftCursor
{
    /**
     * @param  array<string, string>  $methods  The payment method of each tender, by its ID.
     * @param  string  $token  What the soft credits are kept under.
     * @param  int  $creditPage  The next page of soft credits.
     * @param  int|null  $creditPages  How many pages there are, once one was read.
     * @param  int  $creditsExpected  The most soft credits Neon CRM has said it holds.
     * @param  int|null  $creditsHeld  How many there are, once every one was read.
     * @param  int  $creditsPlaced  How many were on a gift that was handed over.
     * @param  OpenAccount|null  $open  An account the last page ended in the middle of.
     */
    public function __construct(
        public array $methods,
        public string $token,
        public int $creditPage = 0,
        public ?int $creditPages = null,
        public int $creditsExpected = 0,
        public ?int $creditsHeld = null,
        public int $creditsPlaced = 0,
        public ?IdPosition $accounts = null,
        public ?OpenAccount $open = null,
    ) {}

    /**
     * @param  array<mixed>  $cursor
     */
    public static function from(array $cursor): self
    {
        $number = fn (string $key): ?int => is_int($cursor[$key] ?? null) ? $cursor[$key] : null;
        $methods = [];

        foreach (is_array($cursor['methods'] ?? null) ? $cursor['methods'] : [] as $tender => $method) {
            $methods[(string) $tender] = is_string($method) ? $method : 'other';
        }

        return new self(
            methods: $methods,
            token: is_string($cursor['token'] ?? null) ? $cursor['token'] : self::token(),
            creditPage: $number('credit_page') ?? 0,
            creditPages: $number('credit_pages'),
            creditsExpected: $number('credits_expected') ?? 0,
            creditsHeld: $number('credits_held'),
            creditsPlaced: $number('credits_placed') ?? 0,
            accounts: is_array($cursor['accounts'] ?? null) ? IdPosition::from($cursor['accounts']) : null,
            open: is_array($cursor['open'] ?? null) ? OpenAccount::from($cursor['open']) : null,
        );
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @return array<string, mixed>
     */
    public function toCursor(): array
    {
        return [
            'methods' => $this->methods,
            'token' => $this->token,
            'credit_page' => $this->creditPage,
            'credit_pages' => $this->creditPages,
            'credits_expected' => $this->creditsExpected,
            'credits_held' => $this->creditsHeld,
            'credits_placed' => $this->creditsPlaced,
            'accounts' => $this->accounts?->toCursor(),
            'open' => $this->open?->toCursor(),
        ];
    }

    /**
     * After some pages of soft credits.
     *
     * @param  int  $total  How many Neon CRM said it holds.
     */
    public function withCreditPages(int $read, int $pages, int $total): self
    {
        return $this->standing($this->token, $this->creditPage + $read, $pages, max($this->creditsExpected, $total), $this->creditsHeld);
    }

    public function withCreditsHeld(int $held): self
    {
        return $this->standing($this->token, $this->creditPage, $this->creditPages, $this->creditsExpected, $held);
    }

    /**
     * To read the soft credits again, and carry on with the accounts from
     * where they stood.
     */
    public function withoutCredits(): self
    {
        return $this->standing(self::token(), 0, null, 0, null);
    }

    public function withCreditsPlaced(int $more): self
    {
        return $this->reading($this->accounts, $this->open, $this->creditsPlaced + $more);
    }

    public function withOpen(?OpenAccount $open): self
    {
        return $this->reading($this->accounts, $open, $this->creditsPlaced);
    }

    public function at(IdPosition $accounts): self
    {
        return $this->reading($accounts, $this->open, $this->creditsPlaced);
    }

    /**
     * The same accounts, with the soft credits read so far.
     */
    private function standing(string $token, int $page, ?int $pages, int $expected, ?int $held): self
    {
        return new self($this->methods, $token, $page, $pages, $expected, $held, $this->creditsPlaced, $this->accounts, $this->open);
    }

    /**
     * The same soft credits, with the accounts read so far.
     */
    private function reading(?IdPosition $accounts, ?OpenAccount $open, int $placed): self
    {
        return new self($this->methods, $this->token, $this->creditPage, $this->creditPages, $this->creditsExpected, $this->creditsHeld, $placed, $accounts, $open);
    }
}
