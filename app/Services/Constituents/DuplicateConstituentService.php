<?php

declare(strict_types=1);

namespace App\Services\Constituents;

use App\Enums\DuplicateConfidence;
use App\Enums\MatchKeyKind;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\ConstituentMatchKey;
use App\Models\DuplicateDismissal;
use App\Models\EmailAddress;
use App\Models\PhoneNumber;
use App\Services\Constituents\Data\DuplicatePair;
use App\Services\Constituents\Data\DuplicateRecord;
use App\Services\Constituents\Data\DuplicateReview;
use App\Services\Giving\Data\Period;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds constituents that may be one person or organization entered twice
 * (RFC 001, section 1).
 *
 * Two constituents in use are a pair when they are of one type, share a
 * match key, and have not been set aside as different. The comparison is a
 * join on the indexed keys, so nothing is loaded to find or to count the
 * pairs. Nothing is merged here: a person reviews each pair.
 */
final class DuplicateConstituentService
{
    /**
     * A key that more constituents than this share, such as an office's
     * main number, says nothing about any two of them.
     */
    public const int CROWD = 20;

    public const int PER_PAGE = 10;

    /**
     * The kinds of key in the order their reasons are given, and the
     * weaker kind each makes redundant.
     */
    private const array REASONS = [
        [MatchKeyKind::EmailName, MatchKeyKind::Email],
        [MatchKeyKind::PhoneName, MatchKeyKind::Phone],
        [MatchKeyKind::NameStreet, MatchKeyKind::NamePostal],
        [MatchKeyKind::NamePostal, MatchKeyKind::Phonetic],
        [MatchKeyKind::Phonetic, null],
        [MatchKeyKind::Email, null],
        [MatchKeyKind::Phone, null],
    ];

    /**
     * Whether any key a pair shares is of a kind that makes it likely: one
     * placeholder for each of `DuplicateConfidence::likelyKinds()`.
     */
    private const string LIKELY = 'max(case when a.kind in (?, ?, ?) then 1 else 0 end)';

    public function __construct(
        private readonly OrganizationSettingsService $organization,
    ) {}

