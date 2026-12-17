<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Imports\ProvidesHeaderPresets;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Services\Imports\ImportSourceManager;
use Closure;
use Throwable;

/**
 * A system that is not part of the core: "Northwind Records", registered
 * as `northwind`. It stands for a source that an extension registers.
 *
 * It holds the records a test gives it and hands them over a few at a
 * time, with a cursor that says how many have gone. It notes every page it
 * is asked for, and fails a page when a test has told it to.
 */
final class FakeImportSource implements ImportSource, ProvidesHeaderPresets
{
    public const string KEY = 'northwind';

    /**
     * Each page that was asked for: the kind of record, and the cursor.
     *
     * @var list<array{ImportType, array<string, mixed>|null}>
     */
    public array $asked = [];

    public bool $connected = true;

    /**
     * Whether a page says how many records there are in all.
     */
    public bool $saysTotal = true;

    /**
     * What each page of a kind says it read and left out, by the kind's value.
     *
     * @var array<string, array<string, int>>
     */
    public array $leftOut = [];

    /**
     * Called as each page is asked for, before it is answered: what goes
     * on elsewhere while a source is being read.
     *
     * @var (Closure(): void)|null
     */
    public ?Closure $whileAsked = null;

    /**
     * What the next pages throw, in turn, in place of an answer.
     *
     * @var list<Throwable>
     */
    private array $failures = [];

    /**
     * @param  array<string, list<array<string, mixed>>>  $records  The records it holds, by the kind's value.
     */
    public function __construct(
        private array $records = [],
        private int $pageSize = 2,
    ) {}

    /**
     * Register a source that holds these records, and give it back.
     *
     * @param  array<string, list<array<string, mixed>>>  $records
     */
    public static function install(array $records = [], int $pageSize = 2): self
    {
        $source = new self($records, $pageSize);

        app(ImportSourceManager::class)->extend(self::KEY, fn (): ImportSource => $source);

        return $source;
    }

    /**
     * Have the next pages asked for fail, each in turn, before any answers.
     */
    public function failNext(Throwable ...$failures): self
    {
        $this->failures = [...$this->failures, ...array_values($failures)];

        return $this;
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Northwind Records';
    }

    public function recordTypes(): array
    {
        return array_values(array_filter(ImportType::cases(), fn (ImportType $type): bool => isset($this->records[$type->value])));
    }

    /**
     * Every field any of its records of the kind carries.
     */
    public function fields(ImportType $type): array
    {
        return array_values(array_unique(array_merge(...array_map(array_keys(...), $this->records[$type->value] ?? []))));
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function testConnection(): ConnectionCheck
    {
        return $this->connected
            ? new ConnectionCheck(true, 'Connected to Northwind Records.')
            : new ConnectionCheck(false, 'Northwind Records refused the key.');
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(['NORTHWIND_RECORDS_URL', 'NORTHWIND_RECORDS_KEY']);
    }

    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        $this->asked[] = [$type, $cursor];

        if ($this->whileAsked !== null) {
            ($this->whileAsked)();
        }

        $failure = array_shift($this->failures);

        if ($failure !== null) {
            throw $failure;
        }

        $records = $this->records[$type->value] ?? [];
        $offset = (int) ($cursor['offset'] ?? 0);
        $next = $offset + $this->pageSize;

        return new SourcePage(
            rows: array_slice($records, $offset, $this->pageSize),
            next: $next < count($records) ? ['offset' => $next] : null,
            total: $this->saysTotal ? count($records) : null,
            leftOut: $this->leftOut[$type->value] ?? [],
        );
    }

    /**
     * The headers of the file Northwind Records exports for each kind.
     */
    public function headerPresets(ImportType $type): array
    {
        return match ($type) {
            ImportType::Constituents => [
                'legacy_id' => ['Northwind No.'],
                'first_name' => ['Given'],
                'last_name' => ['Family'],
                'email' => ['Contact 1'],
            ],
            ImportType::Gifts => [
                'legacy_gift_id' => ['Receipt Ref'],
                'constituent_legacy_id' => ['Northwind No.'],
                'amount' => ['Value'],
                'gift_date' => ['Booked'],
            ],
            default => [],
        };
    }
}
