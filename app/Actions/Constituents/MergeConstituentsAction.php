<?php

declare(strict_types=1);

namespace App\Actions\Constituents;

use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Households\ManageHouseholdMembersAction;
use App\Enums\GiftEntryType;
use App\Enums\HouseholdRole;
use App\Enums\InteractionType;
use App\Events\ConstituentMerged;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Models\GiftTribute;
use App\Models\Interaction;
use App\Models\PhoneNumber;
use App\Models\Pledge;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Models\SoftCredit;
use App\Models\User;
use App\Services\Constituents\ConstituentNameService;
use App\Services\Constituents\MatchKeyService;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Households\HouseholdNamingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Merges a duplicate constituent into the record that is kept.
 *
 * Everything that can be edited moves to the surviving record: contact
 * points, affiliations, connections, soft credits, pledges, recurring plans,
 * receipts, interactions, tags, and external references. Posted gifts cannot be edited,
 * so each is corrected through the ledger: what remains of it is reversed and
 * a replacement is recorded for the surviving donor. Totals do not change.
 *
 * A duplicate that leaves ledger entries behind is archived. One that leaves
 * none is deleted.
 */
final class MergeConstituentsAction
{
    private const array CONSENT_FLAGS = [
        'is_deceased',
        'do_not_email',
        'do_not_mail',
        'do_not_call',
        'email_receipts_only',
        'anonymous_donor',
    ];

    private const array OPTIONAL_NAME_PARTS = ['prefix', 'middle_name', 'suffix', 'preferred_name'];