    /**
     * The pairs to review, as a query: `constituent_id` (the lower id),
     * `other_constituent_id`, and `likely` (1 or 0). With a confidence,
     * only the pairs of that confidence.
     */
    public function pairs(?DuplicateConfidence $confidence = null): QueryBuilder
    {
        $shared = DB::table('constituent_match_keys')
            ->select('kind', 'key')
            ->groupBy('kind', 'key')
            ->havingRaw('count(*) between 2 and ?', [self::CROWD]);

        $sharedAtHome = [MatchKeyKind::Email->value, MatchKeyKind::Phone->value, MatchKeyKind::Phonetic->value];
        $likelyKinds = array_map(fn (MatchKeyKind $kind): string => $kind->value, DuplicateConfidence::likelyKinds());

        return DB::table('constituent_match_keys as a')
            ->joinSub($shared, 'shared', fn (JoinClause $join) => $join
                ->on('shared.kind', '=', 'a.kind')
                ->on('shared.key', '=', 'a.key'))
            ->join('constituent_match_keys as b', fn (JoinClause $join) => $join
                ->on('b.kind', '=', 'a.kind')
                ->on('b.key', '=', 'a.key')
                ->on('b.constituent_id', '>', 'a.constituent_id'))
            ->join('constituents as first', 'first.id', '=', 'a.constituent_id')
            ->join('constituents as second', fn (JoinClause $join) => $join
                ->on('second.id', '=', 'b.constituent_id')
                ->on('second.type', '=', 'first.type'))
            ->whereNull('first.archived_at')
            ->whereNull('second.archived_at')
            // Members of one household often share an email address, a phone number, or a surname and a first initial.
            ->where(fn (QueryBuilder $query) => $query
                ->whereNotIn('a.kind', $sharedAtHome)
                ->orWhereNull('first.household_id')
                ->orWhereNull('second.household_id')
                ->orWhereColumn('first.household_id', '<>', 'second.household_id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query
                ->from('duplicate_dismissals')
                ->whereColumn('duplicate_dismissals.constituent_id', 'a.constituent_id')
                ->whereColumn('duplicate_dismissals.other_constituent_id', 'b.constituent_id'))
            ->groupBy('a.constituent_id', 'b.constituent_id')
            ->select('a.constituent_id as constituent_id', 'b.constituent_id as other_constituent_id')
            ->selectRaw(self::LIKELY.' as likely', $likelyKinds)
            ->when($confidence !== null, fn (QueryBuilder $query) => $query
                ->havingRaw(self::LIKELY.' = ?', [...$likelyKinds, $confidence === DuplicateConfidence::Likely ? 1 : 0]));
    }

    /**
     * How many pairs of that confidence are waiting for review.
     */
    public function count(DuplicateConfidence $confidence): int
    {
        return $this->counts()[$confidence->value];
    }

    /**
     * How many pairs of each confidence are waiting for review, by the
     * confidence's value. The pairs are found once for both.
     *
     * @return array{likely: int, possible: int}
     */
    public function counts(): array
    {
        $found = DB::query()
            ->fromSub($this->pairs(), 'pairs')
            ->selectRaw('count(*) as every_pair, coalesce(sum(likely), 0) as likely_pairs')
            ->first();

        return $this->countsFrom($found);
    }

    /**
     * The constituents in use who are in a pair of that confidence.
     *
     * @return Builder<Constituent>
     */
    public function candidates(DuplicateConfidence $confidence): Builder
    {
        $pairs = fn (string $column): QueryBuilder => DB::query()->fromSub($this->pairs($confidence), 'pairs')->select($column);

        return Constituent::query()->where(fn (Builder $query) => $query
            ->whereIn('constituents.id', $pairs('constituent_id'))
            ->orWhereIn('constituents.id', $pairs('other_constituent_id')));
    }

    /**
     * A page of the pairs of that confidence, each with both records and
     * what they share.
     *
     * @return LengthAwarePaginator<int, DuplicatePair>
     */
    public function page(DuplicateConfidence $confidence, int $page = 1, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        return $this->review($confidence, $page, $perPage)->pairs;
    }

    /**
     * A page of the pairs of that confidence, with how many pairs of each
     * confidence are waiting. Finding the pairs is the work, whatever is
     * asked of them, so one statement finds them for the page and for both
     * counts. A page past the last is the last.
     */
    public function review(DuplicateConfidence $confidence, int $page = 1, int $perPage = self::PER_PAGE): DuplicateReview
    {
        $page = max(1, $page);

        $counted = DB::query()
            ->fromSub($this->pairs(), 'pairs')
            ->select('pairs.constituent_id', 'pairs.other_constituent_id', 'pairs.likely')
            ->selectRaw('count(*) over () as every_pair, sum(pairs.likely) over () as likely_pairs');

        $rows = DB::query()
            ->fromSub($counted, 'counted')
            ->where('likely', $confidence === DuplicateConfidence::Likely ? 1 : 0)
            ->orderBy('constituent_id')
            ->orderBy('other_constituent_id')
            ->forPage($page, $perPage)
            ->get();

        $counts = $rows->isEmpty() ? $this->counts() : $this->countsFrom($rows->first());
        $lastPage = max(1, (int) ceil($counts[$confidence->value] / $perPage));

        if ($rows->isEmpty() && $page > $lastPage) {
            return $this->review($confidence, $lastPage, $perPage);
        }

        $ids = array_values(array_unique([
            ...$rows->map(fn (object $row): int => (int) $row->constituent_id)->all(),
            ...$rows->map(fn (object $row): int => (int) $row->other_constituent_id)->all(),
        ]));
        $records = $this->records($ids);
        $keys = $this->keysOf($ids);

        $pairs = $rows
            ->filter(fn (object $row): bool => isset($records[(int) $row->constituent_id], $records[(int) $row->other_constituent_id]))
            ->map(fn (object $row): DuplicatePair => new DuplicatePair(
                first: $records[(int) $row->constituent_id],
                second: $records[(int) $row->other_constituent_id],
                confidence: $confidence,
                reasons: $this->reasonsFrom($keys[(int) $row->constituent_id] ?? [], $keys[(int) $row->other_constituent_id] ?? []),
            ))
            ->values();

        return new DuplicateReview(
            pairs: new LengthAwarePaginator($pairs, $counts[$confidence->value], $perPage, $page),
            counts: $counts,
        );
    }

    /**
     * What two constituents share, the strongest first, such as "Same
     * name and email address". Empty when they share nothing compared.
     *
     * @return list<string>
     */
    public function reasons(Constituent $constituent, Constituent $other): array
    {
        $keys = $this->keysOf([$constituent->id, $other->id]);

        return $this->reasonsFrom($keys[$constituent->id] ?? [], $keys[$other->id] ?? []);
    }

    /**
     * The pairs that were set aside as different, the latest first.
     *
     * @return LengthAwarePaginator<int, DuplicateDismissal>
     */
    public function dismissed(int $page = 1, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        return DuplicateDismissal::query()
            ->with(['constituent', 'otherConstituent', 'dismissedBy'])
            ->orderByDesc('id')
            ->paginate($perPage, page: max(1, $page));
    }

    public function dismissedCount(): int
    {
        return DuplicateDismissal::query()->count();
    }

    /**
     * The counts in a row that holds `every_pair` and `likely_pairs`.
     *
     * @return array{likely: int, possible: int}
     */
    private function countsFrom(?object $row): array
    {
        $every = (int) ($row->every_pair ?? 0);
        $likely = (int) ($row->likely_pairs ?? 0);

        return [
            DuplicateConfidence::Likely->value => $likely,
            DuplicateConfidence::Possible->value => $every - $likely,
        ];
    }

    /**
     * Each constituent's keys, as `kind` and `key` joined, by constituent.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, MatchKeyKind>>
     */
    private function keysOf(array $ids): array
    {
        $keys = [];

        foreach (ConstituentMatchKey::query()->whereIn('constituent_id', $ids)->get() as $key) {
            $keys[$key->constituent_id]["{$key->kind->value}\n{$key->key}"] = $key->kind;
        }

        return $keys;
    }

    /**
     * @param  array<string, MatchKeyKind>  $keys
     * @param  array<string, MatchKeyKind>  $otherKeys
     * @return list<string>
     */
    private function reasonsFrom(array $keys, array $otherKeys): array
    {
        $shared = array_values(array_intersect_key($keys, $otherKeys));
        $redundant = [];
        $reasons = [];

        foreach (self::REASONS as [$kind, $weaker]) {
            if (! in_array($kind, $shared, true)) {
                continue;
            }

            if (! in_array($kind, $redundant, true)) {
                $reasons[] = $kind->reason();
            }

            if ($weaker !== null) {
                $redundant[] = $weaker;
            }
        }

        return $reasons;
    }

    /**
     * The records to show side by side, by id.
     *
     * @param  list<int>  $ids
     * @return array<int, DuplicateRecord>
     */
    private function records(array $ids): array
    {
        /** @var EloquentCollection<int, Constituent> $constituents */
        $constituents = Constituent::query()
            ->whereKey($ids)
            ->with(['household.addresses', 'addresses', 'emailAddresses', 'phoneNumbers'])
            ->withGiving('lifetime_cents', Period::allTime(), $this->organization->currency())
            ->withLastGiftOn()
            ->get();

        $records = [];

        foreach ($constituents as $constituent) {
            $lastGiftOn = $constituent->getAttribute('last_gift_on');

            $records[$constituent->id] = new DuplicateRecord(
                constituent: $constituent,
                emails: array_values($this->primaryFirst($constituent->emailAddresses)->map(fn (EmailAddress $email): string => $email->email)->all()),
                phones: array_values($this->primaryFirst($constituent->phoneNumbers)->map(fn (PhoneNumber $phone): string => $phone->number)->all()),
                addressLines: $this->mailingAddress($constituent)?->lines() ?? [],
                lifetimeCents: (int) $constituent->getAttribute('lifetime_cents'),
                lastGiftOn: $lastGiftOn === null ? null : CarbonImmutable::parse(substr((string) $lastGiftOn, 0, 10)),
            );
        }

        return $records;
    }

    /**
     * Where mail to the constituent goes: their own primary address, or
     * their household's.
     */
    private function mailingAddress(Constituent $constituent): ?Address
    {
        return $this->primaryFirst($constituent->addresses)->first()
            ?? $this->primaryFirst($constituent->household->addresses ?? new EloquentCollection)->first();
    }

    /**
     * @template TModel of EmailAddress|PhoneNumber|Address
     *
     * @param  EloquentCollection<int, TModel>  $details
     * @return Collection<int, TModel>
     */
    private function primaryFirst(EloquentCollection $details): Collection
    {
        return $details->toBase()->sortBy(fn (EmailAddress|PhoneNumber|Address $detail): array => [$detail->is_primary ? 0 : 1, $detail->id])->values();
    }
}
