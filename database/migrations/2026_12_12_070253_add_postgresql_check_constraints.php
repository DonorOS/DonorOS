<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The named check constraints, as [table, constraint, expression].
     *
     * @var list<array{string, string, string}>
     */
    private const array CHECKS = [
        ['constituents', 'constituents_type_shape', <<<'SQL'
            (type = 'individual' AND household_id IS NOT NULL AND household_role IS NOT NULL
                AND organization_name IS NULL AND (first_name IS NOT NULL OR last_name IS NOT NULL))
            OR (type = 'organization' AND household_id IS NULL AND household_role IS NULL
                AND organization_name IS NOT NULL AND first_name IS NULL AND last_name IS NULL)
            SQL],
        ['email_addresses', 'email_addresses_lowercase', 'email = lower(email)'],
        ['addresses', 'addresses_one_owner', '(household_id IS NULL) <> (constituent_id IS NULL)'],
        ['addresses', 'addresses_country_format', 'country = upper(country) AND length(country) = 2'],
        ['affiliations', 'affiliations_distinct_parties', 'constituent_id <> organization_id'],
        ['affiliations', 'affiliations_date_order', 'ended_on IS NULL OR started_on IS NULL OR ended_on >= started_on'],
        ['campaigns', 'campaigns_not_own_parent', 'parent_id <> id'],
        ['campaigns', 'campaigns_date_order', 'ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on'],
        ['campaigns', 'campaigns_goal_positive', 'goal_cents IS NULL OR goal_cents > 0'],
        ['gift_batches', 'gift_batches_expected_non_negative', 'coalesce(expected_count, 0) >= 0 AND coalesce(expected_total_cents, 0) >= 0'],
        ['gift_batches', 'gift_batches_posted_state', "(status = 'posted') = (posted_at IS NOT NULL)"],
        ['pledges', 'pledges_amounts_positive', 'total_cents > 0 AND (installment_cents IS NULL OR installment_cents > 0)'],
        ['pledges', 'pledges_date_order', 'ends_on IS NULL OR ends_on >= starts_on'],
        ['recurring_plans', 'recurring_plans_amount_positive', 'amount_cents > 0'],
        ['recurring_plans', 'recurring_plans_failure_count_non_negative', 'failure_count >= 0'],
        ['recurring_plans', 'recurring_plans_processor_pair', '(processor IS NULL) = (processor_subscription_id IS NULL)'],
        ['gifts', 'gifts_posted_state', "(status = 'posted') = (posted_at IS NOT NULL)"],
        ['gifts', 'gifts_amounts', <<<'SQL'
            (entry_type = 'gift' AND amount_cents > 0
                AND fair_market_value_cents BETWEEN 0 AND amount_cents
                AND tax_deductible_cents BETWEEN 0 AND amount_cents - fair_market_value_cents)
            OR (entry_type = 'reversal' AND amount_cents < 0
                AND fair_market_value_cents BETWEEN amount_cents AND 0
                AND tax_deductible_cents BETWEEN amount_cents - fair_market_value_cents AND 0)
            SQL],
        ['gifts', 'gifts_reversal_link', <<<'SQL'
            (entry_type = 'reversal') = (reverses_gift_id IS NOT NULL)
            AND (entry_type = 'reversal') = (reversal_reason IS NOT NULL)
            AND (replaces_gift_id IS NULL OR entry_type = 'gift')
            AND reverses_gift_id <> id AND replaces_gift_id <> id
            SQL],
        ['gifts', 'gifts_processor_pair', '(processor IS NULL) = (processor_payment_id IS NULL)'],
        ['gifts', 'gifts_currency_format', 'currency = upper(currency) AND length(currency) = 3'],
        ['gifts', 'gifts_noncash_description', "payment_method NOT IN ('stock', 'in_kind') OR asset_description IS NOT NULL"],
        ['gift_designations', 'gift_designations_amount_nonzero', 'amount_cents <> 0'],
        ['soft_credits', 'soft_credits_amount_nonzero', 'amount_cents <> 0'],
        ['number_sequences', 'number_sequences_next_value_positive', 'next_value > 0'],
        ['receipts', 'receipts_one_recipient', '(constituent_id IS NULL) <> (household_id IS NULL)'],
        ['receipts', 'receipts_statement_period', "type <> 'annual_statement' OR (period_start IS NOT NULL AND period_end IS NOT NULL AND period_end >= period_start)"],
        ['interactions', 'interactions_one_subject', <<<'SQL'
            (CASE WHEN constituent_id IS NULL THEN 0 ELSE 1 END)
            + (CASE WHEN household_id IS NULL THEN 0 ELSE 1 END)
            + (CASE WHEN gift_id IS NULL THEN 0 ELSE 1 END) = 1
            SQL],
    ];

    /**
     * Run the migrations.
     *
     * PostgreSQL is the system of record and enforces these rules a second
     * time, behind the actions. SQLite cannot add a constraint to an existing
     * table, so it runs the same schema without them.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CHECKS as [$table, $constraint, $expression]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} CHECK ({$expression})");
        }

        DB::statement('CREATE INDEX constituents_custom_fields_index ON constituents USING gin (custom_fields jsonb_path_ops)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS constituents_custom_fields_index');

        foreach (self::CHECKS as [$table, $constraint]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
        }
    }
};