    public function __construct(
        private readonly AdjustGiftAction $adjustGift,
        private readonly ManageHouseholdMembersAction $householdMembers,
        private readonly ConstituentNameService $names,
        private readonly HouseholdNamingService $householdNaming,
        private readonly MatchKeyService $matchKeys,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(Constituent $survivor, Constituent $duplicate, ?User $mergedBy = null): Constituent
    {
        if ($survivor->is($duplicate)) {
            throw new InvariantViolationException('A constituent cannot be merged into itself.');
        }

        return DB::transaction(function () use ($survivor, $duplicate, $mergedBy): Constituent {
            $locked = Constituent::query()
                ->whereKey([$survivor->getKey(), $duplicate->getKey()])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $survivor = $locked->get($survivor->getKey()) ?? throw new InvariantViolationException('The record to keep no longer exists.');
            $duplicate = $locked->get($duplicate->getKey()) ?? throw new InvariantViolationException('The duplicate record no longer exists.');

            if ($survivor->type !== $duplicate->type) {
                throw new InvariantViolationException('An individual and an organization cannot be merged.');
            }

            $this->moveContactPoints($survivor, $duplicate);
            $this->moveAffiliations($survivor, $duplicate);
            $this->moveConnections($survivor, $duplicate);
            $this->moveSoftCredits($survivor, $duplicate);
            $this->moveGifts($survivor, $duplicate, $mergedBy);
            $this->moveRecords($survivor, $duplicate);
            $this->mergeProfile($survivor, $duplicate);
            $this->retire($survivor, $duplicate);

            // The survivor gained contact details, and a duplicate that was archived has lost its own.
            $this->matchKeys->refresh($survivor);
            $this->matchKeys->refresh($duplicate);

            $survivor->interactions()->create([
                'type' => InteractionType::Note,
                'subject' => 'Merged a duplicate record',
                'body' => "{$duplicate->display_name} (record {$duplicate->id}) was merged into this record.",
                'occurred_at' => now(),
                'created_by' => $mergedBy?->id,
            ]);

            $this->events->raise(new ConstituentMerged(
                constituentId: $survivor->id,
                mergedConstituentId: $duplicate->id,
            ));

            return $survivor->refresh();
        });
    }

    /**
     * Move email addresses, phone numbers, and the duplicate's own postal
     * addresses. A value the survivor already has is dropped, and the
     * survivor's primary choices are kept.
     */
    private function moveContactPoints(Constituent $survivor, Constituent $duplicate): void
    {
        $known = $survivor->emailAddresses()->pluck('email')->all();
        $hasPrimary = $survivor->emailAddresses()->where('is_primary', true)->exists();

        foreach (EmailAddress::query()->where('constituent_id', $duplicate->id)->orderBy('id')->get() as $email) {
            if (in_array($email->email, $known, true)) {
                $email->delete();

                continue;
            }

            $email->update(['constituent_id' => $survivor->id, 'is_primary' => $email->is_primary && ! $hasPrimary]);
            $hasPrimary = $hasPrimary || $email->is_primary;
        }

        $known = $survivor->phoneNumbers()->pluck('number')->all();
        $hasPrimary = $survivor->phoneNumbers()->where('is_primary', true)->exists();

        foreach (PhoneNumber::query()->where('constituent_id', $duplicate->id)->orderBy('id')->get() as $phone) {
            if (in_array($phone->number, $known, true)) {
                $phone->delete();

                continue;
            }

            $phone->update(['constituent_id' => $survivor->id, 'is_primary' => $phone->is_primary && ! $hasPrimary]);
            $hasPrimary = $hasPrimary || $phone->is_primary;
        }

        $hasPrimary = $survivor->addresses()->where('is_primary', true)->exists();

        foreach (Address::query()->where('constituent_id', $duplicate->id)->orderBy('id')->get() as $address) {
            $address->update(['constituent_id' => $survivor->id, 'is_primary' => $address->is_primary && ! $hasPrimary]);
            $hasPrimary = $hasPrimary || $address->is_primary;
        }
    }

    /**
     * Move the duplicate's affiliations. Where the survivor holds the same
     * role with the same constituent at the same time, one is kept: the
     * survivor's, with what it lacks filled in from the duplicate's. An
     * organization keeps one primary contact, the survivor's when both
     * records had one.
     */
    private function moveAffiliations(Constituent $survivor, Constituent $duplicate): void
    {
        [$own, $other] = $survivor->isIndividual()
            ? ['constituent_id', 'organization_id']
            : ['organization_id', 'constituent_id'];

        foreach (Affiliation::query()->where($own, $duplicate->id)->orderBy('id')->get() as $affiliation) {
            $held = Affiliation::query()
                ->where($own, $survivor->id)
                ->where($other, $affiliation->getAttribute($other))
                ->where('role', $affiliation->role)
                ->when(
                    $affiliation->isCurrent(),
                    fn (Builder $query) => $query->whereNull('ended_on'),
                    fn (Builder $query) => $query->whereDate('ended_on', (string) $affiliation->ended_on?->toDateString()),
                )
                ->first();

            $isPrimaryContact = $affiliation->is_primary_contact;
            $organizationId = $survivor->isIndividual() ? $affiliation->organization_id : $survivor->id;

            // Taken away before it is given, so the one-primary index never sees two at once.
            $held === null ? $affiliation->update([$own => $survivor->id, 'is_primary_contact' => false]) : $affiliation->delete();

            $kept = $held ?? $affiliation;
            $hasPrimaryContact = Affiliation::query()->where('organization_id', $organizationId)->where('is_primary_contact', true)->exists();

            $kept->update([
                'title' => $kept->title ?? $affiliation->title,
                'started_on' => $kept->started_on ?? $this->startThatFits($affiliation, $kept),
                'is_primary_contact' => $kept->is_primary_contact || ($isPrimaryContact && ! $hasPrimaryContact && ! $survivor->is_deceased),
            ]);
        }
    }

    /**
     * When the duplicate's affiliation began, if the one that is kept could
     * have begun then.
     */
    private function startThatFits(Affiliation $affiliation, Affiliation $kept): ?CarbonImmutable
    {
        return $affiliation->started_on !== null && $kept->ended_on !== null && $affiliation->started_on->greaterThan($kept->ended_on)
            ? null
            : $affiliation->started_on;
    }

    /**
     * Move the duplicate's connections to other people. The two records are
     * one person, so a connection between them goes. Where the survivor has
     * the same connection already, theirs is kept, with the duplicate's
     * description if it has none.
     */
    private function moveConnections(Constituent $survivor, Constituent $duplicate): void
    {
        ConstituentConnection::query()->between($survivor->id, $duplicate->id)->delete();

        foreach (ConstituentConnection::query()->involving($duplicate->id)->orderBy('id')->get() as $connection) {
            $isFrom = $connection->from_constituent_id === $duplicate->id;
            $otherId = $isFrom ? $connection->to_constituent_id : $connection->from_constituent_id;

            $held = ConstituentConnection::query()
                ->between($survivor->id, $otherId)
                ->where('type', $connection->type)
                ->first();

            if ($held === null) {
                $connection->update([$isFrom ? 'from_constituent_id' : 'to_constituent_id' => $survivor->id]);

                continue;
            }

            $held->update(['description' => $held->description ?? $connection->description]);
            $connection->delete();
        }
    }

    /**
     * Move the soft credits the duplicate holds on other donors' gifts. One
     * that would credit the survivor twice, or credit the survivor on their
     * own gift, is dropped.
     */
    private function moveSoftCredits(Constituent $survivor, Constituent $duplicate): void
    {
        foreach (SoftCredit::query()->where('constituent_id', $duplicate->id)->with('gift')->get() as $softCredit) {
            $isRedundant = $softCredit->gift->donor_id === $survivor->id
                || SoftCredit::query()
                    ->where('gift_id', $softCredit->gift_id)
                    ->where('constituent_id', $survivor->id)
                    ->exists();

            $isRedundant ? $softCredit->delete() : $softCredit->update(['constituent_id' => $survivor->id]);
        }
    }

    /**
     * Move the duplicate's gifts. A draft is simply reassigned. A posted gift
     * is reversed and rebooked for the survivor, and the replacement keeps
     * the receipts already sent for it.
     */
    private function moveGifts(Constituent $survivor, Constituent $duplicate, ?User $mergedBy): void
    {
        $drafts = Gift::query()->where('donor_id', $duplicate->id)->draft()->pluck('id');

        SoftCredit::query()->whereIn('gift_id', $drafts)->where('constituent_id', $survivor->id)->delete();
        Gift::query()->whereKey($drafts)->update(['donor_id' => $survivor->id]);

        $gifts = Gift::query()
            ->where('donor_id', $duplicate->id)
            ->posted()
            ->where('entry_type', GiftEntryType::Gift)
            ->orderBy('id')
            ->get();

        foreach ($gifts as $gift) {
            $remainingCents = $gift->amount_cents + (int) $gift->reversals()->posted()->sum('amount_cents');

            if ($remainingCents <= 0) {
                continue;
            }

            $replacement = $this->adjustGift->handle(
                $gift,
                ['donor' => $survivor],
                $mergedBy,
                "Rebooked when record {$duplicate->id} was merged into record {$survivor->id}.",
            );

            $replacement->receipts()->syncWithoutDetaching($gift->receipts()->pluck('receipts.id')->all());
        }
    }

    private function moveRecords(Constituent $survivor, Constituent $duplicate): void
    {
        $move = ['constituent_id' => $survivor->id];

        Pledge::query()->where('constituent_id', $duplicate->id)->update($move);
        RecurringPlan::query()->where('constituent_id', $duplicate->id)->update($move);
        Receipt::query()->where('constituent_id', $duplicate->id)->update($move);
        Interaction::query()->where('constituent_id', $duplicate->id)->update($move);

        GiftTribute::query()
            ->where('honoree_constituent_id', $duplicate->id)
            ->update(['honoree_constituent_id' => $survivor->id]);

        $survivor->tags()->syncWithoutDetaching($duplicate->tags()->pluck('tags.id')->all());
        $duplicate->tags()->detach();
        $duplicate->externalReferences()->update(['referenceable_id' => $survivor->id]);
    }

    /**
     * Keep the survivor's own details, fill the gaps from the duplicate, and
     * honor every contact restriction either record carried.
     */
    private function mergeProfile(Constituent $survivor, Constituent $duplicate): void
    {
        $changes = [];

        foreach (self::CONSENT_FLAGS as $flag) {
            if ($duplicate->getAttribute($flag) === true) {
                $changes[$flag] = true;
            }
        }

        if ($survivor->isIndividual()) {
            foreach (self::OPTIONAL_NAME_PARTS as $part) {
                if (blank($survivor->getAttribute($part)) && filled($duplicate->getAttribute($part))) {
                    $changes[$part] = $duplicate->getAttribute($part);
                }
            }

            $changes['display_name'] = $this->names->displayName(
                $survivor->first_name,
                $survivor->last_name,
                $changes['suffix'] ?? $survivor->suffix,
            );
        }

        $customFields = [...$duplicate->custom_fields, ...$survivor->custom_fields];

        if ($customFields !== []) {
            $changes['custom_fields'] = $customFields;
        }

        $survivor->update($changes);
    }

    /**
     * Take the duplicate out of use: delete it if no ledger entry refers to
     * it, and archive it otherwise. Its household is kept in order either way.
     */
    private function retire(Constituent $survivor, Constituent $duplicate): void
    {
        $household = $duplicate->loadMissing('household')->household;
        $sharesHousehold = $household !== null && $household->members()->whereKeyNot($duplicate->id)->exists();

        if ($household !== null && ! $sharesHousehold && $survivor->household_id !== null) {
            // The duplicate lived alone. What was addressed to its household belongs with the survivor.
            Receipt::query()->where('household_id', $household->id)->update(['household_id' => $survivor->household_id]);
            Interaction::query()
                ->where('household_id', $household->id)
                ->update(['household_id' => null, 'constituent_id' => $survivor->id]);
        }

        if ($sharesHousehold && $duplicate->household_role === HouseholdRole::Primary) {
            $next = $household->members()
                ->whereKeyNot($duplicate->id)
                ->orderByRaw('case when household_role = ? then 0 else 1 end', [HouseholdRole::Spouse->value])
                ->orderBy('id')
                ->firstOrFail();

            $this->householdMembers->changeRole($next, HouseholdRole::Primary);
        }

        if ($duplicate->gifts()->exists()) {
            $duplicate->forceFill(['archived_at' => now()])->save();
        } else {
            $duplicate->delete();

            if ($household !== null && ! $sharesHousehold) {
                $household->tags()->detach();
                $household->externalReferences()->delete();
                $household->delete();
                $household = null;
            }
        }

        if ($household !== null) {
            $this->householdNaming->refresh($household);
        }

        $survivor->loadMissing('household');

        if ($survivor->household !== null) {
            $this->householdNaming->refresh($survivor->household);
        }
    }
}
