<?php

declare(strict_types=1);

namespace App\Mcp\Presenters;

use App\Enums\ConstituentType;
use App\Enums\LedgerStatus;
use App\Mcp\Concerns\PresentsRecords;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GiftDesignation;
use App\Models\Interaction;
use App\Models\Receipt;
use App\Models\RecurringPlan;
use App\Models\SoftCredit;
use App\Services\Constituents\Data\DuplicatePair;
use App\Services\Constituents\Data\DuplicateRecord;
use App\Services\Gifts\Data\FundSubtotal;
use App\Services\Gifts\GiftBatchSummaryService;
use App\Services\Mcp\Data\Page;
use App\Services\Mcp\DonorDirectoryService;
use App\Services\Mcp\GiftLedgerService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Profiles\ConstituentProfileService;
use App\Services\Profiles\Data\PledgeProgress;
use App\Services\Receipts\ReceiptDeliveryService;

/**
 * How the DonorOS server presents constituents, gifts, batches, and notes,
 * the same in every tool and resource that shows them.
 */
final class RecordPresenter
{
    use PresentsRecords {
        money as public;
        totals as public;
    }

    public function __construct(
        private readonly OrganizationSettingsService $organization,
        private readonly DonorDirectoryService $directory,
        private readonly ConstituentProfileService $profiles,
        private readonly GiftLedgerService $ledger,
        private readonly GiftBatchSummaryService $batches,
        private readonly ReceiptDeliveryService $receipts,
    ) {}

    public function donorUrl(int $id): string
    {
        return route('filament.app.resources.people.view', ['record' => $id]);
    }

    public function giftUrl(int $id): string
    {
        return route('filament.app.resources.gifts.view', ['record' => $id]);
    }

    public function batchUrl(int $id): string
    {
        return route('filament.app.resources.gift-batches.enter', ['record' => $id]);
    }

    /**
     * A constituent as a search lists them. `lifetime_cents` and
     * `last_gift_on` are read when the query added them.
     *
     * @return array<string, mixed>
     */
    public function donorRow(Constituent $donor): array
    {
        $currency = $this->organization->currency();
        $lifetime = $donor->getAttribute('lifetime_cents');
        $lastGift = $donor->getAttribute('last_gift_on');

        return [
            'id' => $donor->id,
            'name' => $donor->display_name,
            'type' => $donor->type->value,
            'household' => $donor->household?->name,
            'email' => $donor->primaryEmail?->email,
            'phone' => $donor->primaryPhone?->number,
            ...($lifetime === null ? [] : $this->money('lifetime_giving', (int) $lifetime, $currency)),
            'last_gift_on' => $lastGift === null ? null : substr((string) $lastGift, 0, 10),
            'archived' => $donor->archived_at !== null,
            'url' => $this->donorUrl($donor->id),
        ];
    }

    /**
     * A constituent in a list to work through: how to reach them, and what
     * they have asked not to receive.
     *
     * @return array<string, mixed>
     */
    public function outreachRow(Constituent $donor): array
    {
        return [
            ...$this->donorRow($donor),
            'do_not_email' => $donor->do_not_email,
            'do_not_mail' => $donor->do_not_mail,
            'do_not_call' => $donor->do_not_call,
        ];
    }

    /**
     * Two records that may be one constituent, with what they share.
     *
     * @return array<string, mixed>
     */
    public function duplicatePair(DuplicatePair $pair): array
    {
        $currency = $this->organization->currency();

        return [
            'confidence' => $pair->confidence->value,
            'shared' => $pair->reasons,
            'records' => array_map(fn (DuplicateRecord $record): array => [
                'id' => $record->constituent->id,
                'name' => $record->constituent->display_name,
                'type' => $record->constituent->type->value,
                'emails' => $record->emails,
                'phones' => $record->phones,
                'mailing_address' => $record->addressLines === [] ? null : implode(', ', $record->addressLines),
                ...$this->money('lifetime_giving', $record->lifetimeCents, $currency),
                'last_gift_on' => $record->lastGiftOn?->toDateString(),
                'url' => $this->donorUrl($record->constituent->id),
            ], [$pair->first, $pair->second]),
        ];
    }

