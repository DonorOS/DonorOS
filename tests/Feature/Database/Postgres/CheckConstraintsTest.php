<?php

declare(strict_types=1);

use App\Enums\GiftBatchStatus;
use App\Enums\GiftEntryType;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptRunType;
use App\Enums\ReceiptType;
use App\Enums\ReversalReason;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GiftDesignation;
use App\Models\GivingPage;
use App\Models\Household;
use App\Models\ImportRun;
use App\Models\Interaction;
use App\Models\OrganizationSetting;
use App\Models\PaymentWebhookEvent;
use App\Models\Pledge;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\RecurringPlan;
use App\Models\SoftCredit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
 * Each case writes a row the actions would never write, to show that
 * PostgreSQL refuses it by the named constraint.
 */

it('refuses a row that breaks a rule of the schema', function (string $constraint, Closure $write) {
    expectDatabaseToRefuse($write, "violates check constraint \"{$constraint}\"");
})->with([
    'a user with a role that is not one' => ['users_role_known', fn () => DB::table('users')->where('id', User::factory()->create()->id)->update(['role' => 'owner'])],
    'a giving page at an address with capitals' => ['giving_pages_slug_format', fn () => GivingPage::factory()->create(['slug' => 'Spring-Appeal'])],
    'a giving page at an address that ends in a hyphen' => ['giving_pages_slug_format', fn () => GivingPage::factory()->create(['slug' => 'spring-'])],
    'a default giving page that is a draft' => ['giving_pages_default_is_public', fn () => GivingPage::factory()->unpublished()->create(['is_default' => true])],
    'a default giving page that is archived' => ['giving_pages_default_is_public', fn () => GivingPage::factory()->create(['is_default' => true, 'archived_at' => now()])],
    'an import of a kind that is not one' => ['import_runs_type_known', fn () => DB::table('import_runs')->where('id', ImportRun::factory()->create()->id)->update(['type' => 'pledges'])],
    'an import at a stage that is not one' => ['import_runs_status_known', fn () => DB::table('import_runs')->where('id', ImportRun::factory()->create()->id)->update(['status' => 'paused'])],
    'a match key of a kind that is not one' => ['constituent_match_keys_kind_known', fn () => DB::table('constituent_match_keys')->insert(['constituent_id' => Constituent::factory()->create()->id, 'kind' => 'nickname', 'key' => 'lena'])],
    'a pair set aside with the higher id first' => ['duplicate_dismissals_ordered', function () {
        [$first, $second] = [Constituent::factory()->create(), Constituent::factory()->create()];

        DB::table('duplicate_dismissals')->insert(['constituent_id' => $second->id, 'other_constituent_id' => $first->id]);
    }],
    'an individual with no household' => ['constituents_type_shape', fn () => Constituent::factory()->create(['household_id' => null, 'household_role' => null])],
    'an individual with no name' => ['constituents_type_shape', fn () => Constituent::factory()->create(['first_name' => null, 'last_name' => null])],
    'an organization in a household' => ['constituents_type_shape', fn () => Constituent::factory()->organization()->create([
        'household_id' => Household::factory(),
        'household_role' => 'other',
    ])],
    'an email address with capital letters' => ['email_addresses_lowercase', fn () => DB::table('email_addresses')->insert([
        'constituent_id' => Constituent::factory()->create()->id,
        'email' => 'Elena@Example.org',
    ])],
    'an address with no owner' => ['addresses_one_owner', fn () => Address::factory()->create(['household_id' => null])],
    'an address with two owners' => ['addresses_one_owner', fn () => Address::factory()->create(['constituent_id' => Constituent::factory()])],
    'a country that is not an upper-case code' => ['addresses_country_format', fn () => Address::factory()->create(['country' => 'us'])],
    'an organization affiliated with itself' => ['affiliations_distinct_parties', function () {
        $organization = Constituent::factory()->organization()->create();

        Affiliation::factory()->create(['constituent_id' => $organization->id, 'organization_id' => $organization->id]);
    }],
    'an affiliation that ends before it starts' => ['affiliations_date_order', fn () => Affiliation::factory()->create([
        'started_on' => '2026-02-01',
        'ended_on' => '2026-01-31',
    ])],
    'a primary contact whose role has ended' => ['affiliations_primary_contact_current', fn () => Affiliation::factory()->create([
        'ended_on' => '2026-01-31',
        'is_primary_contact' => true,
    ])],
    'a role no one can have' => ['affiliations_role_known', function () {
        $affiliation = Affiliation::factory()->create();

        DB::table('affiliations')->where('id', $affiliation->id)->update(['role' => 'mascot']);
    }],
    'a person connected to themselves' => ['constituent_connections_distinct_people', function () {
        $person = Constituent::factory()->create();

        ConstituentConnection::factory()->between($person, $person)->create();
    }],
    'a campaign that is its own parent' => ['campaigns_not_own_parent', function () {
        $campaign = Campaign::factory()->create();

        DB::table('campaigns')->where('id', $campaign->id)->update(['parent_id' => $campaign->id]);
    }],
    'a campaign that ends before it starts' => ['campaigns_date_order', fn () => Campaign::factory()->create([
        'starts_on' => '2026-02-01',
        'ends_on' => '2026-01-31',
    ])],
    'a campaign goal of zero' => ['campaigns_goal_positive', fn () => Campaign::factory()->create(['goal_cents' => 0])],
    'a batch expecting a negative count' => ['gift_batches_expected_non_negative', fn () => GiftBatch::factory()->create(['expected_count' => -1])],
    'a batch expecting a negative total' => ['gift_batches_expected_non_negative', fn () => GiftBatch::factory()->create(['expected_total_cents' => -1])],
    'a posted batch with no posting time' => ['gift_batches_posted_state', fn () => GiftBatch::factory()->create(['status' => GiftBatchStatus::Posted])],
    'a pledge of zero' => ['pledges_amounts_positive', fn () => Pledge::factory()->create(['total_cents' => 0])],
    'a pledge installment of zero' => ['pledges_amounts_positive', fn () => Pledge::factory()->create(['installment_cents' => 0])],
    'a pledge that ends before it starts' => ['pledges_date_order', fn () => Pledge::factory()->create([
        'starts_on' => '2026-02-01',
        'ends_on' => '2026-01-31',
    ])],
    'a recurring plan for nothing' => ['recurring_plans_amount_positive', fn () => RecurringPlan::factory()->create(['amount_cents' => 0])],
    'a negative failure count' => ['recurring_plans_failure_count_non_negative', fn () => RecurringPlan::factory()->create(['failure_count' => -1])],
    'a plan with a processor and no subscription' => ['recurring_plans_processor_pair', fn () => RecurringPlan::factory()->create(['processor_subscription_id' => null])],
    'a card\'s expiry on a plan paid another way' => ['recurring_plans_expiry_only_for_card', fn () => RecurringPlan::factory()->create([
        'payment_method' => PaymentMethod::Ach,
        'payment_method_expires_on' => '2027-03-31',
    ])],
    'a draft gift with a posting time' => ['gifts_posted_state', fn () => Gift::factory()->create(['posted_at' => now()])],
    'a gift of zero' => ['gifts_amounts', fn () => Gift::factory()->create(['amount_cents' => 0])],
    'a negative gift' => ['gifts_amounts', fn () => Gift::factory()->create(['amount_cents' => -5_000])],
    'a benefit worth more than the gift' => ['gifts_amounts', fn () => Gift::factory()->create([
        'amount_cents' => 10_000,
        'fair_market_value_cents' => 10_001,
        'tax_deductible_cents' => 0,
    ])],
    'a deductible amount beyond the gift less its benefit' => ['gifts_amounts', fn () => Gift::factory()->create([
        'amount_cents' => 10_000,
        'fair_market_value_cents' => 4_000,
        'tax_deductible_cents' => 6_001,
    ])],
    'a reversal with a positive amount' => ['gifts_amounts', fn () => Gift::factory()->create([
        'entry_type' => GiftEntryType::Reversal,
        'reverses_gift_id' => Gift::factory(),
        'reversal_reason' => ReversalReason::Refund,
        'amount_cents' => 5_000,
    ])],
    'a reversal that reverses nothing' => ['gifts_reversal_link', fn () => Gift::factory()->create([
        'entry_type' => GiftEntryType::Reversal,
        'reversal_reason' => ReversalReason::Refund,
        'amount_cents' => -5_000,
    ])],
    'a gift with a reason for reversal' => ['gifts_reversal_link', fn () => Gift::factory()->create(['reversal_reason' => ReversalReason::Refund])],
    'a reversal that replaces an entry' => ['gifts_reversal_link', fn () => Gift::factory()->create([
        'entry_type' => GiftEntryType::Reversal,
        'reverses_gift_id' => Gift::factory(),
        'reversal_reason' => ReversalReason::EntryError,
        'replaces_gift_id' => Gift::factory(),
        'amount_cents' => -5_000,
    ])],
    'a processor with no payment identifier' => ['gifts_processor_pair', fn () => Gift::factory()->create(['processor' => 'stripe'])],
    'a currency in lower case' => ['gifts_currency_format', fn () => Gift::factory()->create(['currency' => 'usd'])],
    'a stock gift with no description' => ['gifts_noncash_description', fn () => Gift::factory()->create(['payment_method' => PaymentMethod::Stock])],
    'a payment method outside the list' => ['gifts_payment_method_check', fn () => DB::table('gifts')->insert([
        'donor_id' => Constituent::factory()->create()->id,
        'gift_date' => '2026-03-15',
        'amount_cents' => 10_000,
        'tax_deductible_cents' => 10_000,
        'payment_method' => 'wire',
    ])],
    'a designation of zero' => ['gift_designations_amount_nonzero', fn () => GiftDesignation::factory()->create(['amount_cents' => 0])],
    'a soft credit of zero' => ['soft_credits_amount_nonzero', fn () => SoftCredit::factory()->create(['amount_cents' => 0])],
    'a number sequence at zero' => ['number_sequences_next_value_positive', fn () => DB::table('number_sequences')->insert(['name' => 'receipt', 'next_value' => 0])],
    'a receipt with no recipient' => ['receipts_one_recipient', fn () => Receipt::factory()->create(['constituent_id' => null])],
    'a receipt with two recipients' => ['receipts_one_recipient', fn () => Receipt::factory()->create(['household_id' => Household::factory()])],
    'an annual statement with no period' => ['receipts_statement_period', fn () => Receipt::factory()->create(['type' => ReceiptType::AnnualStatement])],
    'an annual statement whose period ends before it starts' => ['receipts_statement_period', fn () => Receipt::factory()->create([
        'type' => ReceiptType::AnnualStatement,
        'period_start' => '2026-12-31',
        'period_end' => '2026-01-01',
    ])],
    'an interaction about nothing' => ['interactions_one_subject', fn () => Interaction::factory()->create(['constituent_id' => null])],
    'an interaction about two records' => ['interactions_one_subject', fn () => Interaction::factory()->create(['household_id' => Household::factory()])],
    'a second row of organization settings' => ['organization_settings_single_row', fn () => OrganizationSetting::factory()->create(['id' => 2])],
    'a fiscal year that starts in month zero' => ['organization_settings_fiscal_month', fn () => OrganizationSetting::factory()->fiscalYearStartingIn(0)->create()],
    'a fiscal year that starts in month thirteen' => ['organization_settings_fiscal_month', fn () => OrganizationSetting::factory()->fiscalYearStartingIn(13)->create()],
    'organization settings with a currency in lower case' => ['organization_settings_currency_format', fn () => OrganizationSetting::factory()->create(['currency' => 'usd'])],
    'an annual goal of zero' => ['organization_settings_goal_positive', fn () => OrganizationSetting::factory()->withGoal(0)->create()],
    'an EIN written with its hyphen' => ['organization_settings_ein_format', fn () => OrganizationSetting::factory()->create(['ein' => '12-345678'])],
    'an EIN of eight digits' => ['organization_settings_ein_format', fn () => OrganizationSetting::factory()->create(['ein' => '12345678'])],
    'an organization country in lower case' => ['organization_settings_country_format', fn () => OrganizationSetting::factory()->create(['country' => 'us'])],
    'a tax status with nothing in it' => ['organization_settings_receipt_tax_status_not_blank', fn () => OrganizationSetting::factory()->create(['receipt_tax_status' => '  '])],
    'a batch run of receipts with no batch' => ['receipt_runs_subject', fn () => ReceiptRun::factory()->create(['type' => ReceiptRunType::Batch])],
    'a run of statements with no year' => ['receipt_runs_subject', fn () => ReceiptRun::factory()->create(['type' => ReceiptRunType::AnnualStatements])],
    'a run of unacknowledged gifts with a year' => ['receipt_runs_subject', fn () => ReceiptRun::factory()->create(['tax_year' => 2026])],
    'a run with a negative count' => ['receipt_runs_counts_non_negative', fn () => ReceiptRun::factory()->create(['held_count' => -1])],
    'a receipt emailed to no one' => ['receipts_emailed_pair', fn () => Receipt::factory()->create(['emailed_at' => now()])],
    'a receipt with an address it was never sent to' => ['receipts_emailed_pair', fn () => Receipt::factory()->create(['emailed_to' => 'ada@example.org'])],
    'a receipt whose email both waits and has failed' => ['receipts_email_outcome', fn () => Receipt::factory()->create(['email_queued_at' => now(), 'email_failed_at' => now()])],
    'a webhook event with a negative count of attempts' => ['payment_webhook_events_attempts_non_negative', fn () => PaymentWebhookEvent::factory()->create(['attempts' => -1])],
    'a processed webhook event with no time it was processed' => ['payment_webhook_events_processed_state', fn () => PaymentWebhookEvent::factory()->processed()->create(['processed_at' => null])],
    'a failed webhook event marked as processed' => ['payment_webhook_events_processed_state', fn () => PaymentWebhookEvent::factory()->failed()->create(['processed_at' => now()])],
]);

it('keeps one record of each event a gateway sends', function () {
    PaymentWebhookEvent::factory()->create(['provider' => 'stripe', 'external_event_id' => 'evt_1']);

    expectDatabaseToRefuse(
        fn () => PaymentWebhookEvent::factory()->create(['provider' => 'stripe', 'external_event_id' => 'evt_1']),
        'payment_webhook_events_provider_external_event_id_unique',
    );

    $this->assertDatabaseCount('payment_webhook_events', 1);
});

it('keeps one row of organization settings', function () {
    OrganizationSetting::factory()->withGoal(30_000_000)->create();

    expectDatabaseToRefuse(fn () => OrganizationSetting::factory()->create(), 'organization_settings_pkey');

    $this->assertDatabaseCount('organization_settings', 1);
});
