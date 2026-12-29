<?php

declare(strict_types=1);

namespace App\Services\Setup;

use Illuminate\Contracts\Config\Repository;

/**
 * The code first-run setup asks for, which shows that the person creating
 * the first admin can also reach the server. Without it, whoever found a
 * new installation's address first could make themselves its admin.
 *
 * The code is worked out from the application key, so every container
 * gives the same one and nothing is stored. It is read on the server with
 * `php artisan donoros:setup-code`, and is of no use once setup is closed.
 */
final readonly class SetupCode
{
    /**
     * Letters and digits that are not mistaken for one another when read
     * from a terminal and typed into a form.
     */
    private const string ALPHABET = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';

    private const int LENGTH = 12;

    public function __construct(
        private Repository $config,
    ) {}

    /**
     * The code in groups of four, as it is shown.
     */
    public function current(): string
    {
        return implode('-', str_split($this->plain(), 4));
    }

    /**
     * Whether what was typed is the code, whatever its case, spaces, or dashes.
     */
    public function matches(?string $given): bool
    {
        $typed = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $given)) ?? '';

        return $typed !== '' && hash_equals($this->plain(), $typed);
    }

    private function plain(): string
    {
        $bytes = hash_hmac('sha256', 'donoros:setup-code', (string) $this->config->get('app.key'), true);
        $code = '';

        for ($position = 0; $position < self::LENGTH; $position++) {
            $code .= self::ALPHABET[ord($bytes[$position]) % strlen(self::ALPHABET)];
        }

        return $code;
    }
}
