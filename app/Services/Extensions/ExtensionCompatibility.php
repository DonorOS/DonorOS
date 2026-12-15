<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use Illuminate\Contracts\Config\Repository;

/**
 * Whether an extension was built for this DonorOS (RFC 002, section 1).
 *
 * An extension may name the DonorOS it was built for in its
 * `composer.json`, under `extra.donoros.requires`. It runs on that version
 * and on every later one of the same major version, which is as far as the
 * public seams are promised to hold.
 */
final class ExtensionCompatibility
{
    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * The DonorOS this is, without the mark of a build between releases.
     */
    public function version(): string
    {
        return (string) preg_replace('/-.*$/', '', (string) $this->config->get('donoros.version'));
    }

    /**
     * Why an extension that asks for the given DonorOS is not run on this
     * one, or null when it may be.
     */
    public function refusal(?string $requires): ?string
    {
        if ($requires === null) {
            return null;
        }

        if (preg_match('/^\^?(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $requires, $asked) !== 1) {
            return "Its composer.json asks for DonorOS [{$requires}], which is not a version such as 1.2.";
        }

        [$major, $minor, $patch] = array_map(intval(...), [...explode('.', $this->version()), '0', '0']);

        $sameMajor = (int) $asked[1] === $major;
        $notNewer = [(int) ($asked[2] ?? 0), (int) ($asked[3] ?? 0)] <= [$minor, $patch];

        return $sameMajor && $notNewer
            ? null
            : 'It was built for DonorOS '.ltrim($requires, '^').", and this is DonorOS {$this->version()}.";
    }
}
