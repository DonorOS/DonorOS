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

    /**
     * The names a public demo keeps as they were given: those of the AI apps
     * a visitor is likely to connect. The demo's accounts are shared, so any
     * other name a stranger gave is replaced before anyone else can see it.
     */
    public const array DEMO_NAMES = ['Claude', 'Claude Code', 'ChatGPT', 'Grok Build', 'Cursor', 'Visual Studio Code', 'MCP Inspector'];

    /**
     * What the workspace's own assistant is called in the activity log, and
     * beside a note or a batch it drafted.
     */
    public const string ASSISTANT = 'DonorOS Assistant';

    public function __construct(
        public string $name,
        public ?string $clientId = null,
        public ?string $tokenId = null,
        public bool $personal = false,
        public bool $stdio = false,
        public bool $assistant = false,
    ) {}

    /**
     * The connection the workspace's own assistant works through. It has no
     * client and no token: the person is signed in.
     */
    public static function assistant(): self
    {
        return new self(self::ASSISTANT, assistant: true);
    }

    public function transport(): McpTransport
    {
        return match (true) {
            $this->assistant => McpTransport::App,
            $this->stdio => McpTransport::Stdio,
            default => McpTransport::Http,
        };
    }

    /**
     * A name as one line of plain text, no longer than `NAME_LENGTH`.
     */
    public static function clean(string $name): string
    {
        $line = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));

        return mb_substr($line === '' ? 'AI connection' : $line, 0, self::NAME_LENGTH);
    }

    /**
     * A name as a public demo shows it: one of `DEMO_NAMES`, or `$otherwise`.
     */
    public static function forDemo(string $name, string $otherwise): string
    {
        $line = self::clean($name);

        foreach (self::DEMO_NAMES as $known) {
            if (strcasecmp($line, $known) === 0) {
                return $known;
            }
        }

        return $otherwise;
    }
}
