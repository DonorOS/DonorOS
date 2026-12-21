<?php

declare(strict_types=1);

namespace Tests\Fixtures\Demo;

use App\Services\Demo\DemoActivityLog;
use Illuminate\Support\Facades\Log;

/**
 * Sends the demo's activity log to a file in place of stderr, through the
 * channel's own handler and formatter, so that a test reads each line as
 * the demo's operator would.
 */
final class DemoActivityCapture
{
    private function __construct(
        public readonly string $path,
    ) {}

    public static function start(): self
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'demo-activity-');

        config(['logging.channels.'.DemoActivityLog::CHANNEL.'.handler_with.stream' => $path]);
        Log::forgetChannel(DemoActivityLog::CHANNEL);

        return new self($path);
    }

    public function __destruct()
    {
        @unlink($this->path);
    }

    /**
     * Everything written, as it was written.
     */
    public function raw(): string
    {
        return (string) file_get_contents($this->path);
    }

    /**
     * Each line, decoded.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(): array
    {
        $lines = array_filter(explode("\n", $this->raw()), fn (string $line): bool => $line !== '');

        return array_values(array_map(
            fn (string $line): array => (array) json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $lines,
        ));
    }

    /**
     * The lines of one event.
     *
     * @return list<array<string, mixed>>
     */
    public function events(string $event): array
    {
        return array_values(array_filter($this->lines(), fn (array $line): bool => $line['message'] === $event));
    }
}
