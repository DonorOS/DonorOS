<?php

declare(strict_types=1);

namespace App\Services\Mcp\Data;

use App\Enums\McpTransport;

/**
 * The connection a request came through: the AI client as it named itself,
 * or the personal access token as its owner named it.
 *
 * A client names itself when it registers, so its name is never trusted to
 * be anything but a label. It is cut to one short line before it is shown
 * or stored.
 */
final readonly class McpConnection
{
    /**
     * The longest name kept, which is also the width of `created_via`.
     */
    public const int NAME_LENGTH = 64;

    public function __construct(
        public string $name,
        public ?string $clientId = null,
        public ?string $tokenId = null,
        public bool $personal = false,
        public bool $stdio = false,
    ) {}

    public function transport(): McpTransport
    {
        return $this->stdio ? McpTransport::Stdio : McpTransport::Http;
    }

    /**
     * A name as one line of plain text, no longer than `NAME_LENGTH`.
     */
    public static function clean(string $name): string
    {
        $line = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));

        return mb_substr($line === '' ? 'AI connection' : $line, 0, self::NAME_LENGTH);
    }
}
