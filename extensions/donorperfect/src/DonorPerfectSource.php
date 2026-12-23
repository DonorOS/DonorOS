<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Imports\ProvidesHeaderPresets;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\DonorPerfect\Mapping\CampaignRows;
use DonorOS\DonorPerfect\Mapping\DonorRows;
use DonorOS\DonorPerfect\Mapping\FundRows;
use DonorOS\DonorPerfect\Mapping\GiftRows;
use DonorOS\DonorPerfect\Mapping\Mapped;
use DonorOS\DonorPerfect\Mapping\NoteRows;
use DonorOS\DonorPerfect\Mapping\Record;
use DonorOS\DonorPerfect\Reading\Page;
use DonorOS\DonorPerfect\Reading\Tables;
use Throwable;

/**
 * DonorPerfect, as a source DonorOS migrates from. It reads, and changes
 * nothing in DonorPerfect.
 *
 * General Ledger codes become funds, campaigns and solicitations campaigns,
 * donors constituents and households, gifts gifts, and contacts and
 * narratives notes. They are read over DonorPerfect's API, or from the
 * files it exports, as `Tables` finds them.
 */
final readonly class DonorPerfectSource implements ImportSource, ProvidesHeaderPresets
{
    public const string KEY = 'donorperfect';

    public const string UNNUMBERED = 'lines of a file with no ID';

    /**
     * @param  Tables|null  $tables  Null when neither the API nor a folder of files is set.
     */
    public function __construct(
        private ?Tables $tables,
        private FundRows $funds,
        private CampaignRows $campaigns,
        private DonorRows $donors,
        private GiftRows $gifts,
        private NoteRows $notes,
        private int $pageSize = 250,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'DonorPerfect';
    }

    public function recordTypes(): array
    {
        return [ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes];
    }

    public function fields(ImportType $type): array
    {
        return match ($type) {
            ImportType::Funds => FundRows::FIELDS,
            ImportType::Campaigns => CampaignRows::FIELDS,
            ImportType::Constituents => DonorRows::FIELDS,
            ImportType::Gifts => GiftRows::FIELDS,
            ImportType::Notes => NoteRows::FIELDS,
        };
    }

    public function isConnected(): bool
    {
        return $this->tables !== null;
    }

    public function testConnection(): ConnectionCheck
    {
        try {
            return new ConnectionCheck(true, $this->tables()->describe());
        } catch (ImportSourceUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        } catch (Throwable) {
            return new ConnectionCheck(false, 'DonorPerfect answered in a way DonorOS did not expect. Check EXT_DONORPERFECT_API_URL.');
        }
    }

    public function connectionSettings(): ConnectionSettings
    {
        // Either one connects it. Settings shows this as it is written.
        return new ConnectionSettings(['EXT_DONORPERFECT_API_KEY or EXT_DONORPERFECT_EXPORT_PATH']);
    }

    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        return match ($type) {
            // Codes number in the hundreds, and a name is known to be shared only once all are read.
            ImportType::Funds => $this->funds->page($this->tables()->codes('GL_CODE')),
            ImportType::Campaigns => $this->campaigns->page($this->tables()->codes('CAMPAIGN'), $this->tables()->codes('SOLICIT_CODE'), $this->tables()->pairs()),
            ImportType::Constituents => $this->donorsPage($cursor),
            ImportType::Gifts => $this->giftsPage($cursor),
            ImportType::Notes => $this->notesPage($cursor ?? []),
        };
    }

    /**
     * The columns of the files DonorPerfect exports, for one uploaded by
     * hand under Settings, Imports.
     */
    public function headerPresets(ImportType $type): array
    {
        return match ($type) {
            ImportType::Funds, ImportType::Campaigns => ['legacy_id' => ['CODE'], 'name' => ['DESCRIPTION'], 'archived' => ['INACTIVE']],
            ImportType::Constituents => [
                'legacy_id' => ['DONOR_ID'], 'prefix' => ['TITLE'], 'do_not_email' => ['NO_EMAIL'], 'do_not_mail' => ['NOMAIL'], 'do_not_call' => ['NOCALL'],
                'phone' => ['HOME_PHONE'], 'other_phones' => ['MOBILE_PHONE'],
            ],
            ImportType::Gifts => [
                'legacy_gift_id' => ['GIFT_ID'], 'constituent_legacy_id' => ['DONOR_ID'], 'payment_method' => ['GIFT_TYPE'], 'fund' => ['GL_CODE_DESCR', 'GL_CODE'],
                'campaign' => ['SOLICIT_CODE_DESCR', 'SOLICIT_CODE'], 'check_number' => ['REFERENCE'], 'memo' => ['GIFT_NARRATIVE'], 'anonymous' => ['ANONGIFT'],
            ],
            ImportType::Notes => [
                'legacy_id' => ['CONTACT_ID'], 'constituent_legacy_id' => ['DONOR_ID'], 'occurred_on' => ['CONTACT_DATE'], 'type' => ['ACTIVITY_CODE_DESCR'], 'body' => ['COMMENT'],
            ],
        };
    }

    /**
     * @param  array<mixed>|null  $cursor
     */
    private function donorsPage(?array $cursor): SourcePage
    {
        $reasons = $this->meanings('NOMAIL_REASON', $cursor);
        $page = $this->tables()->donors($this->position($cursor), $this->pageSize);

        return $this->pageOf($page, array_map(fn (Record $donor): Mapped => $this->donors->map($donor, $reasons), $page->records), $reasons);
    }

    /**
     * Gifts, with the soft credits linked to them and the main gifts that
     * split gifts are parts of.
     *
     * @param  array<mixed>|null  $cursor
     */
    private function giftsPage(?array $cursor): SourcePage
    {
        $types = $this->meanings('GIFT_TYPE', $cursor);
        $page = $this->tables()->gifts($this->position($cursor), $this->pageSize);

        // The gifts named by the page's lines: the main gift of each part, and the gift of each soft credit.
        $names = array_filter(array_map(fn (Record $line): string => $line->text('record_type') === 'S' ? $line->id('glink') : (GiftRows::mainGiftOf($line) ?? ''), $page->records));
        $credited = array_filter(array_map(fn (Record $line): string => in_array($line->text('record_type'), ['G', 'M'], true) ? $line->id('gift_id') : '', $page->records));
        $mainGifts = array_filter(array_map(fn (Record $line): string => GiftRows::mainGiftOf($line) ?? '', $page->records));

        $named = [];

        foreach ($names === [] ? [] : $this->tables()->giftsNamed(array_values(array_unique($names))) as $gift) {
            $named[$gift->id('gift_id')] = $gift;
        }

        $firstIds = $this->firstIds([...$page->records, ...array_values($named)]);
        $softCredits = [];

        foreach ($credited === [] ? [] : $this->tables()->softCredits(array_values(array_unique([...$credited, ...$mainGifts]))) as $credit) {
            $softCredits[$credit->id('glink')][] = $credit;
        }

        return $this->pageOf($page, array_map(fn (Record $line): Mapped => $this->gifts->map($line, $softCredits, $named, $types, $firstIds), $page->records), $types);
    }

    /**
     * The ID each adjusted gift had at first, by the ID it has now. A gift
     * adjusted more than once is followed back to the first.
     *
     * @param  list<Record>  $gifts
     * @return array<string, string>
     */
    private function firstIds(array $gifts): array
    {
        // Each line by its ID, and null for one DonorPerfect no longer has.
        $lines = [];

        foreach ($gifts as $gift) {
            $lines[$gift->id('gift_id')] = $gift;
        }

        do {
            $earlier = array_unique(array_filter(array_map(fn (?Record $gift): string => $gift?->id('alink') ?? '', array_values($lines))));
            $unread = array_values(array_filter($earlier, fn (string $id): bool => ! array_key_exists($id, $lines)));
            $lines += array_fill_keys($unread, null);

            foreach ($unread === [] ? [] : $this->tables()->giftsNamed($unread) as $gift) {
                $lines[$gift->id('gift_id')] = $gift;
            }
        } while ($unread !== []);

        $firstIds = [];

        foreach ($gifts as $gift) {
            $id = $gift->id('gift_id');
            $passed = [$id];

            // A line that still stands is a gift of its own, and not what this one was before.
            while (($before = $lines[$id]?->id('alink') ?? '') !== '' && ! in_array($before, $passed, true) && ! in_array($lines[$before]?->text('record_type'), ['G', 'M'], true)) {
                $passed[] = $id = $before;
            }

            $firstIds[$gift->id('gift_id')] = $id;
        }

        return $firstIds;
    }

    /**
     * Contacts, and then the narratives on donors' records, as one run of
     * notes.
     *
     * @param  array<mixed>  $cursor
     */
    private function notesPage(array $cursor): SourcePage
    {
        $activities = $this->meanings('ACTIVITY_CODE', $cursor === [] ? null : $cursor);
        $position = $this->position($cursor);

        if (($cursor['list'] ?? 'contacts') === 'contacts') {
            $page = $this->tables()->contacts($position, $this->pageSize);
            $read = $this->pageOf($page, array_map(fn (Record $contact): Mapped => $this->notes->contact($contact, $activities), $page->records), $activities);

            // The contacts are read: the narratives follow, from the first donor.
            return new SourcePage($read->rows, ['list' => $read->next === null ? 'narratives' : 'contacts', 'position' => $page->next, 'meanings' => $activities], null, $read->leftOut);
        }

        $page = $this->tables()->donors($position, $this->pageSize);
        $rows = array_merge(...array_map(fn (Record $donor): array => $this->notes->narrative($donor)->rows, $page->records), ...[[]]);

        return new SourcePage($rows, $page->next === null ? null : ['list' => 'narratives', 'position' => $page->next, 'meanings' => $activities]);
    }

    /**
     * @param  list<Mapped>  $mapped
     * @param  array<string, string>  $meanings
     */
    private function pageOf(Page $page, array $mapped, array $meanings): SourcePage
    {
        $leftOut = $page->unnumbered === 0 ? [] : [self::UNNUMBERED => $page->unnumbered];

        foreach ($mapped as $one) {
            foreach ($one->leftOut as $what => $count) {
                $leftOut[$what] = ($leftOut[$what] ?? 0) + $count;
            }
        }

        return new SourcePage(
            array_merge(...array_map(fn (Mapped $one): array => $one->rows, $mapped), ...[[]]),
            $page->next === null ? null : ['position' => $page->next, 'meanings' => $meanings],
            $page->total,
            $leftOut,
        );
    }

    /**
     * What each code of a field means, by the code in capitals. The first
     * page reads them, and the cursor keeps them for the rest.
     *
     * @param  array<mixed>|null  $cursor
     * @return array<string, string>
     */
    private function meanings(string $field, ?array $cursor): array
    {
        $kept = $cursor['meanings'] ?? null;

        if (is_array($kept)) {
            return array_combine(array_map(strval(...), array_keys($kept)), array_map(fn (mixed $meaning): string => is_string($meaning) ? $meaning : '', $kept));
        }

        $meanings = [];

        foreach ($this->tables()->codes($field) as $code) {
            $meanings[mb_strtoupper($code->text('code'))] = $code->text('description');
        }

        return $meanings;
    }

    /**
     * @param  array<mixed>|null  $cursor
     * @return array<mixed>|null
     */
    private function position(?array $cursor): ?array
    {
        return is_array($cursor['position'] ?? null) ? $cursor['position'] : null;
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function tables(): Tables
    {
        return $this->tables ?? throw new ImportSourceUnavailableException('DonorPerfect is not connected. Set EXT_DONORPERFECT_API_KEY, or EXT_DONORPERFECT_EXPORT_PATH to read its exported files, and carry on.');
    }
}
