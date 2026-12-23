<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Reading;

use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\DonorPerfect\Mapping\Record;
use Generator;

/**
 * One CSV file exported from DonorPerfect. What it holds is told from its
 * columns, never from its name: a person names a file as they like.
 *
 * A record is read by where it begins in the file, so that a file of any
 * size takes little memory.
 */
final class ExportFile
{
    public const string DONORS = 'donors';

    public const string DONOR_FIELDS = 'donor fields';

    public const string GIFTS = 'gifts';

    public const string GIFT_FIELDS = 'gift fields';

    public const string CONTACTS = 'contacts';

    public const string CODES = 'codes';

    /**
     * Columns that only another kind of file has: other addresses, links,
     * events, tributes, and flags.
     */
    private const array OTHER_KINDS = ['addressid', 'donorid2', 'linkid', 'eventid', 'tributeid', 'flagid', 'otherid', 'flag'];

    /**
     * @param  resource  $handle
     * @param  list<string>  $headers
     */
    private function __construct(
        private readonly string $path,
        private $handle,
        public readonly array $headers,
        private readonly int $firstRow,
    ) {}

    /**
     * @throws ImportSourceUnavailableException When the file cannot be opened, or has no columns.
     */
    public static function open(string $path): self
    {
        $handle = is_readable($path) ? fopen($path, 'rb') : false;

        if ($handle === false) {
            throw new ImportSourceUnavailableException('DonorOS cannot open '.basename($path).' in the folder of exported files. Let DonorOS read it, and carry on.');
        }

        // The mark some programs begin a file with is not part of its first column.
        if (fread($handle, 3) !== "\u{FEFF}") {
            rewind($handle);
        }

        $headers = self::line($handle);

        if ($headers === null) {
            throw new ImportSourceUnavailableException(basename($path).' in the folder of exported files is empty. Export it again, and carry on.');
        }

        return new self($path, $handle, $headers, (int) ftell($handle));
    }

    public function name(): string
    {
        return basename($this->path);
    }

    /**
     * What the file holds, or null when it is nothing a migration reads.
     */
    public function kind(): ?string
    {
        $columns = array_map(Record::name(...), $this->headers);
        $has = fn (string ...$names): bool => array_diff($names, $columns) === [];

        return match (true) {
            $has('giftid', 'donorid', 'amount', 'giftdate') => self::GIFTS,
            $has('contactid', 'donorid', 'contactdate') => self::CONTACTS,
            array_intersect([...self::OTHER_KINDS, 'contactid'], $columns) !== [] => null,
            $has('giftid') => self::GIFT_FIELDS,
            $has('fieldname', 'code', 'description') => self::CODES,
            $has('donorid', 'lastname') => self::DONORS,
            $has('donorid') => self::DONOR_FIELDS,
            default => null,
        };
    }

    public function hasColumn(string $column): bool
    {
        return in_array(Record::name($column), array_map(Record::name(...), $this->headers), true);
    }

    /**
     * Every record, by where it begins.
     *
     * @return Generator<int, Record>
     *
     * @throws ImportSourceUnavailableException
     */
    public function records(): Generator
    {
        fseek($this->handle, $this->firstRow);
        $offset = $this->firstRow;

        while (($values = self::line($this->handle)) !== null) {
            $next = (int) ftell($this->handle);

            if ($values !== ['']) {
                yield $offset => $this->record($values);
            }

            // The caller may have read a record elsewhere in the file since.
            fseek($this->handle, $next);
            $offset = $next;
        }
    }

    /**
     * The record that begins here.
     *
     * @throws ImportSourceUnavailableException
     */
    public function at(int $offset): Record
    {
        fseek($this->handle, $offset);

        return $this->record(self::line($this->handle) ?? []);
    }

    /**
     * @param  list<string>  $values
     */
    private function record(array $values): Record
    {
        if (count($values) > count($this->headers)) {
            throw new ImportSourceUnavailableException($this->name().' has a line with more values than the file has columns, so DonorOS cannot tell which value is which. Export it again as Excel (CSV), and carry on.');
        }

        $record = [];

        foreach ($this->headers as $index => $header) {
            // The first of two columns with one name keeps its value.
            if (($record[$header] ?? '') === '') {
                $record[$header] = $values[$index] ?? '';
            }
        }

        return new Record($record);
    }

    /**
     * @param  resource  $handle
     * @return list<string>|null
     */
    private static function line($handle): ?array
    {
        $values = fgetcsv($handle, escape: '');

        if ($values === false) {
            return null;
        }

        return array_map(function (?string $value): string {
            $value = (string) $value;

            return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }, $values);
    }
}
