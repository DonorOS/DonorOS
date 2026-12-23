<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Testing;

use Closure;
use DonorOS\DonorPerfect\Api\DonorPerfectApi;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for DonorPerfect's API in a test. It holds the tables a test
 * gives it, and works out the answer to each SELECT statement as SQL Server
 * would: text compared without its case, an empty value matched by no
 * comparison, and at most 500 records to an answer. A statement that names a
 * column a table does not have is refused, with a status of success, as
 * DonorPerfect refuses one.
 *
 * Every statement is kept. One it cannot work out fails the test, so nothing
 * reaches the network, and nothing is sent that would change a record.
 */
final class FakeDonorPerfect
{
    /**
     * A key as DonorPerfect gives one, already encoded for an address.
     */
    public const string API_KEY = 'donoros%2Btest%2Fkey%3D%3D';

    public const string URL = 'https://www.donorperfect.net/prod/xmlrequest.asp';

    /**
     * Every statement sent so far.
     *
     * @var list<string>
     */
    public array $sent = [];

    /**
     * Called before each statement is answered: what changes in
     * DonorPerfect while it is read.
     *
     * @var (Closure(self, string): void)|null
     */
    public ?Closure $whileRead = null;

    /**
     * What the next requests answer with in place of records, in turn.
     *
     * @var list<array{status: int, headers: array<string, string>, body: string}|'offline'>
     */
    private array $failures = [];

    /**
     * @var array<string, list<array<string, string>>>
     */
    private array $tables = [];

    private bool $refusesKey = false;

    /**
     * Stand in for DonorPerfect, connected with its key.
     */
    public static function install(): self
    {
        $fake = new self;

        config([
            'donoros-donorperfect.api_key' => self::API_KEY,
            'donoros-donorperfect.api_url' => self::URL,
            'donoros-donorperfect.export_path' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request): ?PromiseInterface => $fake->answer($request));

        return $fake;
    }

    /**
     * Add records to a table. A column that a record leaves out is empty.
     *
     * @param  list<array<string, string>>  $records
     */
    public function with(string $table, array $records): self
    {
        $this->tables[$table] = [...$this->tables[$table] ?? [], ...$records];

        return $this;
    }

    /**
     * Hold only these records in a table.
     *
     * @param  list<array<string, string>>  $records
     */
    public function replace(string $table, array $records): self
    {
        $this->tables[$table] = $records;

        return $this;
    }

    /**
     * @return list<array<string, string>>
     */
    public function records(string $table): array
    {
        return $this->tables[$table] ?? [];
    }

    /**
     * Have the next requests fail, each in turn: with a status, its headers,
     * and a body, or by dropping the connection.
     *
     * @param  array<string, string>  $headers
     */
    public function failNext(int $status, array $headers = [], string $body = ''): self
    {
        $this->failures[] = ['status' => $status, 'headers' => $headers, 'body' => $body];

        return $this;
    }

    public function dropNext(): self
    {
        $this->failures[] = 'offline';

        return $this;
    }

    /**
     * Turn every request away with a status of 403, as DonorPerfect does
     * while its API is closed.
     */
    public function refuseKey(): self
    {
        $this->refusesKey = true;

        return $this;
    }

