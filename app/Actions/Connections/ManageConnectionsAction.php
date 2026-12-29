<?php

declare(strict_types=1);

namespace App\Actions\Connections;

use App\Enums\ConnectionRole;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use Illuminate\Support\Facades\DB;

/**
 * Adds, changes, and removes the connections between two people on file.
 *
 * A connection is stored once and read from both sides. Two people have at
 * most one of a type, whichever of them it was entered for. A couple has no
 * connection: they share a household.
 */
final class ManageConnectionsAction
{
    private const int DESCRIPTION_LIMIT = 255;

    /**
     * Connect a person to another, who is their `$role`: their parent, their
     * friend, or who introduced them.
     *
     * @throws InvariantViolationException
     */
    public function add(Constituent $person, Constituent $other, ConnectionRole $role, ?string $description = null): ConstituentConnection
    {
        return DB::transaction(function () use ($person, $other, $role, $description): ConstituentConnection {
            [$person, $other] = $this->lock($person, $other);

            return $this->save(new ConstituentConnection, $person, $other, $role, $description);
        });
    }

    /**
     * Change what a connection says, as it is seen from one of its two
     * people. Who they are stays as it is.
     *
     * @throws InvariantViolationException
     */
    public function update(ConstituentConnection $connection, Constituent $person, ConnectionRole $role, ?string $description = null): ConstituentConnection
    {
        if (! in_array($person->id, [$connection->from_constituent_id, $connection->to_constituent_id], true)) {
            throw new InvariantViolationException('This connection is between two other people.');
        }

        return DB::transaction(function () use ($connection, $person, $role, $description): ConstituentConnection {
            [$person, $other] = $this->lock($person, $connection->other($person));

            $connection = ConstituentConnection::query()->whereKey($connection->getKey())->lockForUpdate()->firstOrFail();

            return $this->save($connection, $person, $other, $role, $description);
        });
    }

    public function remove(ConstituentConnection $connection): void
    {
        DB::transaction(fn () => ConstituentConnection::query()->whereKey($connection->getKey())->delete());
    }

    /**
     * @throws InvariantViolationException
     */
    private function save(ConstituentConnection $connection, Constituent $person, Constituent $other, ConnectionRole $role, ?string $description): ConstituentConnection
    {
        $description = trim((string) $description);

        if (mb_strlen($description) > self::DESCRIPTION_LIMIT) {
            throw new InvariantViolationException('The description is longer than '.self::DESCRIPTION_LIMIT.' characters.');
        }

        $isTaken = ConstituentConnection::query()
            ->between($person->id, $other->id)
            ->where('type', $role->type())
            ->whereKeyNot($connection->getKey() ?? 0)
            ->exists();

        if ($isTaken) {
            throw new InvariantViolationException("{$person->display_name} and {$other->display_name} are already connected in this way.");
        }

        [$from, $to] = $role->otherIsFrom() ? [$other, $person] : [$person, $other];

        $connection->fill([
            'from_constituent_id' => $from->id,
            'to_constituent_id' => $to->id,
            'type' => $role->type(),
            'description' => $description === '' ? null : $description,
        ])->save();

        return $connection;
    }

    /**
     * @return array{Constituent, Constituent}
     *
     * @throws InvariantViolationException
     */
    private function lock(Constituent $person, Constituent $other): array
    {
        if ($person->is($other)) {
            throw new InvariantViolationException('A connection is between two different people.');
        }

        $locked = Constituent::query()
            ->whereKey([$person->getKey(), $other->getKey()])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $person = $locked->get($person->getKey());
        $other = $locked->get($other->getKey());

        if ($person === null || $other === null) {
            throw new InvariantViolationException('One of the two records no longer exists.');
        }

        if (! $person->isIndividual() || ! $other->isIndividual()) {
            throw new InvariantViolationException('A connection is between two people. Give a person a role at an organization instead.');
        }

        return [$person, $other];
    }
}
