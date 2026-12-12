<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\HouseholdRole;
use App\Enums\PaymentMethod;
use App\Enums\PledgeFrequency;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Pledge;

/**
 * The small ledger the domain design was validated against, recorded through
 * the application's actions. All of it is dated 2026 and in USD.
 *
 * | Gift | Donor | Amount | Notes |
 * | --- | --- | --- | --- |
 * | pledgePayment | Elena | 1,000.00 | 600.00 General / Spring Appeal, 400.00 Building / Capital Campaign. Pays her pledge |
 * | galaTicket | David | 250.00 | 80.00 benefit, so 170.00 deductible. General / Annual Fund |
 * | dafGrant | Lakeshore Charitable Fund | 5,000.00 | Soft-credited in full to Elena and to David. General / Annual Fund |
 * | employerMatch | Northfield Manufacturing | 250.00 | Soft-credited to David. General / Annual Fund |
 * | miskeyed | Elena | 500.00 | Keyed in error, reversed in full |
 * | corrected | Elena | 50.00 | Replaces `miskeyed`. General / Spring Appeal |
 * | cardGift | David | 200.00 | General, no campaign. 50.00 refunded on 20 July |
 * | samGift | Sam | 300.00 | General / Spring Appeal |
 * | draft | Sam | 999.00 | Never posted |
 *
 * Revenue is 7,000.00: 6,600.00 to General and 400.00 to Building.
 */
final class SampleLedger
{
    public Household $household;

    public Constituent $elena;

    public Constituent $david;

    public Constituent $sam;

    public Constituent $employer;

    public Constituent $dafSponsor;

    public Fund $general;

    public Fund $building;

    public Campaign $annualFund;

    public Campaign $springAppeal;

    public Campaign $capitalCampaign;

    public Pledge $pledge;

    public Gift $pledgePayment;

    public Gift $galaTicket;

    public Gift $dafGrant;

    public Gift $employerMatch;

    public Gift $miskeyed;

    public Gift $corrected;

    public Gift $cardGift;

    public Gift $refund;

    public Gift $samGift;

    public Gift $draft;

    public static function create(): self
    {
        $ledger = new self;

        $ledger->household = Household::factory()->create([
            'name' => 'Morales Household',
            'formal_salutation' => 'Elena and David Morales',
            'informal_salutation' => 'Elena & David',
        ]);
        $ledger->elena = Constituent::factory()
            ->inHousehold($ledger->household, HouseholdRole::Primary)
            ->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
        $ledger->david = Constituent::factory()
            ->inHousehold($ledger->household, HouseholdRole::Spouse)
            ->create(['first_name' => 'David', 'last_name' => 'Morales']);
        $ledger->sam = Constituent::factory()->create(['first_name' => 'Sam', 'last_name' => 'Okafor']);
        $ledger->employer = Constituent::factory()->organization()->create(['organization_name' => 'Northfield Manufacturing']);
        $ledger->dafSponsor = Constituent::factory()->organization()->create(['organization_name' => 'Lakeshore Charitable Fund']);

        $ledger->general = Fund::factory()->create(['name' => 'General Fund']);
        $ledger->building = Fund::factory()->restricted()->create(['name' => 'Building Fund']);

        $ledger->annualFund = Campaign::factory()->create(['name' => 'Annual Fund 2026']);
        $ledger->springAppeal = Campaign::factory()->childOf($ledger->annualFund)->create(['name' => 'Spring Appeal']);
        $ledger->capitalCampaign = Campaign::factory()->create(['name' => 'Capital Campaign']);

        $ledger->pledge = Pledge::factory()->create([
            'constituent_id' => $ledger->elena->id,
            'fund_id' => $ledger->building->id,
            'campaign_id' => $ledger->capitalCampaign->id,
            'total_cents' => 500_000,
            'frequency' => PledgeFrequency::Annual,
            'installment_cents' => null,
            'pledged_on' => '2026-01-15',
            'starts_on' => '2026-03-01',
        ]);

        $ledger->pledgePayment = recordGift(
            $ledger->elena,
            100_000,
            giftDate: '2026-03-01',
            designations: [
                new DesignationData($ledger->general, 60_000, $ledger->springAppeal),
                new DesignationData($ledger->building, 40_000, $ledger->capitalCampaign),
            ],
            pledge: $ledger->pledge,
        );

        $ledger->galaTicket = recordGift(
            $ledger->david,
            25_000,
            giftDate: '2026-04-10',
            fairMarketValueCents: 8_000,
            designations: [new DesignationData($ledger->general, campaign: $ledger->annualFund)],
        );

        $ledger->dafGrant = recordGift(
            $ledger->dafSponsor,
            500_000,
            giftDate: '2026-05-05',
            paymentMethod: PaymentMethod::Daf,
            designations: [new DesignationData($ledger->general, campaign: $ledger->annualFund)],
            softCredits: [
                new SoftCreditData($ledger->elena, SoftCreditType::DafAdvisor),
                new SoftCreditData($ledger->david, SoftCreditType::HouseholdMember),
            ],
        );

        $ledger->employerMatch = recordGift(
            $ledger->employer,
            25_000,
            giftDate: '2026-05-20',
            designations: [new DesignationData($ledger->general, campaign: $ledger->annualFund)],
            softCredits: [new SoftCreditData($ledger->david, SoftCreditType::EmployerMatch)],
        );

        $ledger->miskeyed = recordGift(
            $ledger->elena,
            50_000,
            giftDate: '2026-06-01',
            paymentMethod: PaymentMethod::Cash,
            designations: [new DesignationData($ledger->general, campaign: $ledger->springAppeal)],
        );
        $ledger->corrected = app(AdjustGiftAction::class)->handle($ledger->miskeyed, ['amountCents' => 5_000]);

        $ledger->cardGift = recordGift(
            $ledger->david,
            20_000,
            giftDate: '2026-07-04',
            paymentMethod: PaymentMethod::Card,
            processor: 'stripe',
            processorPaymentId: 'pi_example_1',
            designations: [new DesignationData($ledger->general)],
        );
        $ledger->refund = app(ReverseGiftAction::class)->handle(
            $ledger->cardGift,
            ReversalReason::Refund,
            5_000,
            '2026-07-20',
            processor: 'stripe',
            processorPaymentId: 're_example_1',
        );

        $ledger->samGift = recordGift(
            $ledger->sam,
            30_000,
            giftDate: '2026-08-01',
            designations: [new DesignationData($ledger->general, campaign: $ledger->springAppeal)],
        );

        $ledger->draft = recordGift(
            $ledger->sam,
            99_900,
            giftDate: '2026-08-02',
            designations: [new DesignationData($ledger->general)],
            asDraft: true,
        );

        return $ledger;
    }
}
