<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use Closure;
use Illuminate\Database\Connection;

/**
 * The views that reporting tools read on PostgreSQL. Each follows the
 * giving rules of the services in `App\Services\Giving`: only posted
 * entries, signed amounts so that reversals net out, hard credit apart from
 * soft credit, and the organization's fiscal year. None holds a memo, a
 * check number, a gateway's identifier, or anything of a card.
 *
 * Their columns are a contract with the reports people build on them: within
 * a major version a column is added at the end of its view and never
 * renamed, retyped, or removed. `docs/reporting.md` lists them.
 */
final readonly class ReportingViews
{
    /**
     * Every view, in the order it is created. A view reads only the tables
     * and the views before it.
     *
     * @var list<string>
     */
    public const array VIEWS = [
        'reporting_gifts',
        'reporting_gift_designations',
        'reporting_soft_credits',
        'reporting_donors',
        'reporting_donor_contacts',
        'reporting_funds',
        'reporting_campaigns',
        'reporting_retention',
    ];

    /**
     * The views that hold names and contact details. A reporting role reads
     * them only when it is given them.
     *
     * @var list<string>
     */
    public const array CONTACT_VIEWS = ['reporting_donor_contacts'];

    public function __construct(private Connection $connection) {}

    /**
     * Creates each view, or replaces its definition. A replacement keeps the
     * roles that could read it, and may only add columns at the end.
     */
    public function create(): void
    {
        foreach ($this->definitions() as $view => $definition) {
            $this->connection->statement("CREATE OR REPLACE VIEW {$view} AS {$definition}");
        }
    }

    /**
     * Drops every view, the last first.
     */
    public function drop(): void
    {
        foreach (array_reverse(self::VIEWS) as $view) {
            $this->connection->statement("DROP VIEW IF EXISTS {$view}");
        }
    }

    /**
     * Whether every view is in place.
     */
    public function exist(): bool
    {
        return $this->connection->table('pg_views')
            ->whereRaw('schemaname = current_schema()')
            ->whereIn('viewname', self::VIEWS)
            ->count() === count(self::VIEWS);
    }

    /**
     * Makes a change that PostgreSQL refuses while a view depends on what it
     * changes, such as a new type for a column a view reads. The views are
     * dropped, the change is made, and the views are created again, readable
     * by each role that could read them before.
     *
     * @param  Closure(): void  $change
     */
    public function rebuild(Closure $change): void
    {
        $readers = $this->readers();

        $this->drop();
        $change();
        $this->create();

        foreach ($readers as $reader) {
            $this->connection->statement(sprintf(
                'GRANT SELECT ON %s TO %s',
                $reader['view'],
                $this->connection->getQueryGrammar()->wrap($reader['role']),
            ));
        }
    }

    /**
     * The roles other than the owner that may read each view.
     *
     * @return list<array{view: string, role: string}>
     */
    private function readers(): array
    {
        $readers = [];

        foreach ($this->connection->select(<<<'SQL'
            select views.relname as view, roles.rolname as role
            from pg_class views
            cross join lateral aclexplode(views.relacl) privilege
            join pg_roles roles on roles.oid = privilege.grantee
            where views.relkind = 'v'
                and views.relnamespace = to_regnamespace(current_schema())
                and privilege.privilege_type = 'SELECT'
                and privilege.grantee <> views.relowner
            SQL) as $row) {
            if (in_array($row->view, self::VIEWS, true)) {
                $readers[] = ['view' => (string) $row->view, 'role' => (string) $row->role];
            }
        }

        return $readers;
    }

    /**
     * Each view's query, in the order of `VIEWS`.
     *
     * @return array<string, string>
     */
    private function definitions(): array
    {
        return [
            'reporting_gifts' => $this->gifts(),
            'reporting_gift_designations' => $this->designations(),
            'reporting_soft_credits' => $this->softCredits(),
            'reporting_donors' => $this->donors(),
            'reporting_donor_contacts' => $this->donorContacts(),
            'reporting_funds' => $this->funds(),
            'reporting_campaigns' => $this->campaigns(),
            'reporting_retention' => $this->retention(),
        ];
    }

    /**
     * One row for each posted entry of the ledger. A reversal is an entry of
     * its own with negative amounts, so a sum over any rows nets it out.
     * Whether a gift is acknowledged follows `Gift::acknowledged()`: a
     * receipt that has not been voided lists it, or it was acknowledged
     * before it was imported. A reversal is neither.
     */
    private function gifts(): string
    {
        return <<<SQL
            with {$this->organization()}
            select
                g.id as gift_id,
                g.entry_type,
                g.reverses_gift_id,
                g.reversal_reason,
                g.donor_id as constituent_id,
                g.gift_date,
                extract(year from g.gift_date)::integer as calendar_year,
                {$this->fiscalYear('g.gift_date')} as fiscal_year,
                {$this->fiscalYearLabel($this->fiscalYear('g.gift_date'))} as fiscal_year_label,
                g.amount_cents,
                {$this->decimal('g.amount_cents')} as amount,
                g.tax_deductible_cents,
                {$this->decimal('g.tax_deductible_cents')} as tax_deductible_amount,
                g.currency,
                g.payment_method,
                g.is_anonymous,
                case when g.entry_type = 'gift' then (
                    g.acknowledged_elsewhere or exists (
                        select 1
                        from gift_receipt
                        join receipts on receipts.id = gift_receipt.receipt_id
                        where gift_receipt.gift_id = g.id and receipts.voided_at is null
                    )
                ) end as is_acknowledged,
                g.pledge_id,
                g.recurring_plan_id,
                g.giving_page_id,
                g.posted_at
            from gifts g
            cross join organization
            where g.status = 'posted'
            SQL;
    }

    /**
     * One row for each designation of a posted entry. A gift's designations
     * total its amount, and a reversal's are negative.
     */
    private function designations(): string
    {
        return <<<SQL
            select
                d.id as designation_id,
                d.gift_id,
                g.entry_type,
                g.constituent_id,
                g.gift_date,
                g.calendar_year,
                g.fiscal_year,
                d.fund_id,
                d.campaign_id,
                d.amount_cents,
                {$this->decimal('d.amount_cents')} as amount,
                g.currency
            from gift_designations d
            join reporting_gifts g on g.gift_id = d.gift_id
            SQL;
    }

    /**
     * Soft credits on posted entries, kept apart from the gifts: recognition,
     * never revenue. A reversal's soft credits are negative.
     */
    private function softCredits(): string
    {
        return <<<SQL
            select
                s.id as soft_credit_id,
                s.gift_id,
                s.constituent_id,
                g.constituent_id as hard_credit_constituent_id,
                s.type,
                s.amount_cents,
                {$this->decimal('s.amount_cents')} as amount,
                g.currency,
                g.gift_date,
                g.calendar_year,
                g.fiscal_year
            from soft_credits s
            join reporting_gifts g on g.gift_id = s.gift_id
            SQL;
    }

    /**
     * One row for each constituent, with no name or contact detail. Giving is
     * hard credit in the organization's currency, as
     * `GivingSummaryService::forConstituent()` gives it: the net of every
     * posted entry, and the count and dates of the gifts that still stand.
     */
    private function donors(): string
    {
        return <<<SQL
            with {$this->organization()},
            reversed as (
                select reverses_gift_id as gift_id, -sum(amount_cents) as cents
                from gifts
                where status = 'posted' and reverses_gift_id is not null
                group by reverses_gift_id
            ),
            standing as (
                select g.donor_id, min(g.gift_date) as first_gift_date, max(g.gift_date) as last_gift_date, count(*) as gift_count
                from gifts g
                cross join organization
                left join reversed r on r.gift_id = g.id
                where g.status = 'posted'
                    and g.entry_type = 'gift'
                    and g.currency = organization.currency
                    and (r.gift_id is null or r.cents < g.amount_cents)
                group by g.donor_id
            ),
            lifetime as (
                select g.donor_id, sum(g.amount_cents) as cents
                from gifts g
                cross join organization
                where g.status = 'posted' and g.currency = organization.currency
                group by g.donor_id
            )
            select
                c.id as constituent_id,
                c.type,
                c.household_id,
                {$this->mailingColumns(['city' => 'city', 'region' => 'region', 'postal_code' => 'postal_code', 'country' => 'country'])},
                c.is_deceased,
                c.do_not_email,
                c.do_not_mail,
                c.do_not_call,
                c.anonymous_donor as is_anonymous_donor,
                c.archived_at is not null as is_archived,
                c.created_at,
                s.first_gift_date,
                s.last_gift_date,
                coalesce(s.gift_count, 0) as gift_count,
                coalesce(l.cents, 0)::bigint as lifetime_cents,
                {$this->decimal('coalesce(l.cents, 0)')} as lifetime_amount,
                organization.currency
            from constituents c
            cross join organization
            {$this->mailingAddress()}
            left join standing s on s.donor_id = c.id
            left join lifetime l on l.donor_id = c.id
            SQL;
    }

    /**
     * Each constituent's name, primary email address and phone number, and
     * the address their mail goes to: their own primary address, or their
     * household's.
     */
    private function donorContacts(): string
    {
        return <<<SQL
            select
                c.id as constituent_id,
                c.display_name,
                c.sort_name,
                c.first_name,
                c.last_name,
                c.organization_name,
                e.email,
                p.number as phone,
                {$this->mailingColumns(['line1' => 'address_line1', 'line2' => 'address_line2', 'city' => 'city', 'region' => 'region', 'postal_code' => 'postal_code', 'country' => 'country'])},
                c.is_deceased,
                c.do_not_email,
                c.do_not_mail,
                c.do_not_call
            from constituents c
            left join email_addresses e on e.constituent_id = c.id and e.is_primary
            left join phone_numbers p on p.constituent_id = c.id and p.is_primary
            {$this->mailingAddress()}
            SQL;
    }

    /**
     * Each fund with what it has raised in the organization's currency, in
     * all and in the current fiscal year, as `RevenueService::byFund()`
     * totals it.
     */
    private function funds(): string
    {
        return <<<SQL
            with {$this->organization()},
            current_year as (
                select {$this->fiscalYear('current_date')} as fiscal_year
                from organization
            ),
            raised as (
                select
                    d.fund_id,
                    sum(d.amount_cents) as lifetime_cents,
                    coalesce(sum(d.amount_cents) filter (where d.fiscal_year = current_year.fiscal_year), 0) as current_fiscal_year_cents
                from reporting_gift_designations d
                cross join organization
                cross join current_year
                where d.currency = organization.currency
                group by d.fund_id
            )
            select
                f.id as fund_id,
                f.name,
                f.code,
                f.gl_code,
                f.restriction,
                f.archived_at is not null as is_archived,
                organization.currency,
                current_year.fiscal_year as current_fiscal_year,
                coalesce(r.lifetime_cents, 0)::bigint as lifetime_cents,
                {$this->decimal('coalesce(r.lifetime_cents, 0)')} as lifetime_amount,
                coalesce(r.current_fiscal_year_cents, 0)::bigint as current_fiscal_year_cents,
                {$this->decimal('coalesce(r.current_fiscal_year_cents, 0)')} as current_fiscal_year_amount
            from funds f
            cross join organization
            cross join current_year
            left join raised r on r.fund_id = f.id
            SQL;
    }

    /**
     * Each campaign with what it has raised in its currency, including its
     * appeals at every level, in all and in the current fiscal year, as
     * `RevenueService::forCampaign()` totals it.
     */
    private function campaigns(): string
    {
        return <<<SQL
            with recursive tree (campaign_id, part_id) as (
                select id, id from campaigns
                union
                select tree.campaign_id, part.id
                from campaigns part
                join tree on part.parent_id = tree.part_id
            ),
            {$this->organization()},
            current_year as (
                select {$this->fiscalYear('current_date')} as fiscal_year
                from organization
            ),
            raised as (
                select
                    tree.campaign_id,
                    d.currency,
                    sum(d.amount_cents) as lifetime_cents,
                    coalesce(sum(d.amount_cents) filter (where d.fiscal_year = current_year.fiscal_year), 0) as current_fiscal_year_cents
                from tree
                join reporting_gift_designations d on d.campaign_id = tree.part_id
                cross join current_year
                group by tree.campaign_id, d.currency
            )
            select
                c.id as campaign_id,
                c.parent_id,
                c.name,
                c.code,
                c.starts_on,
                c.ends_on,
                c.goal_cents,
                {$this->decimal('c.goal_cents')} as goal_amount,
                c.archived_at is not null as is_archived,
                c.currency,
                current_year.fiscal_year as current_fiscal_year,
                coalesce(r.lifetime_cents, 0)::bigint as lifetime_cents,
                {$this->decimal('coalesce(r.lifetime_cents, 0)')} as lifetime_amount,
                coalesce(r.current_fiscal_year_cents, 0)::bigint as current_fiscal_year_cents,
                {$this->decimal('coalesce(r.current_fiscal_year_cents, 0)')} as current_fiscal_year_amount
            from campaigns c
            cross join current_year
            left join raised r on r.campaign_id = c.id and r.currency = c.currency
            SQL;
    }

    /**
     * One row for each fiscal year from the first gift to the current year,
     * as `DonorRetentionService::between()` counts the year from the one
     * before it. A donor gave in a year when their posted entries in it net
     * to more than zero in a currency; a new donor had never given before.
     *
     * Whether a donor had given before a year is read from a running total
     * of each donor's years, so the whole history is read once, not once
     * for each year.
     */
    private function retention(): string
    {
        return <<<SQL
            with {$this->organization()},
            current_year as (
                select {$this->fiscalYear('current_date')} as fiscal_year
                from organization
            ),
            year_totals as (
                select g.donor_id, g.currency, {$this->fiscalYear('g.gift_date')} as fiscal_year, sum(g.amount_cents) as cents
                from gifts g
                cross join organization
                where g.status = 'posted'
                group by 1, 2, 3
            ),
            running as (
                select
                    donor_id,
                    fiscal_year,
                    sum(cents) over donor_years as through_year,
                    lead(fiscal_year) over donor_years as next_year
                from year_totals
                window donor_years as (partition by donor_id, currency order by fiscal_year)
            ),
            gave_before as (
                select donor_id, fiscal_year + 1 as from_year, next_year as to_year
                from running
                where through_year > 0
            ),
            gave as (
                select distinct donor_id, fiscal_year
                from year_totals
                where cents > 0
            ),
            gave_again as (
                select distinct gave.donor_id, gave.fiscal_year
                from gave
                join gave_before b on b.donor_id = gave.donor_id
                    and b.from_year <= gave.fiscal_year
                    and (b.to_year is null or gave.fiscal_year <= b.to_year)
            ),
            counted as (
                select
                    gave.fiscal_year,
                    count(*) as donors,
                    count(previous.donor_id) as retained_donors,
                    count(*) - count(again.donor_id) as new_donors
                from gave
                left join gave previous on previous.donor_id = gave.donor_id and previous.fiscal_year = gave.fiscal_year - 1
                left join gave_again again on again.donor_id = gave.donor_id and again.fiscal_year = gave.fiscal_year
                group by gave.fiscal_year
            ),
            years as (
                select generate_series(min(year_totals.fiscal_year), greatest(max(year_totals.fiscal_year), max(current_year.fiscal_year))) as fiscal_year
                from year_totals
                cross join current_year
            )
            select
                years.fiscal_year,
                {$this->fiscalYearLabel('years.fiscal_year')} as fiscal_year_label,
                coalesce(this_year.donors, 0) as donors,
                coalesce(last_year.donors, 0) as previous_donors,
                coalesce(this_year.retained_donors, 0) as retained_donors,
                coalesce(this_year.new_donors, 0) as new_donors,
                coalesce(this_year.donors, 0) - coalesce(this_year.retained_donors, 0) - coalesce(this_year.new_donors, 0) as reactivated_donors,
                coalesce(last_year.donors, 0) - coalesce(this_year.retained_donors, 0) as lapsed_donors,
                round(coalesce(this_year.retained_donors, 0)::numeric / nullif(last_year.donors, 0), 4) as retention_rate
            from years
            cross join organization
            left join counted this_year on this_year.fiscal_year = years.fiscal_year
            left join counted last_year on last_year.fiscal_year = years.fiscal_year - 1
            SQL;
    }

    /**
     * The organization's settings a view needs, with the defaults
     * `OrganizationSetting` gives before setup has saved a row.
     */
    private function organization(): string
    {
        return <<<'SQL'
            organization as (
                select
                    coalesce((select fiscal_year_start_month from organization_settings order by id limit 1), 1) as start_month,
                    coalesce((select currency from organization_settings order by id limit 1), 'USD')::character(3) as currency
            )
            SQL;
    }

    /**
     * The fiscal year a date falls in, named by the calendar year it starts
     * in, as `OrganizationSettingsService::fiscalYear()` reckons it. It reads
     * `organization.start_month`.
     */
    private function fiscalYear(string $date): string
    {
        return "(extract(year from {$date})::integer - case when extract(month from {$date})::integer < organization.start_month then 1 else 0 end)";
    }

    /**
     * How a fiscal year is written in the workspace: `2026` for a calendar
     * year, `FY 2026–27` otherwise. It reads `organization.start_month`.
     */
    private function fiscalYearLabel(string $year): string
    {
        return "case when organization.start_month = 1 then ({$year})::text else 'FY ' || ({$year})::text || '–' || right((({$year}) + 1)::text, 2) end";
    }

    /**
     * An amount in cents as an exact decimal of the currency's unit.
     */
    private function decimal(string $cents): string
    {
        return "({$cents}::numeric / 100)::numeric(20, 2)";
    }

    /**
     * Joins the constituent's own primary address as `own` and, only when
     * there is none, their household's as `shared`.
     */
    private function mailingAddress(): string
    {
        return <<<'SQL'
            left join addresses own on own.constituent_id = c.id and own.is_primary
            left join addresses shared on own.id is null and shared.household_id = c.household_id and shared.is_primary
            SQL;
    }

    /**
     * The mailing address's columns, each under its name in the view.
     *
     * @param  array<string, string>  $columns
     */
    private function mailingColumns(array $columns): string
    {
        return implode(",\n", array_map(
            fn (string $column, string $name): string => "coalesce(own.{$column}, shared.{$column}) as {$name}",
            array_keys($columns),
            $columns,
        ));
    }
}
