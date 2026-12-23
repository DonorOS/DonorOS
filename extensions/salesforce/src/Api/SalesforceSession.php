<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Api;

use SensitiveParameter;

/**
 * The access token Salesforce gave DonorOS, and the address to use it at.
 *
 * It is held in memory for as long as the process runs, and nowhere else:
 * it is never stored, logged, or put in a cursor. It belongs to the
 * settings it was asked for with, so that changed settings ask for another.
 */
final class SalesforceSession
{
    private ?string $settings = null;

    private string $token = '';

    private string $url = '';

    /**
     * The token given for these settings, with its address, if there is one.
     *
     * @param  string  $settings  What tells one set of settings from another.
     * @return array{token: string, url: string}|null
     */
    public function current(string $settings): ?array
    {
        return $this->settings === $settings ? ['token' => $this->token, 'url' => $this->url] : null;
    }

    public function keep(string $settings, #[SensitiveParameter] string $token, string $url): void
    {
        $this->settings = $settings;
        $this->token = $token;
        $this->url = $url;
    }

    public function forget(): void
    {
        $this->settings = null;
        $this->token = '';
        $this->url = '';
    }
}
