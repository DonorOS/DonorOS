<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Mapping\Record;
use RuntimeException;

/**
 * Finds the IDs of the accounts or the activities in Neon CRM, in order.
 *
 * Neon CRM's own lists are read by page number, where a record deleted from
 * a page already read moves the next one out of sight. Its searches can ask
 * for the records whose ID is greater than the last one read, so nothing
 * that happens to an earlier record moves a later one.
 *
 * That holds only while Neon CRM compares the IDs as numbers, which its
 * reference does not say. So the IDs must come in order, and before each
 * page and at the end Neon CRM is asked how many records it has up to the
 * last one read. More than were read means that some were passed over.
 */
final readonly class IdSearch
{
    public const string ACCOUNTS = 'accounts';

    public const string ACTIVITIES = 'activities';

    /**
     * The ID each search is read by, as its name is compared. Neon CRM
     * gives the name it goes by with its search fields.
     */
    private const array FIELDS = [self::ACCOUNTS => 'accountid', self::ACTIVITIES => 'activityid'];

    private const string AFTER = 'GREATER_THAN';

    private const string UP_TO = 'LESS_AND_EQUAL';

    public function __construct(private NeonCrmApi $api) {}

    /**
     * Where reading begins, with what Neon CRM calls the ID.
     *
     * @param  self::ACCOUNTS|self::ACTIVITIES  $what
     *
     * @throws ImportSourceUnavailableException When Neon CRM cannot be searched by it.
     */
    public function begin(string $what): IdPosition
    {
        $searched = array_find(
            $this->api->get("/{$what}/search/searchFields")->record()->records('standardFields'),
            fn (Record $field): bool => $this->isTheId($what, $field->text('fieldName'))
                && in_array(self::AFTER, $field->words('operators'), true)
                && in_array(self::UP_TO, $field->words('operators'), true),
        );

        $shown = array_find(
            $this->api->get("/{$what}/search/outputFields")->record()->words('standardFields'),
            fn (string $name): bool => $this->isTheId($what, $name),
        );

        if ($searched === null || $shown === null) {
            throw new ImportSourceUnavailableException("Neon CRM does not offer a search of its {$what} by a range of IDs, which DonorOS reads them by so that none is passed over. This extension needs a newer release to read them.");
        }

        return new IdPosition($searched->text('fieldName'), $shown);
    }

    /**
     * The next IDs after the last one read.
     *
     * @param  self::ACCOUNTS|self::ACTIVITIES  $what
     *
     * @throws ImportSourceChangedException
     */
    public function after(string $what, IdPosition $position, int $size): FoundIds
    {
        $this->refuseGap($what, $position);

        $found = $this->api->search("/{$what}/search", $this->criteria($position, self::AFTER, $size))->listing('searchResults');
        $last = $position->last;
        $ids = [];

        foreach ($found->records as $record) {
            $id = $record->id($position->shownAs);

            if ($id === '' || (int) $id <= (int) $last) {
                throw new RuntimeException("Neon CRM did not give the IDs of its {$what} in order, so DonorOS cannot tell whether one was passed over.");
            }

            $ids[] = $last = $id;
        }

        if ($ids === [] && $found->total > 0) {
            throw new RuntimeException("Neon CRM said it has more {$what}, and gave none of them.");
        }

        return new FoundIds($ids, $found->total <= count($ids), $position->outOf($found->total));
    }

    /**
     * Refuse to carry on when Neon CRM has more records up to the last one
     * read than were read.
     *
     * @param  self::ACCOUNTS|self::ACTIVITIES  $what
     *
     * @throws ImportSourceChangedException
     */
    public function refuseGap(string $what, IdPosition $position): void
    {
        if ($position->seen === 0) {
            return;
        }

        $held = $this->api->search("/{$what}/search", $this->criteria($position, self::UP_TO, 1))->listing('searchResults')->total;

        if ($held > $position->seen) {
            throw new ImportSourceChangedException(sprintf(
                'Neon CRM holds %s %s up to the last one read, and %s were read, so some were passed over.',
                number_format($held),
                $what,
                number_format($position->seen),
            ));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function criteria(IdPosition $position, string $operator, int $size): array
    {
        return [
            'searchFields' => [['field' => $position->searchedBy, 'operator' => $operator, 'value' => $position->last]],
            'outputFields' => [$position->shownAs],
            'pagination' => ['currentPage' => 0, 'pageSize' => $size, 'sortColumn' => $position->shownAs, 'sortDirection' => 'ASC'],
        ];
    }

    /**
     * @param  self::ACCOUNTS|self::ACTIVITIES  $what
     */
    private function isTheId(string $what, string $name): bool
    {
        return preg_replace('/[^a-z]/', '', strtolower($name)) === self::FIELDS[$what];
    }
}