    /**
     * Everything an AI connection is told about one constituent.
     *
     * @return array<string, mixed>
     */
    public function donorProfile(Constituent $donor): array
    {
        $profile = $this->profiles->for($donor);
        $currency = $profile->currency;
        $address = $this->directory->mailingAddress($donor);
        $notes = $this->directory->notes($donor, null, 1);

        return [
            'id' => $donor->id,
            'name' => $donor->display_name,
            'type' => $donor->type->value,
            'preferred_name' => $donor->type === ConstituentType::Individual ? $donor->preferred_name : null,
            'archived' => $donor->archived_at !== null,
            'url' => $this->donorUrl($donor->id),
            'household' => $profile->household === null ? null : [
                'name' => $profile->household->name,
                'formal_salutation' => $profile->household->formal_salutation,
                'informal_salutation' => $profile->household->informal_salutation,
                'members' => $profile->members
                    ->reject(fn (Constituent $member): bool => $member->id === $donor->id)
                    ->map(fn (Constituent $member): array => ['id' => $member->id, 'name' => $member->display_name, 'url' => $this->donorUrl($member->id)])
                    ->values()
                    ->all(),
            ],
            // An organization's people, or the organizations a person belongs to, the current ones first.
            'affiliations' => $profile->affiliations->map(fn (Affiliation $affiliation): array => $this->affiliationRow($affiliation, $donor))->values()->all(),
            'affiliations_in_all' => $profile->affiliationCount,
            'connections' => $profile->connections->map(fn (ConstituentConnection $connection): array => $this->connectionRow($connection, $donor))->values()->all(),
            'connections_in_all' => $profile->connectionCount,
            'contact' => [
                'email' => $donor->primaryEmail?->email,
                'phone' => $donor->primaryPhone?->number,
                'mailing_address' => $this->address($address),
            ],
            'wishes' => [
                'do_not_email' => $donor->do_not_email,
                'do_not_mail' => $donor->do_not_mail,
                'do_not_call' => $donor->do_not_call,
                'email_receipts_only' => $donor->email_receipts_only,
                'anonymous_donor' => $donor->anonymous_donor,
                'deceased' => $donor->is_deceased,
            ],
            'giving' => [
                'currency' => $currency,
                ...$this->money('lifetime_hard_credit', $profile->lifetime->hardCreditCents, $currency),
                ...$this->money('lifetime_soft_credit', $profile->lifetime->softCreditCents, $currency),
                'lifetime_gift_count' => $profile->lifetime->giftCount,
                'first_gift_on' => $this->date($profile->lifetime->firstGiftOn),
                'last_gift_on' => $this->date($profile->lifetime->lastGiftOn),
                'this_fiscal_year' => $profile->yearLabel,
                ...$this->money('this_fiscal_year_hard_credit', $profile->yearToDate->hardCreditCents, $currency),
            ],
            'fund_affinity' => $this->directory->fundAffinity($donor)
                ->map(fn (array $row): array => ['fund_id' => $row['fund_id'], 'fund' => $row['fund_name'], ...$this->money('given', $row['cents'], $currency)])
                ->all(),
            'recent_gifts' => $this->directory->recentGifts($donor)->map(fn (Gift $gift): array => $this->giftRow($gift, withDonor: false))->all(),
            'open_pledges' => $profile->pledges->map(fn (PledgeProgress $pledge): array => [
                'id' => $pledge->pledge->id,
                'fund' => $pledge->pledge->fund?->name,
                'campaign' => $pledge->pledge->campaign?->name,
                'pledged_on' => $this->date($pledge->pledge->pledged_on),
                ...$this->money('pledged', $pledge->balance->pledgedCents, $pledge->pledge->currency),
                ...$this->money('received', $pledge->balance->receivedCents, $pledge->pledge->currency),
                ...$this->money('outstanding', $pledge->balance->outstandingCents, $pledge->pledge->currency),
                'percent_received' => $pledge->percent,
            ])->values()->all(),
            'recurring_plans' => $profile->recurringPlans->map(fn (RecurringPlan $plan): array => [
                'id' => $plan->id,
                'status' => $plan->status->value,
                'frequency' => $plan->frequency->value,
                ...$this->money('amount', $plan->amount_cents, $plan->currency),
                'fund' => $plan->fund?->name,
            ])->values()->all(),
            'tags' => $profile->tags->pluck('name')->values()->all(),
            'recent_notes' => $notes->items->take(5)->map(fn (Interaction $note): array => $this->noteRow($note))->values()->all(),
            'notes_in_all' => $notes->total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function giftRow(Gift $gift, bool $withDonor = true, ?bool $acknowledged = null): array
    {
        return [
            'id' => $gift->id,
            'gift_date' => $this->date($gift->gift_date),
            ...$withDonor ? ['donor' => ['id' => $gift->donor_id, 'name' => $gift->donor->display_name, 'url' => $this->donorUrl($gift->donor_id)]] : [],
            'currency' => $gift->currency,
            ...$this->money('amount', $gift->amount_cents, $gift->currency),
            'entry' => $gift->entry_type->value,
            'status' => $gift->status->value,
            'payment_method' => $gift->payment_method->value,
            'check_number' => $gift->check_number,
            'designations' => $gift->designations->map(fn (GiftDesignation $designation): array => [
                'fund' => $designation->fund->name,
                'campaign' => $designation->campaign?->name,
                ...$this->money('amount', $designation->amount_cents, $gift->currency),
            ])->values()->all(),
            'batch_id' => $gift->batch_id,
            'is_anonymous' => $gift->is_anonymous,
            ...$acknowledged === null ? [] : ['acknowledged' => $acknowledged],
            'memo' => $this->untrusted($gift->memo),
            'url' => $this->giftUrl($gift->id),
        ];
    }

    /**
     * One gift with what the ledger and its receipts say of it.
     *
     * @return array<string, mixed>
     */
    public function giftDetail(Gift $gift): array
    {
        $currency = $gift->currency;
        $receipt = $gift->receiptInForce();
        $ledger = $gift->ledgerStatus();
        $awaitsReceipt = $receipt === null
            && ! $gift->acknowledged_elsewhere
            && in_array($ledger, [LedgerStatus::Posted, LedgerStatus::PartlyReversed], true);

        return [
            ...$this->giftRow($gift),
            'ledger_status' => $ledger->value,
            ...$this->money('standing', $gift->standingCents(), $currency),
            ...$this->money('tax_deductible', $gift->tax_deductible_cents, $currency),
            ...$this->money('goods_or_services_value', $gift->fair_market_value_cents, $currency),
            'soft_credits' => $gift->softCredits->map(fn (SoftCredit $credit): array => [
                'constituent' => ['id' => $credit->constituent_id, 'name' => $credit->constituent->display_name, 'url' => $this->donorUrl($credit->constituent_id)],
                'type' => $credit->type->value,
                ...$this->money('amount', $credit->amount_cents, $currency),
            ])->values()->all(),
            'reverses_gift' => $gift->reverses_gift_id === null ? null : ['id' => $gift->reverses_gift_id, 'url' => $this->giftUrl($gift->reverses_gift_id)],
            'reversals' => $gift->reversals->map(fn (Gift $reversal): array => [
                'id' => $reversal->id,
                'gift_date' => $this->date($reversal->gift_date),
                ...$this->money('amount', $reversal->amount_cents, $currency),
                'url' => $this->giftUrl($reversal->id),
            ])->values()->all(),
            'replaced_by_gift' => $gift->replacement === null ? null : ['id' => $gift->replacement->id, 'url' => $this->giftUrl($gift->replacement->id)],
            'receipts' => $gift->receipts->map(fn (Receipt $listed): array => [
                'receipt_number' => $listed->receipt_number,
                'type' => $listed->type->value,
                'issued_on' => $this->date($listed->issued_at),
                'emailed_on' => $this->date($listed->emailed_at),
                'voided_on' => $this->date($listed->voided_at),
            ])->values()->all(),
            'acknowledged' => $receipt !== null || $gift->acknowledged_elsewhere,
            'awaits_a_receipt' => $awaitsReceipt,
            'a_receipt_would_go' => $awaitsReceipt ? $this->delivery($gift->donor) : null,
        ];
    }

    /**
     * How a receipt could reach the donor, and why.
     *
     * @return array{by: string, why: string}
     */
    private function delivery(Constituent $donor): array
    {
        $plan = $this->receipts->planFor($donor);

        return ['by' => $plan->channel->value, 'why' => $plan->reason];
    }

    /**
     * A batch as a list shows it. `gifts_count` and `gifts_sum_amount_cents`
     * are read when the query added them.
     *
     * @return array<string, mixed>
     */
    public function batchRow(GiftBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'name' => $this->untrusted($batch->name),
            'status' => $batch->status->value,
            'deposit_date' => $this->date($batch->deposit_date),
            'currency' => $batch->currency,
            'gift_count' => (int) $batch->getAttribute('gifts_count'),
            ...$this->money('total', (int) $batch->getAttribute('gifts_sum_amount_cents'), $batch->currency),
            'expected_count' => $batch->expected_count,
            ...($batch->expected_total_cents === null ? ['expected_total_cents' => null] : $this->money('expected_total', $batch->expected_total_cents, $batch->currency)),
            'created_via' => $batch->created_via,
            'url' => $this->batchUrl($batch->id),
        ];
    }

    /**
     * One batch: where it stands against its tally, and its gifts.
     *
     * @return array<string, mixed>
     */
    public function batchDetail(GiftBatch $batch, int $page = 1): array
    {
        $summary = $this->batches->for($batch);
        $gifts = $this->ledger->batchGifts($batch, $page);
        $currency = $batch->currency;

        return [
            'id' => $batch->id,
            'name' => $this->untrusted($batch->name),
            'status' => $batch->status->value,
            'deposit_date' => $this->date($batch->deposit_date),
            'currency' => $currency,
            'default_payment_method' => $batch->default_payment_method->value,
            'default_fund' => $batch->defaultFund?->name,
            'default_campaign' => $batch->defaultCampaign?->name,
            'created_via' => $batch->created_via,
            'url' => $this->batchUrl($batch->id),
            'balance' => [
                'gift_count' => $summary->count,
                ...$this->money('total', $summary->totalCents, $currency),
                'expected_count' => $summary->expectedCount,
                ...($summary->expectedTotalCents === null ? ['expected_total_cents' => null] : $this->money('expected_total', $summary->expectedTotalCents, $currency)),
                'count_difference' => $summary->countDifference,
                ...($summary->totalDifferenceCents === null ? ['total_difference_cents' => null] : $this->money('total_difference', $summary->totalDifferenceCents, $currency)),
                'balanced' => $summary->isBalanced,
                'has_control_totals' => $summary->hasControlTotals,
            ],
            'by_fund' => array_map(fn (FundSubtotal $fund): array => [
                'fund' => $fund->fundName,
                'gift_count' => $fund->giftCount,
                ...$this->money('total', $fund->totalCents, $currency),
            ], $summary->funds),
            'possible_duplicate_gift_ids' => $summary->duplicateGiftIds,
            'gifts' => $gifts->items->map(fn (Gift $gift): array => $this->giftRow($gift))->values()->all(),
            ...$this->pageMeta($gifts),
            'what_happens_next' => $batch->isPosted()
                ? 'This batch is posted. Its gifts are in the ledger, and a correction is made in DonorOS.'
                : 'A person reviews this batch in DonorOS, then closes and posts it there. No AI connection can post a batch.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function noteRow(Interaction $note): array
    {
        return [
            'id' => $note->id,
            'type' => $note->type->value,
            'occurred_at' => $note->occurred_at?->toIso8601String(),
            'due_on' => $this->date($note->due_on),
            'completed' => $note->completed_at !== null,
            'subject' => $this->untrusted($note->subject),
            'body' => $this->untrusted($note->body),
            'author' => $note->author?->name,
            'created_via' => $note->created_via,
        ];
    }

    /**
     * A person's role at an organization, naming whichever of the two is not
     * the one being shown.
     *
     * @return array<string, mixed>
     */
    private function affiliationRow(Affiliation $affiliation, Constituent $donor): array
    {
        $other = $donor->isOrganization() ? $affiliation->constituent : $affiliation->organization;

        return [
            'id' => $other->id,
            'name' => $other->display_name,
            'url' => $this->donorUrl($other->id),
            'role' => $affiliation->role->value,
            'title' => $this->untrusted($affiliation->title),
            'primary_contact' => $affiliation->is_primary_contact,
            'started_on' => $this->date($affiliation->started_on),
            'ended_on' => $this->date($affiliation->ended_on),
        ];
    }

    /**
     * Someone a person is connected to, and what they are to them.
     *
     * @return array<string, mixed>
     */
    private function connectionRow(ConstituentConnection $connection, Constituent $donor): array
    {
        $other = $connection->other($donor);

        return [
            'id' => $other->id,
            'name' => $other->display_name,
            'url' => $this->donorUrl($other->id),
            'they_are' => $connection->roleFor($donor)->value,
            'description' => $this->untrusted($connection->description),
        ];
    }

    /**
     * @param  Page<mixed>  $page
     * @return array{total: int, page: int, per_page: int, has_more: bool, next_page: int|null}
     */
    public function pageMeta(Page $page): array
    {
        return $page->meta();
    }

    /**
     * @return array<string, string|null>|null
     */
    private function address(?Address $address): ?array
    {
        if ($address === null) {
            return null;
        }

        return [
            'line1' => $address->line1,
            'line2' => $address->line2,
            'city' => $address->city,
            'region' => $address->region,
            'postal_code' => $address->postal_code,
            'country' => $address->country,
            'belongs_to' => $address->constituent_id !== null ? 'constituent' : 'household',
        ];
    }
}