    private function answer(Request $request): ?PromiseInterface
    {
        if (! str_starts_with($request->url(), self::URL.'?')) {
            return null;
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $action = $query['action'] ?? null;

        if ($request->method() !== 'GET' || ! is_string($action) || array_keys($query) !== ['apikey', 'action']) {
            throw new LogicException('DonorPerfect takes a GET with a key and an action. Tests never call DonorPerfect, and this source only reads.');
        }

        $this->sent[] = $action;
        $failure = array_shift($this->failures);

        if ($failure === 'offline') {
            return Http::failedConnection()($request);
        }

        if ($failure !== null) {
            return Http::response($failure['body'], $failure['status'], $failure['headers']);
        }

        if ($this->refusesKey || ! str_contains($request->url(), 'apikey='.self::API_KEY.'&')) {
            return Http::response('<html><body>Forbidden</body></html>', 403);
        }

        if ($this->whileRead !== null) {
            ($this->whileRead)($this, $action);
        }

        return $this->select($action);
    }

    private function select(string $statement): PromiseInterface
    {
        $value = "(?:'(?:[^']|'')*'|\\d+)";
        $condition = "[a-z0-9_.]+ (?:=|>) {$value}|[a-z0-9_.]+ IN \\({$value}(?:, {$value})*\\)";

        $known = preg_match(
            "/^SELECT (?<distinct>DISTINCT )?(?:TOP (?<top>\\d+) )?(?<columns>[a-z0-9_.*, ]+|COUNT\\(\\*\\) AS records) FROM (?<table>[a-z]+)(?: t)?(?: LEFT JOIN (?<other>[a-z]+) u ON u\\.(?<id>[a-z_]+) = t\\.\\g{id})?(?: WHERE (?<where>(?:{$condition})(?: AND (?:{$condition}))*))?(?: ORDER BY (?<order>[a-z0-9_., ]+))?$/",
            $statement,
            $part,
            PREG_UNMATCHED_AS_NULL,
        );

        if ($known !== 1) {
            throw new LogicException("No answer was prepared for [{$statement}]. Tests never call DonorPerfect, and this source only reads.");
        }

        $top = (int) ($part['top'] ?? DonorPerfectApi::MOST);

        if ($top < 1 || $top > DonorPerfectApi::MOST) {
            throw new LogicException("DonorPerfect gives 1 to 500 records, and was asked for {$top}.");
        }

        $records = $this->joined((string) $part['table'], $part['other'], $part['id']);

        if ($part['columns'] === 'COUNT(*) AS records') {
            return $this->xml([['records' => (string) count($records)]]);
        }

        preg_match_all("/{$condition}/", (string) $part['where'], $conditions);
        $columns = $part['columns'] === '*' ? $this->columns((string) $part['table']) : explode(', ', (string) $part['columns']);
        $order = $part['order'] === null ? [] : explode(', ', $part['order']);
        $named = [...$columns, ...$order, ...array_map(fn (string $one): string => explode(' ', $one)[0], $conditions[0])];

        foreach ($named as $column) {
            if (! $this->hasColumn($column, (string) $part['table'], $part['other'])) {
                return $this->refusal("Invalid column name '{$column}'.");
            }
        }

        foreach ($conditions[0] as $one) {
            $records = array_values(array_filter($records, fn (array $record): bool => $this->meets($record, $one)));
        }

        usort($records, function (array $a, array $b) use ($order): int {
            foreach ($order as $column) {
                $placed = $this->compare($a[$this->bare($column)] ?? '', $b[$this->bare($column)] ?? '');

                if ($placed !== 0) {
                    return $placed;
                }
            }

            return 0;
        });

        $answer = array_map(function (array $record) use ($columns): array {
            $values = [];

            foreach ($columns as $column) {
                $values[$this->bare($column)] = $record[$this->bare($column)] ?? '';
            }

            return $values;
        }, $records);

        if ($part['distinct'] !== null) {
            $different = [];

            foreach ($answer as $record) {
                $different[mb_strtolower(implode("\n", $record))] ??= $record;
            }

            $answer = array_values($different);
        }

        return $this->xml(array_slice($answer, 0, $top));
    }

    /**
     * @return list<array<string, string>>
     */
    private function joined(string $table, ?string $other, ?string $id): array
    {
        $records = $this->tables[$table] ?? [];

        if ($other === null || $id === null) {
            return $records;
        }

        $beside = array_column($this->tables[$other] ?? [], null, $id);

        return array_map(fn (array $record): array => [...$beside[$record[$id]] ?? [], ...$record], $records);
    }

    /**
     * Every column some record of a table has.
     *
     * @return list<string>
     */
    private function columns(string $table): array
    {
        return array_values(array_unique(array_merge(...array_map(array_keys(...), $this->tables[$table] ?? []), ...[[]])));
    }

    private function hasColumn(string $column, string $table, ?string $other): bool
    {
        $from = str_starts_with($column, 'u.') ? (string) $other : $table;

        // A table with no record is taken to have every column.
        return ($this->tables[$from] ?? []) === [] || in_array($this->bare($column), $this->columns($from), true);
    }

    private function bare(string $column): string
    {
        return (string) preg_replace('/^[tu]\./', '', $column);
    }

    /**
     * @param  array<string, string>  $record
     */
    private function meets(array $record, string $condition): bool
    {
        [$column, $operator, $wanted] = explode(' ', $condition, 3);
        $held = $record[$this->bare($column)] ?? '';

        // An empty value is NULL, which no comparison matches.
        if ($held === '') {
            return false;
        }

        preg_match_all("/'(?:[^']|'')*'|\\d+/", $wanted, $literals);
        $values = array_map(fn (string $literal): string => str_starts_with($literal, "'") ? str_replace("''", "'", substr($literal, 1, -1)) : $literal, $literals[0]);

        return $operator === '>'
            ? $this->compare($held, $values[0]) > 0
            : array_any($values, fn (string $value): bool => $this->compare($held, $value) === 0);
    }

    private function compare(string $a, string $b): int
    {
        return ctype_digit($a) && ctype_digit($b) ? (int) $a <=> (int) $b : strcasecmp($a, $b);
    }

    /**
     * @param  list<array<string, string>>  $records
     */
    private function xml(array $records): PromiseInterface
    {
        $escaped = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1);
        $xml = '<result>';

        foreach ($records as $record) {
            $xml .= '<record>';

            foreach ($record as $name => $value) {
                $xml .= "<field name='{$name}' id='{$name}' value='{$escaped($value)}'/>";
            }

            $xml .= '</record>';
        }

        return Http::response("{$xml}</result>", 200, ['Content-Type' => 'text/xml']);
    }

    private function refusal(string $reason): PromiseInterface
    {
        $reason = htmlspecialchars($reason, ENT_QUOTES | ENT_XML1);

        return Http::response("<result><field name='success' id='success' reason='{$reason}' value='false'/><error>{$reason}</error></result>", 200, ['Content-Type' => 'text/xml']);
    }
}
