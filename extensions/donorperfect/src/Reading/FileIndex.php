<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Reading;

use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\DonorPerfect\Mapping\Record;

/**
 * Where each record of the exported files is, by its ID, and what is needed
 * of the files as a whole: their codes, and which campaigns and
 * solicitations their gifts name together. It is made by going through
 * every file once, and holds a place in a file for each record rather than
 * the record.
 */
final class FileIndex
{
    /**
     * A place is the number of its file and where the record begins in it,
     * in one whole number. A file is taken to be smaller than this many
     * bytes, which is a thousand gigabytes.
     */
    private const int FILE = 1_000_000_000_000;

    /**
     * The fields whose codes a gift or donor file describes beside them.
     */
    private const array DESCRIBED = ['GL_CODE', 'CAMPAIGN', 'SOLICIT_CODE', 'GIFT_TYPE', 'NOMAIL_REASON'];

    /**
     * Files that no migration reads, by name.
     *
     * @var list<string>
     */
    public array $unread = [];

    /**
     * @var list<ExportFile>
     */
    private array $files = [];

    /**
     * Where each record is, by its ID, in order of the IDs.
     *
     * @var array<string, array<int, int>>
     */
    private array $places = [];

    /**
     * The IDs of each kind, in order.
     *
     * @var array<string, list<int>>
     */
    private array $ids = [];

    /**
     * @var array<string, int>
     */
    private array $unnumbered = [];

    /**
     * Where each soft credit is, by the gift it is linked to.
     *
     * @var array<int, list<int>>
     */
    private array $softCredits = [];

    /**
     * @var array<string, array{campaign: string, solicitation: string}>
     */
    private array $pairs = [];

    /**
     * The codes of each field, by the code.
     *
     * @var array<string, array<string, Record>>
     */
    private array $codes = [];

    private function __construct(public readonly string $stamp) {}

    /**
     * @param  list<string>  $paths
     *
     * @throws ImportSourceUnavailableException
     */
    public static function of(array $paths, string $stamp): self
    {
        $index = new self($stamp);
        $byKind = [];

        foreach ($paths as $path) {
            $file = ExportFile::open($path);
            $kind = $file->kind();

            if ($kind === null) {
                $index->unread[] = $file->name();

                continue;
            }

            $byKind[$kind][] = count($index->files);
            $index->files[] = $file;
        }

        foreach ($byKind[ExportFile::CODES] ?? [] as $number) {
            $index->takeCodes($number);
        }

        $index->take(ExportFile::DONORS, 'donor_id', $byKind[ExportFile::DONORS] ?? []);
        $index->takeFields(ExportFile::DONOR_FIELDS, 'donor_id', $byKind[ExportFile::DONOR_FIELDS] ?? []);
        $index->take(ExportFile::CONTACTS, 'contact_id', $byKind[ExportFile::CONTACTS] ?? []);
        $index->takeFields(ExportFile::GIFT_FIELDS, 'gift_id', $byKind[ExportFile::GIFT_FIELDS] ?? []);
        $index->take(ExportFile::GIFTS, 'gift_id', $byKind[ExportFile::GIFTS] ?? []);

        if (($index->places[ExportFile::DONORS] ?? []) === [] && ($index->places[ExportFile::GIFTS] ?? []) === []) {
            throw new ImportSourceUnavailableException('None of the CSV files that EXT_DONORPERFECT_EXPORT_PATH holds is a donor or gift file DonorOS can read. A donor file needs the columns DONOR_ID and LAST_NAME, and a gift file GIFT_ID, DONOR_ID, AMOUNT, and GIFT_DATE.');
        }

        foreach ($index->places as $kind => $places) {
            ksort($places);
            $index->places[$kind] = $places;
            $index->ids[$kind] = array_keys($places);
        }

        return $index;
    }

    public function count(string $kind): int
    {
        return count($this->ids[$kind] ?? []);
    }

    public function unnumbered(string $kind): int
    {
        return $this->unnumbered[$kind] ?? 0;
    }

    /**
     * @return list<Record>
     */
    public function slice(string $kind, int $from, int $limit): array
    {
        $beside = [ExportFile::DONORS => ExportFile::DONOR_FIELDS, ExportFile::GIFTS => ExportFile::GIFT_FIELDS][$kind] ?? null;
        $records = [];

        foreach (array_slice($this->ids[$kind] ?? [], $from, $limit) as $id) {
            $record = $this->at($this->places[$kind][$id]);
            $more = $beside === null ? null : ($this->places[$beside][$id] ?? null);
            $records[] = $more === null ? $record : $record->with($this->at($more));
        }

        return $records;
    }

    /**
     * @param  list<string>  $giftIds
     * @return list<Record>
     */
    public function softCredits(array $giftIds): array
    {
        $places = array_merge(...array_map(fn (string $id): array => $this->softCredits[(int) $id] ?? [], $giftIds), ...[[]]);

        return array_map($this->at(...), $places);
    }

