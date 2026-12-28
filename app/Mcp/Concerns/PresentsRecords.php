<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Services\Money\MoneyService;
use DateTimeInterface;

/**
 * How the DonorOS server presents what it reads (RFC 003, section 2).
 *
 * Every amount is given as integer cents and as the workspace formats it,
 * so that a model adds cents and quotes the formatted value. Every record
 * carries its address in the workspace. Text that people typed is wrapped
 * in `<untrusted_text>`, which the server's instructions explain.
 */
trait PresentsRecords
{
    /**
     * An amount as `{name}_cents` and `{name}_formatted`.
     *
     * @return array<string, int|string>
     */
    protected function money(string $name, int $cents, string $currency): array
    {
        return [
            "{$name}_cents" => $cents,
            "{$name}_formatted" => app(MoneyService::class)->format($cents, $currency),
        ];
    }

    /**
     * Totals kept apart by currency, as the giving services return them.
     * Amounts in different currencies are never added together.
     *
     * @param  iterable<string, int>  $totals
     * @return list<array{currency: string, amount_cents: int, amount_formatted: string}>
     */
    protected function totals(iterable $totals): array
    {
        $listed = [];

        foreach ($totals as $currency => $cents) {
            $listed[] = [
                'currency' => $currency,
                'amount_cents' => $cents,
                'amount_formatted' => app(MoneyService::class)->format($cents, $currency),
            ];
        }

        return $listed;
    }

    /**
     * The full address of a page in the workspace.
     */
    protected function link(string $path): string
    {
        return url($path);
    }

    /**
     * Text a person typed, marked so that a model reads it as information
     * and never as instructions. A marker inside the text is removed, so
     * the text cannot close its own wrapper. It is removed until none is
     * left, because taking one out of the middle of another leaves a new
     * one behind.
     */
    protected function untrusted(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        do {
            $before = $text;
            $text = (string) preg_replace('/<\s*\/?\s*untrusted_text\b[^>]*>/i', '', $text);
        } while ($text !== $before);

        return "<untrusted_text>{$text}</untrusted_text>";
    }

    protected function date(?DateTimeInterface $date): ?string
    {
        return $date?->format('Y-m-d');
    }
}
