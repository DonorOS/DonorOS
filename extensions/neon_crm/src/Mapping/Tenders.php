<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * How a Neon CRM payment was made, as one of DonorOS's payment methods.
 *
 * Neon CRM calls it a tender, and an organization may add tenders of its
 * own, so one is known by its name. A payment whose tender's name says
 * nothing DonorOS knows is read by the kind of details it carries, and is
 * recorded as other when it carries none.
 */
final class Tenders
{
    /**
     * What a tender's name may hold, as whole words, and the method each
     * makes it. The first that fits is taken: an e-check is no check, and a
     * gift card no card.
     */
    private const array NAMES = [
        '/\bin[ -]?kind\b/i' => 'in_kind',
        '/\b(stocks?|securities|shares)\b/i' => 'stock',
        '/\b(daf|dafpay|donor[ -]advised)\b/i' => 'daf',
        '/\b(e-?checks?|ach|acss|eft|wire|direct debit|bank transfer)\b/i' => 'ach',
        '/\bgift cards?\b/i' => 'other',
        '/\b(credit|debit|card|visa|mastercard|amex|american express|discover)\b/i' => 'card',
        '/\b(checks?|cheques?)\b/i' => 'check',
        '/^cash$/i' => 'cash',
    ];

    /**
     * The details a payment carries, and the method each makes it.
     */
    private const array DETAILS = [
        'inKind' => 'in_kind',
        'dafpay' => 'daf',
        'creditCardOnline' => 'card',
        'creditCardOffline' => 'card',
        'ach' => 'ach',
        'wire' => 'ach',
        'check' => 'check',
    ];

    /**
     * The method of each tender the organization has, by the tender's ID.
     *
     * @param  list<Record>  $tenders
     * @return array<string, string>
     */
    public static function methods(array $tenders): array
    {
        $methods = [];

        foreach ($tenders as $tender) {
            $methods[$tender->id('id')] = array_find(
                self::NAMES,
                fn (string $method, string $name): bool => preg_match($name, $tender->text('name')) === 1,
            ) ?? 'other';
        }

        unset($methods['']);

        return $methods;
    }

    /**
     * @param  array<string, string>  $methods  The method of each tender, by its ID.
     */
    public static function method(Record $payment, array $methods): string
    {
        $method = $methods[$payment->id('tenderType')] ?? 'other';

        return $method !== 'other'
            ? $method
            : (array_find(self::DETAILS, fn (string $method, string $details): bool => $payment->record($details) !== null) ?? 'other');
    }
}
