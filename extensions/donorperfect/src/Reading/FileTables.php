<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Reading;

use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;

/**
 * DonorPerfect's tables from the CSV files it exports, for an organization
 * whose API is closed or was never turned on.
 *
 * The folder may hold the files a person exports, or those of the full
 * export DonorPerfect prepares. Each is known by its columns. A gift file
 * made with donor columns gives the donors too, and one made with
 * descriptions gives the codes, so one good gift file is enough to begin.
 *
 * The files are read and never written. If one changes while a kind is
 * read, reading starts again.
 */
final class FileTables implements Tables
{
    /**
     * What each folder's files hold, for as long as the process runs, so
     * that a page does not go through every file again.
     *
     * @var array<string, FileIndex>
     */
    private static array $indexes = [];

    public function __construct(private readonly string $path) {}

    public function describe(): string
    {
        $index = $this->index();
        $count = fn (string $kind, string $one, string $many): string => number_format($index->count($kind)).' '.($index->count($kind) === 1 ? $one : $many);

        return 'Reading DonorPerfect\'s exported files: '.implode(', ', [
            $count(ExportFile::DONORS, 'donor', 'donors'),
            $count(ExportFile::GIFTS, 'gift line', 'gift lines'),
            $count(ExportFile::CONTACTS, 'contact', 'contacts'),
        ]).'.'.($index->unread === [] ? '' : ' Not read: '.implode(', ', $index->unread).'.');
    }

    public function codes(string $field): array
    {
        return $this->index()->codes($field);
    }

    public function pairs(): array
    {
        return $this->index()->pairs();
    }

    public function donors(?array $cursor, int $limit): Page
    {
        return $this->page(ExportFile::DONORS, $cursor, $limit);
    }

    public function gifts(?array $cursor, int $limit): Page
    {
        return $this->page(ExportFile::GIFTS, $cursor, $limit);
    }

    public function contacts(?array $cursor, int $limit): Page
    {
        return $this->page(ExportFile::CONTACTS, $cursor, $limit);
    }

    public function softCredits(array $giftIds): array
    {
        return $this->index()->softCredits($giftIds);
    }

    public function giftsNamed(array $giftIds): array
    {
        return $this->index()->giftsNamed($giftIds);
    }

    /**
     * @param  array<mixed>|null  $cursor
     */
    private function page(string $kind, ?array $cursor, int $limit): Page
    {
        $index = $this->index();

        if ($cursor !== null && ($cursor['files'] ?? null) !== $index->stamp) {
            throw new ImportSourceChangedException('The files exported from DonorPerfect changed while DonorOS read them.');
        }

        $from = is_int($cursor['from'] ?? null) ? $cursor['from'] : 0;
        $records = $index->slice($kind, $from, max(1, $limit));
        $reached = $from + count($records);

        return new Page(
            $records,
            $reached < $index->count($kind) ? ['from' => $reached, 'files' => $index->stamp] : null,
            $cursor === null ? $index->count($kind) : null,
            $cursor === null ? $index->unnumbered($kind) : 0,
        );
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function index(): FileIndex
    {
        $files = is_dir($this->path) && is_readable($this->path) ? glob(rtrim($this->path, '/').'/*.[cC][sS][vV]') : false;

        if ($files === false) {
            throw new ImportSourceUnavailableException('DonorOS cannot read the folder that EXT_DONORPERFECT_EXPORT_PATH names. Check that it is there, and that both the application and its queue worker can read it.');
        }

        if ($files === []) {
            throw new ImportSourceUnavailableException('The folder that EXT_DONORPERFECT_EXPORT_PATH names holds no CSV file. Put the files exported from DonorPerfect in it, and carry on.');
        }

        clearstatcache();
        $stamp = hash('sha256', implode("\n", array_map(fn (string $file): string => basename($file).' '.filesize($file).' '.filemtime($file), $files)));
        $kept = self::$indexes[$this->path] ?? null;

        if ($kept?->stamp === $stamp) {
            return $kept;
        }

        return self::$indexes[$this->path] = FileIndex::of($files, $stamp);
    }
}