    /**
     * @param  list<string>  $giftIds
     * @return list<Record>
     */
    public function giftsNamed(array $giftIds): array
    {
        $places = array_map(fn (string $id): ?int => $this->places[ExportFile::GIFTS][(int) $id] ?? null, array_unique($giftIds));

        return array_values(array_map($this->at(...), array_filter($places, is_int(...))));
    }

    /**
     * @return list<Record>
     */
    public function codes(string $field): array
    {
        $codes = $this->codes[$field] ?? [];
        ksort($codes, SORT_STRING);

        return array_values($codes);
    }

    /**
     * @return list<array{campaign: string, solicitation: string}>
     */
    public function pairs(): array
    {
        return array_values($this->pairs);
    }

    private function at(int $place): Record
    {
        return $this->files[intdiv($place, self::FILE)]->at($place % self::FILE);
    }

    /**
     * @param  list<int>  $numbers  The files of this kind.
     */
    private function take(string $kind, string $idColumn, array $numbers): void
    {
        $fromGifts = [];

        foreach ($numbers as $number) {
            $file = $this->files[$number];

            if ($kind === ExportFile::GIFTS && ! $file->hasColumn('record_type')) {
                throw new ImportSourceUnavailableException("{$file->name()} has no RECORD_TYPE column, and without it a pledge looks the same as a gift. Add RECORD_TYPE to the export template, export the file again, and carry on.");
            }

            $givesDonors = $kind === ExportFile::GIFTS && $file->hasColumn('last_name');

            foreach ($file->records() as $offset => $record) {
                $id = $record->id($idColumn);

                if ($id === '') {
                    $this->unnumbered[$kind] = ($this->unnumbered[$kind] ?? 0) + 1;

                    continue;
                }

                $place = $number * self::FILE + $offset;

                if (isset($this->places[$kind][(int) $id])) {
                    $other = $this->files[intdiv($this->places[$kind][(int) $id], self::FILE)];

                    throw new ImportSourceUnavailableException($other === $file
                        ? "{$file->name()} holds {$idColumn} {$id} on two lines. Export it again so that each record is on one line, and carry on."
                        : "{$other->name()} and {$file->name()} both hold {$idColumn} {$id}. Keep the newest file of each kind, or files whose dates do not overlap, and carry on.");
                }

                $this->places[$kind][(int) $id] = $place;
                $this->describe($record);

                if ($kind === ExportFile::GIFTS) {
                    $this->link($record, $place);
                }

                if ($givesDonors && $record->id('donor_id') !== '') {
                    $fromGifts[(int) $record->id('donor_id')] = $place;
                }
            }
        }

        // A donor file says more of a donor than a gift's line does, and comes first.
        $this->places[ExportFile::DONORS] = ($this->places[ExportFile::DONORS] ?? []) + $fromGifts;
    }

    /**
     * Take the files that hold an organization's own fields, which have one
     * line for each donor or gift. A file that names one twice lists
     * something else, such as the dates a pledge is due, and is not read.
     *
     * @param  list<int>  $numbers  The files of this kind.
     */
    private function takeFields(string $kind, string $idColumn, array $numbers): void
    {
        foreach ($numbers as $number) {
            $places = [];

            foreach ($this->files[$number]->records() as $offset => $record) {
                $id = $record->id($idColumn);

                if (isset($places[(int) $id])) {
                    $this->unread[] = $this->files[$number]->name();

                    continue 2;
                }

                if ($id !== '') {
                    $places[(int) $id] = $number * self::FILE + $offset;
                }
            }

            $this->places[$kind] = ($this->places[$kind] ?? []) + $places;
        }
    }

    /**
     * What a gift's line says of others: the gift it credits, and the
     * campaign and solicitation it was given to.
     */
    private function link(Record $gift, int $place): void
    {
        $type = $gift->text('record_type');

        if ($type === 'S' && $gift->id('glink') !== '') {
            $this->softCredits[(int) $gift->id('glink')][] = $place;
        }

        if ($type !== 'G') {
            return;
        }

        [$campaign, $solicitation] = [$gift->text('campaign'), $gift->text('solicit_code')];

        foreach ([[$campaign, ''], [$campaign, $solicitation]] as [$one, $other]) {
            if ($one !== '' || $other !== '') {
                $this->pairs[strtolower("{$one}\n{$other}")] ??= ['campaign' => $one, 'solicitation' => $other];
            }
        }
    }

    /**
     * Keep the codes a line describes, unless a file of codes gave them.
     */
    private function describe(Record $record): void
    {
        foreach (self::DESCRIBED as $field) {
            $code = $record->text($field);

            if ($code !== '') {
                $this->codes[$field][strtolower($code)] ??= new Record(['code' => $code, 'description' => $record->text("{$field}_DESCR")]);
            }
        }
    }

    private function takeCodes(int $number): void
    {
        foreach ($this->files[$number]->records() as $record) {
            [$field, $code] = [strtoupper($record->text('field_name')), $record->text('code')];

            if ($field !== '' && $code !== '') {
                $this->codes[$field][strtolower($code)] = $record;
            }
        }
    }
}
