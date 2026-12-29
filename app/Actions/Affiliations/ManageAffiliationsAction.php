<?php

declare(strict_types=1);

namespace App\Actions\Affiliations;

use App\Actions\Affiliations\Data\AffiliationData;
use App\Exceptions\InvariantViolationException;
use App\Models\Affiliation;
use App\Models\Constituent;
use Illuminate\Support\Facades\DB;

/**
 * Adds, changes, and removes a person's roles at organizations.
 *
 * An affiliation is current until it is given an end date, and one that
 * has ended stays as history. A person holds a role at an organization
 * once at a time, and may return to it. An organization has at most one
 * primary contact, who is current: naming another replaces them.
 */
final class ManageAffiliationsAction
{
    private const int TITLE_LIMIT = 255;

    /**
     * @throws InvariantViolationException
     */
    public function add(Constituent $person, Constituent $organization, AffiliationData $data): Affiliation
    {
        return DB::transaction(function () use ($person, $organization, $data): Affiliation {
            [$person, $organization] = $this->lock($person, $organization);

            $affiliation = new Affiliation([
                'constituent_id' => $person->id,
                'organization_id' => $organization->id,
            ]);

            return $this->save($affiliation, $person, $organization, $data);
        });
    }

    /**
     * Change what an affiliation says. Whose it is and where stay as they
     * are.
     *
     * @throws InvariantViolationException
     */
    public function update(Affiliation $affiliation, AffiliationData $data): Affiliation
    {
        return DB::transaction(function () use ($affiliation, $data): Affiliation {
            [$person, $organization] = $this->lock($affiliation->constituent, $affiliation->organization);

            $affiliation = Affiliation::query()->whereKey($affiliation->getKey())->lockForUpdate()->firstOrFail();

            return $this->save($affiliation, $person, $organization, $data);
        });
    }

    /**
     * Remove an affiliation that should never have been there. One that is
     * over is given an end date instead, and kept.
     */
    public function remove(Affiliation $affiliation): void
    {
        DB::transaction(fn () => Affiliation::query()->whereKey($affiliation->getKey())->delete());
    }

    /**
     * @throws InvariantViolationException
     */
    private function save(Affiliation $affiliation, Constituent $person, Constituent $organization, AffiliationData $data): Affiliation
    {
        $title = trim((string) $data->title);
        $isCurrent = $data->endedOn === null;

        if (mb_strlen($title) > self::TITLE_LIMIT) {
            throw new InvariantViolationException('The title is longer than '.self::TITLE_LIMIT.' characters.');
        }

        if ($data->startedOn !== null && $data->endedOn !== null && $data->endedOn->lessThan($data->startedOn)) {
            throw new InvariantViolationException('A role cannot end before it starts.');
        }

        if ($data->endedOn !== null && $data->endedOn->greaterThan(today())) {
            throw new InvariantViolationException('An end date is the last day of a role, so it cannot be in the future. Enter it once the role has ended.');
        }

        if ($data->isPrimaryContact && ! $isCurrent) {
            throw new InvariantViolationException("Someone whose role has ended cannot be the primary contact of {$organization->display_name}.");
        }

        if ($data->isPrimaryContact && $person->is_deceased) {
            throw new InvariantViolationException("{$person->display_name} has died, so they cannot be the primary contact of {$organization->display_name}.");
        }

        $others = Affiliation::query()->where('organization_id', $organization->id)->whereKeyNot($affiliation->getKey() ?? 0);

        if ($isCurrent && (clone $others)->where('constituent_id', $person->id)->where('role', $data->role)->current()->exists()) {
            throw new InvariantViolationException("{$person->display_name} already has the role {$data->role->getLabel()} at {$organization->display_name}.");
        }

        if ($data->isPrimaryContact) {
            // Set aside first, so the one-primary index never sees two at once.
            (clone $others)->where('is_primary_contact', true)->update(['is_primary_contact' => false]);
        }

        $affiliation->fill([
            'role' => $data->role,
            'title' => $title === '' ? null : $title,
            'started_on' => $data->startedOn,
            'ended_on' => $data->endedOn,
            'is_primary_contact' => $data->isPrimaryContact,
        ])->save();

        return $affiliation;
    }

    /**
     * @return array{Constituent, Constituent}
     *
     * @throws InvariantViolationException
     */
    private function lock(Constituent $person, Constituent $organization): array
    {
        $locked = Constituent::query()
            ->whereKey([$person->getKey(), $organization->getKey()])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $person = $locked->get($person->getKey());
        $organization = $locked->get($organization->getKey());

        if ($person === null || $organization === null) {
            throw new InvariantViolationException('One of the two records no longer exists.');
        }

        if (! $person->isIndividual() || ! $organization->isOrganization()) {
            throw new InvariantViolationException('A role joins a person to an organization.');
        }

        return [$person, $organization];
    }
}
