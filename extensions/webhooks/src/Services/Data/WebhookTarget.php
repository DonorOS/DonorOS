<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Services\Data;

/**
 * An address that passed the guard, with the IP addresses it was checked
 * against. The request is sent to those addresses and no others.
 */
final readonly class WebhookTarget
{
    /**
     * @param  list<string>  $addresses
     */
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public array $addresses,
    ) {}

    /**
     * The entry that pins the host name to the checked addresses, in the
     * form curl's `CURLOPT_RESOLVE` takes. Null when the host is itself an
     * IP address, which is never looked up.
     */
    public function pin(): ?string
    {
        if ($this->addresses === [$this->host]) {
            return null;
        }

        return $this->host.':'.$this->port.':'.implode(',', $this->addresses);
    }
}
