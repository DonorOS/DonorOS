<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Testing;

/**
 * A small organization's records as Givebutter's API gives them, made by
 * hand for tests. No one in them is real.
 *
 * - Three funds, one with no ID and one whose code is longer than DonorOS
 *   keeps, and two campaigns, one inactive with a goal of nothing.
 * - Nora and Tomas Vale, a household of two: Nora with a second email
 *   address and one that is not valid, Tomas unsubscribed from mail.
 * - June Okafor, archived, in a household of her own, with a postal code
 *   and no street. Quillfeather Bakery, a company with two phone numbers.
 *   And someone who gave only an email address.
 * - Fifteen transactions. Eight are gifts: a card gift with a covered fee on
 *   the evening of December 31, a check, a gift refunded in full, a gala
 *   ticket with a donation whose value is known, another whose value is
 *   not, a gift in kind, a bank transfer, and a gift through a fundraiser.
 *   Two name no donor who can be kept. Five are no gift: a ticket alone, a
 *   free ticket, and payments that failed, were canceled, or have not
 *   arrived.
 * - A note on Nora's record, and seven activities, three of them notes.
 */
final class GivebutterRecords
{
    /**
     * Stand in for Givebutter holding every record here.
     */
    public static function install(): FakeGivebutter
    {
        $fake = FakeGivebutter::install();

        foreach (self::lists() as $list => $records) {
            $fake->with($list, $records);
        }

        return $fake;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function lists(): array
    {
        return [
            'funds' => self::funds(),
            'campaigns' => self::campaigns(),
            'households' => self::households(),
            'contacts' => self::contacts(),
            'transactions' => self::transactions(),
            ...self::activities(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function funds(): array
    {
        $fund = fn (array $values): array => ['raised' => 0, 'supporters' => 0, 'created_at' => '2023-02-01T15:00:00Z', 'updated_at' => '2023-02-01T15:00:00Z', ...$values];

        return [
            $fund(['id' => 'f11', 'code' => 'PANTRY', 'name' => 'Food Pantry']),
            $fund(['id' => 'f12', 'code' => 'BUILDING-RENOVATION-AND-REPAIR-2025', 'name' => 'Building Renovation']),
            $fund(['id' => null, 'code' => null, 'name' => 'No fund']),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function campaigns(): array
    {
        $campaign = fn (array $values): array => [
            'account_id' => 9, 'event_id' => null, 'type' => 'general', 'subtitle' => null, 'description' => '<p>Join us.</p>', 'slug' => 'join-us',
            'raised' => 0, 'donors' => 0, 'currency' => 'USD', 'public' => true, 'timezone' => 'America/New_York', 'settings' => [],
            'created_at' => '2024-01-05T15:00:00Z', 'updated_at' => '2024-01-05T15:00:00Z',
            ...$values,
        ];

        return [
            // The evening of the 30th, where the campaign is.
            $campaign(['id' => 21, 'code' => 'GALA25', 'title' => 'Harvest Gala 2025', 'type' => 'event', 'goal' => 50000, 'status' => 'active', 'end_at' => '2025-10-01T03:59:59Z']),
            $campaign(['id' => 22, 'code' => 'YEAR24', 'title' => 'Year-End 2024', 'goal' => 0, 'status' => 'inactive', 'end_at' => null]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function households(): array
    {
        $household = fn (array $values): array => ['account_id' => 9, 'envelope_name' => null, 'note' => null, 'created_at' => null, 'updated_at' => null, ...$values];

        return [
            $household(['id' => 71, 'name' => 'Vale Household', 'head_contact_id' => 1501, 'contacts' => [['id' => 1501, 'first_name' => 'Nora', 'last_name' => 'Vale'], ['id' => 1502, 'first_name' => 'Tomas', 'last_name' => 'Vale']]]),
            $household(['id' => 72, 'name' => 'Okafor Household', 'head_contact_id' => 1503, 'contacts' => [['id' => 1503, 'first_name' => 'June', 'last_name' => 'Okafor']]]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function contacts(): array
    {
        $contact = fn (array $values): array => [
            'external_id' => null, 'type' => 'individual', 'prefix' => null, 'first_name' => null, 'preferred_name' => null, 'middle_name' => null, 'last_name' => null,
            'suffix' => null, 'company' => null, 'employer' => null, 'company_name' => null, 'title' => null, 'emails' => [], 'phones' => [], 'primary_email' => null,
            'primary_phone' => null, 'note' => null, 'addresses' => [], 'primary_address' => null, 'stats' => ['total_contributions' => 0, 'recurring_contributions' => 0],
            'tags' => [], 'custom_fields' => [], 'external_ids' => [], 'is_email_subscribed' => true, 'is_phone_subscribed' => true, 'is_address_subscribed' => true,
            'address_unsubscribed_at' => null, 'archived_at' => null, 'updated_at' => '2025-06-02T12:00:00Z',
            ...$values,
        ];
        $street = [
            'id' => 31, 'address_1' => '12 Alder Court', 'address_2' => 'Apt 3', 'city' => 'Millbrook', 'state' => 'NY', 'zipcode' => '12545', 'country' => 'US',
            'type' => 'home', 'is_primary' => true, 'created_at' => null, 'updated_at' => null,
        ];

        return [
            $contact([
                'id' => 1501, 'prefix' => 'Dr.', 'first_name' => 'Nora', 'middle_name' => 'Jean', 'last_name' => 'Vale', 'employer' => 'Millbrook Clinic',
                'primary_email' => 'nora.vale@example.org', 'emails' => [['type' => 'personal', 'value' => 'nora.vale@example.org'], ['type' => 'work', 'value' => 'nvale@clinic.example'], ['type' => 'other', 'value' => 'nora at home']],
                'primary_phone' => '+15550100101', 'phones' => [['type' => 'mobile', 'value' => '+15550100101']],
                'primary_address' => $street, 'addresses' => [$street], 'note' => 'Prefers to hear about the pantry.',
                'created_at' => '2024-01-10T15:00:00Z',
            ]),
            // Not subscribed to email, which is not the same as asking for none.
            $contact([
                'id' => 1502, 'first_name' => 'Tomas', 'last_name' => 'Vale', 'primary_email' => 'tomas.vale@example.org', 'emails' => [['type' => null, 'value' => 'Tomas.Vale@example.org']],
                'primary_address' => $street, 'addresses' => [$street], 'is_email_subscribed' => false, 'is_address_subscribed' => false, 'address_unsubscribed_at' => '2025-02-01T09:00:00Z',
                'created_at' => '2024-01-10T15:00:00Z',
            ]),
            $contact([
                'id' => 1503, 'first_name' => 'June', 'last_name' => 'Okafor', 'primary_address' => [...$street, 'id' => 33, 'address_1' => '', 'address_2' => null, 'city' => '', 'zipcode' => '12590'],
                'archived_at' => '2025-05-01T10:00:00Z', 'created_at' => '2024-02-01T09:30:00Z',
            ]),
            $contact([
                'id' => 1504, 'type' => 'company', 'company_name' => 'Quillfeather Bakery', 'primary_phone' => '+15550100140',
                'phones' => [['type' => 'work', 'value' => '+15550100140'], ['type' => 'work', 'value' => '+15550100141']], 'created_at' => '2024-02-03T09:30:00Z',
            ]),
            $contact(['id' => 1505, 'primary_email' => 'someone@example.org', 'emails' => [['type' => null, 'value' => 'someone@example.org']], 'created_at' => '2024-03-01T09:30:00Z']),
        ];
    }

    /**
     * One transaction, with what its one payment holds of it.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    public static function transaction(array $values, array $items = [], array $payment = []): array
    {
        $shared = [
            'plan_id' => null, 'pledge_id' => null, 'fee' => 0, 'fee_covered' => 0, 'donated' => $values['amount'] ?? 0, 'payout' => $values['amount'] ?? 0,
            'timezone' => null, 'fair_market_value_amount' => null, 'tax_deductible_amount' => null, 'is_recurring' => false,
        ];

        return [
            ...$shared,
            'number' => '1000000001', 'campaign_code' => null, 'campaign_id' => null, 'campaign_title' => null, 'team_id' => null, 'member_id' => null, 'member_name' => null, 'fund_id' => null,
            'fund_code' => null, 'contact_id' => null, 'first_name' => null, 'last_name' => null, 'company_name' => null, 'company' => null, 'email' => null, 'phone' => null,
            'address' => null, 'status' => 'succeeded', 'payment_method' => null, 'method' => 'card', 'is_offline' => false, 'check_number' => null, 'check_deposited_at' => null,
            'internal_note' => null, 'currency' => 'USD', 'giving_space' => null, 'dedication' => null, 'custom_fields' => [], 'payout_id' => null,
            'updated_at' => '2025-06-02T12:00:00Z',
            ...$values,
            'transactions' => [[
                ...array_intersect_key([...$shared, ...$values], ['amount' => true, ...$shared]),
                'id' => $values['id'], 'captured' => true, 'captured_at' => $values['transacted_at'] ?? null, 'refunded' => false, 'refunded_at' => null,
                'line_items' => $items,
                ...$payment,
            ]],
        ];
    }

    /**
     * One line of a transaction.
     *
     * @return array<string, mixed>
     */
    public static function item(string $kind, string $total, string $description = 'Donation'): array
    {
        return [
            'type' => $kind, 'subtype' => $kind, 'description' => $description, 'quantity' => 1, 'price' => FakeGivebutter::number($total), 'discount' => 0,
            'total' => FakeGivebutter::number($total), 'created_at' => '2025-01-01T00:00:00Z', 'updated_at' => '2025-01-01T00:00:00Z',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function transactions(): array
    {
        $number = FakeGivebutter::number(...);

        return [
            // Given at half past nine on the evening of December 31, in New York.
            self::transaction([
                'id' => 'tNora1', 'contact_id' => 1501, 'amount' => $number('100.00'), 'fee' => $number('3.20'), 'fee_covered' => $number('3.20'), 'campaign_id' => 22, 'fund_id' => 'f11',
                'transacted_at' => '2025-01-01T02:30:00Z', 'timezone' => 'America/New_York', 'created_at' => '2025-01-01T02:30:00Z',
                // What Givebutter may hold of a card, which must never reach DonorOS.
                'payment_method' => 'Visa ending 4242',
            ], [self::item('donation', '100.00'), self::item('fee', '3.20', 'Covered fee')]),
            // Entered by staff, with a date and no time of day.
            self::transaction([
                'id' => 'tTomas1', 'contact_id' => 1502, 'amount' => $number('250.5'), 'method' => 'check', 'check_number' => '1042', 'is_offline' => true, 'fund_id' => 'f12',
                'internal_note' => 'Handed over at the pantry.', 'transacted_at' => '2025-03-10T00:00:00Z', 'timezone' => 'America/New_York', 'created_at' => '2025-03-12T14:00:00Z',
            ], [self::item('donation', '250.50')]),
            self::transaction([
                'id' => 'tNora2', 'contact_id' => 1501, 'amount' => $number('75'), 'method' => 'digital_wallet', 'fund_id' => 'f11',
                'transacted_at' => '2025-04-01T15:00:00Z', 'created_at' => '2025-04-01T15:00:00Z',
            ], [self::item('donation', '75')], ['refunded' => true, 'refunded_at' => '2025-04-03T18:00:00Z']),
            // A gala ticket and a donation: Givebutter knows what the evening was worth.
            self::transaction([
                'id' => 'tJune1', 'contact_id' => 1503, 'amount' => $number('150.00'), 'campaign_id' => 21, 'fund_id' => 'f11', 'fair_market_value_amount' => '40.00', 'tax_deductible_amount' => '110.00',
                'transacted_at' => '2025-05-01T15:00:00Z', 'created_at' => '2025-05-01T15:00:00Z',
            ], [self::item('ticket', '100.00', 'Gala seat'), self::item('donation', '50.00')]),
            // Another, for which no one said what it was worth.
            self::transaction([
                'id' => 'tJune2', 'contact_id' => 1503, 'amount' => $number('125.00'), 'campaign_id' => 21,
                'transacted_at' => '2025-05-02T15:00:00Z', 'created_at' => '2025-05-02T15:00:00Z',
            ], [self::item('ticket', '100.00', 'Gala seat'), self::item('donation', '25.00')]),
            self::transaction([
                'id' => 'tTomas2', 'contact_id' => 1502, 'amount' => $number('60.00'), 'campaign_id' => 21,
                'transacted_at' => '2025-05-02T15:00:00Z', 'created_at' => '2025-05-02T15:00:00Z',
            ], [self::item('ticket', '60.00', 'Gala seat')]),
            self::transaction([
                'id' => 'tTomas3', 'contact_id' => 1502, 'amount' => $number('0'), 'method' => 'none', 'campaign_id' => 21,
                'transacted_at' => '2025-05-02T15:00:00Z', 'created_at' => '2025-05-02T15:00:00Z',
            ], [self::item('ticket', '0', 'Free seat')]),
            self::transaction([
                'id' => 'tBakery1', 'contact_id' => 1504, 'amount' => $number('1.25E3'), 'method' => 'in-kind', 'is_offline' => true, 'fund_id' => 'f11', 'fair_market_value_amount' => '1250.00',
                'internal_note' => 'Ten trays of bread.', 'transacted_at' => '2025-05-05T00:00:00Z', 'created_at' => '2025-05-06T15:00:00Z',
            ], [self::item('donation', '1250.00')]),
            self::transaction([
                'id' => 'tBakery2', 'contact_id' => 1504, 'amount' => $number('5000.00'), 'method' => 'ach', 'fund_id' => 'f12', 'plan_id' => 'p1',
                'transacted_at' => '2025-05-07T15:00:00Z', 'created_at' => '2025-05-07T15:00:00Z',
            ], [self::item('donation', '5000.00')]),
            // Given on Nora's fundraising page, whose owner Givebutter names and does not tie to a contact.
            self::transaction([
                'id' => 'tTomas4', 'contact_id' => 1502, 'amount' => $number('40.00'), 'method' => 'terminal', 'member_id' => 81, 'member_name' => 'Nora Vale', 'campaign_id' => 21,
                'transacted_at' => '2025-05-08T15:00:00Z', 'created_at' => '2025-05-08T15:00:00Z',
            ], [self::item('donation', '40.00')]),
            self::transaction([
                'id' => 'tGuest1', 'first_name' => 'Ida', 'last_name' => 'Marlowe', 'email' => 'ida.marlowe@example.org', 'amount' => $number('20.00'), 'method' => 'venmo',
                'transacted_at' => '2025-05-09T15:00:00Z', 'created_at' => '2025-05-09T15:00:00Z',
            ], [self::item('donation', '20.00')]),
            self::transaction([
                'id' => 'tNameless1', 'contact_id' => 1505, 'amount' => $number('15.00'),
                'transacted_at' => '2025-05-10T15:00:00Z', 'created_at' => '2025-05-10T15:00:00Z',
            ], [self::item('donation', '15.00')]),
            self::transaction(['id' => 'tFailed1', 'contact_id' => 1501, 'amount' => $number('30.00'), 'status' => 'failed', 'transacted_at' => '2025-05-11T15:00:00Z', 'created_at' => '2025-05-11T15:00:00Z'], [], ['captured' => false]),
            self::transaction(['id' => 'tCanceled1', 'contact_id' => 1501, 'amount' => $number('30.00'), 'status' => 'canceled', 'transacted_at' => '2025-05-12T15:00:00Z', 'created_at' => '2025-05-12T15:00:00Z'], [], ['captured' => false]),
            self::transaction(['id' => 'tPending1', 'contact_id' => 1501, 'amount' => $number('30.00'), 'status' => 'authorized', 'transacted_at' => '2025-05-13T15:00:00Z', 'created_at' => '2025-05-13T15:00:00Z'], [], ['captured' => false]),
        ];
    }

    /**
     * One activity in a contact's feed.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function activity(array $values): array
    {
        return ['source' => 'user', 'data' => null, 'resource' => null, 'resource_type' => null, 'created_at' => $values['occurred_at'] ?? null, 'updated_at' => $values['occurred_at'] ?? null, ...$values];
    }

    /**
     * The activities of each contact that has any, under `activities:` and
     * the contact's ID.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function activities(): array
    {
        $ana = ['id' => 3, 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'email' => 'ana@staff.example'];

        return [
            'activities:1501' => [
                self::activity(['id' => 904, 'type' => 'email', 'resource_type' => 'message', 'resource' => ['id' => 'm1', 'subject' => 'May news', 'body' => 'A newsletter about the pantry.'], 'occurred_at' => '2025-05-20T09:00:00Z']),
                self::activity(['id' => 903, 'type' => 'soft_credited', 'resource_type' => 'soft_credit', 'resource' => ['id' => 's1'], 'occurred_at' => '2025-05-08T15:00:00Z']),
                self::activity(['id' => 902, 'type' => 'transaction.succeeded', 'resource_type' => 'transaction', 'resource' => ['id' => 'tNora1'], 'occurred_at' => '2025-01-01T02:30:00Z']),
                self::activity(['id' => 901, 'type' => 'note', 'data' => ['subject' => 'Pantry tour', 'note' => 'Nora brought a friend.'], 'created_by' => $ana, 'occurred_at' => '2024-11-02T15:00:00Z']),
            ],
            'activities:1502' => [
                self::activity(['id' => 912, 'type' => 'sms', 'data' => 'Confirmed two seats.', 'occurred_at' => '2025-04-20T09:00:00Z']),
                self::activity(['id' => 911, 'type' => 'note', 'data' => '', 'created_by' => $ana, 'occurred_at' => '2025-04-19T09:00:00Z']),
            ],
            'activities:1504' => [
                self::activity(['id' => 921, 'type' => 'phone_call', 'data' => ['subject' => null, 'note' => 'Bread every Friday.'], 'created_by' => $ana, 'occurred_at' => '2025-05-04T15:00:00Z']),
            ],
        ];
    }
}
