<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Data;

use DonorOS\AuthorizeNet\Enums\Environment;
use SensitiveParameter;

/**
 * What connects DonorOS to an Authorize.net account, as it was read from
 * the environment. None of it is stored or shown.
 */
final readonly class Credentials
{
    public function __construct(
        public string $loginId,
        #[SensitiveParameter] public string $transactionKey,
        #[SensitiveParameter] public string $signatureKey,
        public ?Environment $environment,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config  The extension's configuration.
     */
    public static function fromConfig(array $config): self
    {
        $text = fn (string $key): string => is_string($config[$key] ?? null) ? trim($config[$key]) : '';

        return new self(
            loginId: $text('login_id'),
            transactionKey: $text('transaction_key'),
            signatureKey: $text('signature_key'),
            environment: Environment::tryFrom(mb_strtolower($text('environment'))),
        );
    }

    /**
     * Whether the API can be asked at all.
     */
    public function canCallApi(): bool
    {
        return $this->loginId !== '' && $this->transactionKey !== '' && $this->environment !== null;
    }

    public function canVerifyWebhooks(): bool
    {
        return $this->signatureKey !== '';
    }
}
