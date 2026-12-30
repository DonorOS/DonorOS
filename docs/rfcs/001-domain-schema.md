# RFC 001: Core domain schema and gift ledger

| | |
| --- | --- |
| Status | Accepted. Every recommendation was adopted, and the schema is implemented. |
| Date | 2026-12-12 |
| Scope | Version 1 schema: constituents, households, gifts, credit, commitments, receipts, giving pages, users and roles, imports, and supporting records |

## Summary

This RFC defines the version 1 data model for DonorOS. The migrations, models, factories, and actions in the repository implement it.

The main choices:

- People and organizations are **constituents**. **Households** group individuals and hold the shared address and salutations. Two spouses are always two constituents.
- A **gift** is a ledger entry. It can be edited while it is a draft and is frozen once posted. A correction reverses the entry and, where needed, records a new one.
- Every gift is split into one or more **designations** whose amounts total the gift amount. The posting action checks this, and PostgreSQL checks it again.
- The legal donor holds the **hard credit**. **Soft credits** are separate rows that never enter revenue or tax receipts.
- PostgreSQL is the system of record and enforces the financial rules in the database. SQLite runs the same schema without those guards, for fast local tests.

Five choices are hard to change once data exists and were settled before implementation. They are recorded under [Decisions](#decisions).

## Scope

In scope: the tables, constraints, indexes, relationships, and reporting rules for the areas above.

Out of scope for version 1: event ticketing, volunteer scheduling, grant pipelines, and email campaigns. Items that belong to version 1 but to a later design are listed under [Deferred](#deferred).

## Conventions

These apply to every table in this RFC.

- **One organization per database.** There is no tenant column. See decision 5.
- **Keys.** Each table has a `bigint` identity primary key named `id`, and foreign keys are `bigint` with a declared constraint. See decision 1. PostgreSQL does not index foreign key columns automatically, so each index is listed.
- **Standard columns.** Every table has `id`, `created_at`, and `updated_at` unless stated otherwise. They are not repeated in the tables below.
- **Money.** Amounts are `bigint` cents. The ISO 4217 code is a `char(3)` column named `currency`, default `USD`, on the row that owns the amount: gifts, pledges, recurring plans, batches, campaigns, and receipts. Designations and soft credits are denominated in their gift's currency and have no currency column, so a child row cannot disagree with its gift. Reports group by currency. Version 1 does not convert between currencies.
- **Dates and times.** A moment in time is `timestamptz` and is stored in UTC. Laravel writes timestamps without an offset, so the `pgsql` connection pins its session time zone to UTC. A business date, such as `gift_date`, is a `date` in the organization's own time zone. A gift's tax year therefore never depends on a time zone conversion.
- **Enums.** A fixed set of values is a `varchar` column with a `CHECK` listing the values, written with the schema builder's `enum()`, and a backed enum in `App\Enums`. Native PostgreSQL enum types are not used: they are harder to change and SQLite has none. Columns of this kind are shown below with the type `enum`.
- **Removal.** Records are archived with `archived_at`, not soft deleted. A record that financial history refers to cannot be deleted. See decision 4.
- **Attribution.** Columns such as `created_by` and `posted_by` refer to `users.id` with `ON DELETE RESTRICT`. They are null when the system created the row, for example from a gateway webhook or an import.
- **Custom data.** Tables that accept organization-defined fields have `custom_fields jsonb NOT NULL DEFAULT '{}'`.

## Patterns in established systems

The design draws on the published data models and API schemas of several widely used nonprofit CRMs, from small-office products to enterprise platforms, and on IRS guidance for acknowledging contributions.

| Area | What established systems do | What this design does |
| --- | --- | --- |
| Households | Three models are in use: one donor record that also holds a spouse; a household record that is the donor, with people inside it; and person records that are the donors, grouped by a household created automatically or on request. | Person records are the donors. Every individual belongs to a household. |
| Splits | One payment is divided into designation rows that must total the payment. Fund, campaign, and appeal are recorded per designation. | The same. |
| Soft credits | Separate rows with an amount and a role, each capped at the gift amount. Some systems create them automatically for household members. | Explicit rows only. Household recognition is derived from membership. |
| Corrections | Approaches range from editing a gift in place and flagging it as refunded, to append-only ledgers in which a posted entry is locked and every change is a new entry. | Append-only. |
| Commitments | Pledges and recurring schedules are kept apart from the payments that fulfil them and linked by reference. | The same. |
| Batches | Gifts are staged in a batch with an expected count and total, checked before the batch is committed. | The same. |
| External identifiers | A reference row holds a source name and that source's identifier. | The same. |

## Schema overview

Twenty-eight tables in five groups:

| Group | Tables |
| --- | --- |
| Identity | `households`, `constituents`, `email_addresses`, `phone_numbers`, `addresses`, `affiliations`, `constituent_connections`, `constituent_match_keys`, `duplicate_dismissals` |
| Ledger | `funds`, `campaigns`, `gifts`, `gift_designations`, `soft_credits`, `gift_tributes` |
| Commitments | `pledges`, `recurring_plans`, `gift_batches` |
| Records | `receipts`, `gift_receipt`, `receipt_runs`, `number_sequences`, `interactions` |
| Supporting | `tags`, `taggables`, `custom_field_definitions`, `external_references`, `organization_settings`, `payment_webhook_events` |

### People

```mermaid
erDiagram
    households |o--|{ constituents : "groups individuals"
    households |o--o{ addresses : "shared address"
    constituents |o--o{ addresses : "own address"
    constituents ||--o{ email_addresses : has
    constituents ||--o{ phone_numbers : has
    constituents ||--o{ affiliations : "as individual"
    constituents ||--o{ affiliations : "as organization"
    constituents ||--o{ constituent_connections : "from one person"
    constituents ||--o{ constituent_connections : "to another"
    constituents |o--o{ interactions : about
    households |o--o{ interactions : about
    tags ||--o{ taggables : "applied through"

    households {
        bigint id PK
        string name
        string formal_salutation
        string informal_salutation
    }
    constituents {
        bigint id PK
        string type "individual or organization"
        bigint household_id FK
        string household_role
        string display_name
    }
    addresses {
        bigint id PK
        bigint household_id FK
        bigint constituent_id FK
        boolean is_primary
    }
    affiliations {
        bigint id PK
        bigint constituent_id FK
        bigint organization_id FK
        string role
    }
    constituent_connections {
        bigint id PK
        bigint from_constituent_id FK
        bigint to_constituent_id FK
        string type
    }
```

### Giving

```mermaid
erDiagram
    constituents ||--o{ gifts : "donor (hard credit)"
    gifts ||--|{ gift_designations : "split into"
    funds ||--o{ gift_designations : receives
    campaigns |o--o{ gift_designations : "attributed to"
    campaigns |o--o{ campaigns : "parent of"
    gifts ||--o{ soft_credits : recognizes
    constituents ||--o{ soft_credits : "credited to"
    gifts ||--o| gift_tributes : honors
    gifts |o--o{ gifts : "reversed or replaced by"
    gift_batches |o--o{ gifts : contains
    pledges |o--o{ gifts : "paid by"
    recurring_plans |o--o{ gifts : generates
    constituents ||--o{ pledges : commits
    constituents ||--o{ recurring_plans : commits
    receipts ||--|{ gift_receipt : covers
    gifts ||--o{ gift_receipt : "receipted on"
    constituents |o--o{ receipts : "issued to"
    households |o--o{ receipts : "issued to"

    gifts {
        bigint id PK
        string entry_type "gift or reversal"
        string status "draft or posted"
        bigint donor_id FK
        date gift_date
        bigint amount_cents
        char currency
        bigint fair_market_value_cents
        bigint tax_deductible_cents
        bigint reverses_gift_id FK
        bigint replaces_gift_id FK
    }
    gift_designations {
        bigint id PK
        bigint gift_id FK
        bigint fund_id FK
        bigint campaign_id FK
        bigint amount_cents
    }
    soft_credits {
        bigint id PK
        bigint gift_id FK
        bigint constituent_id FK
        string type
        bigint amount_cents
    }
```

Not drawn: gift interactions, attribution links to `users`, receipt runs and their recipients, giving pages, import runs and their rows, the default fund and campaign on pledges, recurring plans, batches, and the organization's settings, and the tables without foreign keys (`custom_field_definitions`, `external_references`, `number_sequences`, `payment_webhook_events`).

## 1. Constituents and households

### Rationale

**One table for people and organizations.** A gift, pledge, soft credit, or affiliation refers to a constituent through one foreign key, whether the donor is a person, a company, or a foundation. The columns that differ by type are few, and a `CHECK` keeps each type to its own. Separate tables would turn every one of those references into a polymorphic pair without a foreign key.

**Households are a separate record.** A household is the unit that receives mail and recognition. A person is the unit that gives and is receipted. Each individual carries `household_id` and `household_role`, so spouses are two constituents in one household and never share a record.

**Membership is current, not historical.** Household totals follow the people who are in the household now. When someone leaves, their gifts leave with them. What was sent to a household in the past is kept in the receipt snapshots, not reconstructed from membership.

**Salutations are stored on the household.** `name`, `formal_salutation`, and `informal_salutation` are generated from the members and regenerated when membership or a member's name changes. Setting `has_custom_naming` stops regeneration so that a hand-written salutation is kept.

**Individual and household views.** The workspace switches between a person and their household with one control. The switch changes a query scope and nothing else: the individual view filters gifts on one `donor_id`, the household view on the household's members. Nothing is stored for it, so the two views cannot disagree.

**Contact points.** Email addresses and phone numbers belong to a person. A postal address belongs to a household or to a constituent, never both. Household mail uses the household's primary address. Mail to one constituent uses that constituent's own primary address if there is one, and the household's otherwise. Organizations own their addresses directly.

**Consent flags are columns.** Every mailing, call list, and receipt run filters on them, so they sit on the constituent row as booleans. `is_deceased` is kept apart from consent: it removes a person from generated salutations and mailings while their gifts stay in the household's history.

**Duplicates are merged through the ledger.** Merging moves everything that can be edited to the record that is kept: contact points, affiliations, connections, soft credits, pledges, recurring plans, receipts, interactions, tags, and external references. A posted gift cannot be edited, so what remains of it is reversed and a replacement is recorded for the surviving donor. Totals do not change. A duplicate that leaves ledger entries behind is archived, and one that leaves none is deleted.

**Affiliations link a person to an organization.** A board seat, a job, or an advisory role over a donor-advised fund is one row with a role and optional dates. This is what ties corporate and foundation giving back to people, and it supplies the suggested soft credit when a gift arrives from the organization. An affiliation is current until it has an end date, and one that has ended stays as history. A person holds a role at an organization once at a time, and may return to it. An organization has at most one primary contact, whose affiliation is current. Naming another replaces them.

**A suggested soft credit is offered and never added.** When the donor of a gift is an organization with a current advisor to a donor-advised fund, the form for one gift offers to credit that advisor. A person takes the suggestion or leaves it. Nothing is suggested in a batch's entry row, which is kept to what is keyed for every gift, or in an import or on a giving page, where no one is asked, and no affiliation or connection creates a credit by itself.

**Connections link one person to another.** A donor's sister, a grown child in a household of their own, a friend, and whoever introduced a donor are worth knowing, and a household cannot say them. A connection is one row between two people on file, with a type and a few words. It is read from both sides: the parent's profile says child, and the child's says parent. It is a fact to know someone by, and nothing more. No giving is added up through one, no credit follows from one, and no mail is addressed by one. Spouses have no type, because a couple shares a household, and that is what names and addresses them together. A connection has no dates and no status: one that no longer holds is removed. Someone who is not on file is named in a note, not in a connection.

**Two tables, and not one table of relationships.** An affiliation has a role at an organization, a title, dates, and a primary contact, and only ever joins a person to an organization. A connection has none of these. One table for both would leave most columns empty on most rows, and the rules each kind keeps would have to be conditional on its type. A household is neither: it is a membership that giving, mail, and statements depend on.

### `households`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `name` | `varchar(255)` | no | | List label, such as "Morales Household" |
| `formal_salutation` | `varchar(255)` | no | | Such as "Dr. & Mrs. David Morales" |
| `informal_salutation` | `varchar(255)` | no | | Such as "Elena & David" |
| `has_custom_naming` | `boolean` | no | `false` | When true, the three names are not regenerated |
| `custom_fields` | `jsonb` | no | `'{}'` | |

### `constituents`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `type` | `enum` | no | | `individual`, `organization` |
| `household_id` | `bigint` | yes | | FK `households`, restrict. Set for individuals only |
| `household_role` | `enum` | yes | | `primary`, `spouse`, `child`, `other`. Set for individuals only |
| `prefix` | `varchar(32)` | yes | | Individuals |
| `first_name` | `varchar(100)` | yes | | Individuals |
| `middle_name` | `varchar(100)` | yes | | Individuals |
| `last_name` | `varchar(100)` | yes | | Individuals |
| `suffix` | `varchar(32)` | yes | | Individuals |
| `preferred_name` | `varchar(100)` | yes | | Used in informal salutations |
| `organization_name` | `varchar(255)` | yes | | Organizations |
| `display_name` | `varchar(255)` | no | | "Elena Morales" or the organization name. Set when the record is saved |
| `sort_name` | `varchar(255)` | no | | "Morales, Elena" or the organization name |
| `is_deceased` | `boolean` | no | `false` | |
| `do_not_email` | `boolean` | no | `false` | No email of any kind |
| `do_not_mail` | `boolean` | no | `false` | No postal mail |
| `do_not_call` | `boolean` | no | `false` | No phone calls |
| `email_receipts_only` | `boolean` | no | `false` | Email is limited to receipts and acknowledgments |
| `anonymous_donor` | `boolean` | no | `false` | Name is withheld from recognition lists. Default for `gifts.is_anonymous` |
| `custom_fields` | `jsonb` | no | `'{}'` | |
| `archived_at` | `timestamptz` | yes | | Null means active |

- Check `constituents_type_shape`: an individual has a household, a household role, a first or last name, and no organization name. An organization has an organization name and none of the others.
- Indexes: `(household_id)`; `(sort_name)`; `(lower(organization_name))`, by which an import finds an organization by its name; unique `(household_id) WHERE household_role = 'primary'`, which allows one primary member per household; GIN on `custom_fields` (PostgreSQL).

### `email_addresses`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, cascade |
| `email` | `varchar(255)` | no | | Stored in lower case |
| `type` | `enum` | no | `personal` | `personal`, `work`, `other` |
| `is_primary` | `boolean` | no | `false` | |

- Check: `email = lower(email)`.
- Indexes: unique `(constituent_id, email)`; `(email)` for matching incoming gifts to people; unique `(constituent_id) WHERE is_primary`.

The same address may belong to two constituents, as when spouses share one.

### `phone_numbers`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, cascade |
| `number` | `varchar(32)` | no | | E.164 format |
| `extension` | `varchar(16)` | yes | | |
| `type` | `enum` | no | `mobile` | `mobile`, `home`, `work`, `other` |
| `is_primary` | `boolean` | no | `false` | |

- Indexes: `(constituent_id)`; `(number)`; unique `(constituent_id) WHERE is_primary`.

### `addresses`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `household_id` | `bigint` | yes | | FK `households`, cascade |
| `constituent_id` | `bigint` | yes | | FK `constituents`, cascade |
| `type` | `enum` | no | `home` | `home`, `work`, `seasonal`, `other` |
| `line1` | `varchar(255)` | no | | |
| `line2` | `varchar(255)` | yes | | |
| `city` | `varchar(120)` | yes | | |
| `region` | `varchar(64)` | yes | | State or province code |
| `postal_code` | `varchar(20)` | yes | | |
| `country` | `char(2)` | no | `US` | ISO 3166-1 alpha-2 |
| `is_primary` | `boolean` | no | `false` | |

- Checks: exactly one of `household_id` and `constituent_id` is set; `country` is two upper-case letters.
- Indexes: `(household_id)`; `(constituent_id)`; `(postal_code)`; unique `(household_id) WHERE is_primary AND household_id IS NOT NULL`; unique `(constituent_id) WHERE is_primary AND constituent_id IS NOT NULL`.

Two nullable foreign keys are used instead of a polymorphic pair so that both owners keep real constraints.

### `affiliations`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, cascade. The individual |
| `organization_id` | `bigint` | no | | FK `constituents`, cascade. The organization |
| `role` | `enum` | no | | `board_member`, `employee`, `daf_advisor`, `owner`, `contact`, `other` |
| `title` | `varchar(255)` | yes | | Job title, board office, or the name of the advised fund |
| `is_primary_contact` | `boolean` | no | `false` | The person to address the organization's mail to |
| `started_on` | `date` | yes | | |
| `ended_on` | `date` | yes | | Null while current. The last day, which is never later than the day it is entered |

- Checks: the two constituents differ; `ended_on` is not before `started_on`; one that has ended is not the primary contact.
- Indexes: unique `(constituent_id, organization_id, role) WHERE ended_on IS NULL`; unique `(organization_id) WHERE is_primary_contact`; `(constituent_id)`; `(organization_id)`.

The database cannot check that `constituent_id` is an individual and `organization_id` an organization without extra columns, so the action that saves an affiliation does. It also refuses someone who has died as a primary contact.

### `constituent_connections`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `from_constituent_id` | `bigint` | no | | FK `constituents`, cascade. The parent, or who made the introduction |
| `to_constituent_id` | `bigint` | no | | FK `constituents`, cascade. The child, or who was introduced |
| `type` | `enum` | no | | `parent_child`, `sibling`, `family`, `friend`, `introduction` |
| `description` | `varchar(255)` | yes | | A few words, such as "Stepmother" or "Met on the gala committee" |

- Check: the two constituents differ.
- Indexes: unique `(least(from_constituent_id, to_constituent_id), greatest(from_constituent_id, to_constituent_id), type)`, which allows two people one connection of a type whichever is named first; `(from_constituent_id)`; `(to_constituent_id)`.

Siblings, other family, and friends have no direction, and either order means the same. Both constituents are individuals, which the action that saves a connection checks.

### `constituent_match_keys`

What a constituent's name and contact details come to once differences of spelling, spacing, and punctuation are set aside. The keys are kept so that two records for one person are found by comparing an indexed column, however many constituents there are.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, cascade |
| `kind` | `varchar(24)` | no | | What the key is made from, as listed below |
| `key` | `varchar(191)` | no | | The value as it is compared. One that is longer than the column is kept as its SHA-256 hash |

- Check `constituent_match_keys_kind_known`: `kind` is one of the kinds below.
- Indexes: unique `(constituent_id, kind, key)`; `(kind, key)`.

| Kind | Made from |
| --- | --- |
| `email` | An email address |
| `phone` | The digits of a phone number, without the leading 1 of an eleven-digit number |
| `email_name` | The name and an email address |
| `phone_name` | The name and a phone number |
| `name_postal` | The name and the first five letters and digits of a postal code |
| `name_street` | The name and the first line of an address, with street types and directions abbreviated one way and the unit left out |
| `phonetic` | The last name's Soundex code, the first initial, and the postal code. Individuals only |

The name is the first and last name, or the organization's name, in lower case with only its letters and digits. A constituent has a key for each email address, phone number, and address on file. An individual's addresses include the household's.

A last name's Soundex code is its first letter and a digit for each of the next three consonant sounds, with consonants that sound alike sharing a digit: "Smyth" and "Smith" are both `S530`. The first letter is kept as it is, so two last names that begin differently never share a code, however alike they end.

The table is derived. Every row can be worked out again from the tables above, nothing refers to one, and it has no timestamps. The keys are computed in PHP, so both database engines hold the same values. `MatchKeyService` works out the Soundex code itself, with no function of the language's, so that a stored key does not change when PHP does. Each action that changes a name, an email address, a phone number, an address, or who belongs to a household writes the keys of the constituents it touched again, in its own transaction. An installation that had constituents before this table existed builds their keys once, on the queue, a slice at a time: `organization_settings.match_keys_cursor` says where that stands and `match_keys_built_at` when it finished.

The import's matching (section 9) compares names and postal codes by the same rules.

### `duplicate_dismissals`

Two constituents that a person has compared and found to be different.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, cascade. The lower id of the two |
| `other_constituent_id` | `bigint` | no | | FK `constituents`, cascade |
| `dismissed_by` | `bigint` | yes | | FK `users`, restrict |

- Check `duplicate_dismissals_ordered`: `constituent_id < other_constituent_id`, so a pair is recorded one way round.
- Indexes: unique `(constituent_id, other_constituent_id)`; `(other_constituent_id)`.

### Finding duplicates

Two constituents in use are a pair to review when they are of the same type, share a match key, and have not been dismissed.

| Confidence | The pair shares |
| --- | --- |
| Likely | An `email_name`, `phone_name`, or `name_street` key |
| Possible | A `name_postal` key, or a `phonetic`, `email`, or `phone` key between constituents who do not belong to one household |

A pair that shares keys of both kinds is likely. Members of a household often share an email address or a phone number, and a parent and a child often share a surname and a first initial. None of these alone makes two of them a pair. A key that more than twenty constituents share, such as an office's main number, says nothing about any two of them and is left out.

Nothing is merged without a person. A pair is shown side by side, and a person either merges it through `MergeConstituentsAction` or records that the two are different, which is a row in `duplicate_dismissals`. Merging removes or archives one of the two, and an archived constituent is never paired.

## 2. Gift ledger and split designations

### How a gift is recorded

1. A gift is created as a **draft** with its designations. Drafts can be edited and deleted freely. They appear in no report.
2. **Posting** makes the gift part of the ledger. The posting action locks the row, confirms that the designations total the gift amount, and sets `status = 'posted'` with `posted_at` and `posted_by`.
3. A posted gift is never edited or deleted.

Gifts from a gateway webhook or an import follow the same two steps inside one transaction.

### What is frozen at posting

| Frozen | Editable after posting |
| --- | --- |
| Donor, gift date, amount, currency, benefit value, deductible amount, payment method and identifiers, batch, every designation's fund and amount, and the memo of a reversal | Pledge and recurring plan links, the anonymity flag, custom fields, the memo of a gift, each designation's campaign, soft credits, tribute details, tags, and interactions |

The frozen set is everything that reaches the accounting system or a tax receipt, with the explanation recorded on a correction. The editable set is fundraising attribution and recognition. Recoding a gift to another appeal or adding a missed soft credit is routine work and has no accounting effect, so it does not require a correction.

### Corrections: reverse and rebook

A change to a frozen value is recorded as new entries in the same table. A **reversal** is an entry with negative amounts that points at the entry it reverses.

| Situation | Entries added | Date on the reversal |
| --- | --- | --- |
| A frozen value was entered wrongly | A full reversal with reason `entry_error`, then a new gift that `replaces` the original | The original gift date |
| The gift should not exist, such as a duplicate | A full reversal with reason `entry_error` | The original gift date |
| Refund, full or partial | A reversal for the refunded amount with reason `refund` | The refund date |
| Returned payment or chargeback | A full reversal with reason `returned_payment` or `chargeback` | The date it was reported |

An entry error is dated back to the original gift because the original was never true. A refund is dated when the money left because both events happened.

Example: a 50.00 cash gift is keyed as 500.00 and posted.

| `id` | `entry_type` | `gift_date` | `amount_cents` | Link |
| --- | --- | --- | --- | --- |
| 5 | `gift` | 2026-06-01 | 50000 | |
| 6 | `reversal` | 2026-06-01 | -50000 | `reverses_gift_id = 5`, reason `entry_error` |
| 7 | `gift` | 2026-06-01 | 5000 | `replaces_gift_id = 5` |

The three rows sum to 5000. The donor's history shows one 50.00 gift with its correction behind it. The accounting export for the period in which rows 6 and 7 were posted carries -500.00 and +50.00, and the period in which row 5 was exported is untouched.

A reversal copies the original's designations, soft credits, and pledge link with negated amounts, in proportion for a partial refund. Fund totals, recognition totals, and pledge balances therefore net out with the same sums used everywhere else. The reversing action locks the original and refuses to reverse more than remains.

### Why this pattern

- **One table, one rule.** Every report is a sum over posted rows. There is no second table of adjustments to remember to join.
- **It is what an auditor expects.** An entry is never altered. Each correction is a dated, attributed entry linked to the one it corrects, with a reason and a memo.
- **Closed periods stay closed.** An exported entry never changes, so a correction always lands in the period in which it is posted.

Two alternatives were set aside. Editing a gift in place and keeping an audit log leaves the books dependent on the log being complete and makes past exports unrepeatable. A separate table of ledger lines beneath a mutable gift header is the stricter accounting model, but it doubles the tables and puts a join in every report.

### Two dates

`gift_date` is the date the donor gave. It drives the donor's history and tax year. `posted_at` is the moment the entry became permanent. It decides which accounting export the entry belongs to. Period locking, an explicit accounting date, and the export format are deferred.

### `funds`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `name` | `varchar(255)` | no | | Unique |
| `code` | `varchar(32)` | yes | | Short code for data entry. Unique |
| `gl_code` | `varchar(64)` | yes | | Account code in the accounting system |
| `restriction` | `enum` | no | `unrestricted` | `unrestricted`, `restricted` |
| `description` | `text` | yes | | |
| `is_public` | `boolean` | no | `false` | Whether donors may choose the fund on a giving page |
| `archived_at` | `timestamptz` | yes | | The active flag. Null means active |

An archived fund stays on its gifts and in reports and is no longer offered for new gifts. A fund is offered to the public only when it is marked public and is not archived (section 7).

### `campaigns`

Campaigns and appeals are one table with an optional parent. An appeal is a campaign with a parent, such as "Spring Appeal" under "Annual Fund 2026". A campaign's total includes its descendants.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `parent_id` | `bigint` | yes | | FK `campaigns`, restrict |
| `name` | `varchar(255)` | no | | |
| `code` | `varchar(32)` | yes | | Unique |
| `starts_on` | `date` | yes | | |
| `ends_on` | `date` | yes | | |
| `goal_cents` | `bigint` | yes | | |
| `currency` | `char(3)` | no | `USD` | |
| `description` | `text` | yes | | |
| `archived_at` | `timestamptz` | yes | | Null means active |

- Checks: a campaign is not its own parent; `ends_on` is not before `starts_on`; `goal_cents` is positive when set.
- Index: `(parent_id)`.

Funds and campaigns are written through `ManageFundsAction` and `ManageCampaignsAction`, by the workspace, by setup, and by an import alike. A fund's name and code, and a campaign's code, are compared without their case. The action that saves a campaign rejects a parent that would create a cycle.

### `gifts`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `entry_type` | `enum` | no | `gift` | `gift`, `reversal` |
| `status` | `enum` | no | `draft` | `draft`, `posted` |
| `donor_id` | `bigint` | no | | FK `constituents`, restrict. The legal donor |
| `gift_date` | `date` | no | | |
| `amount_cents` | `bigint` | no | | Positive for a gift, negative for a reversal |
| `currency` | `char(3)` | no | `USD` | |
| `fair_market_value_cents` | `bigint` | no | `0` | Fair market value of goods or services the donor received in return |
| `tax_deductible_cents` | `bigint` | no | | See below |
| `payment_method` | `enum` | no | | `card`, `ach`, `check`, `cash`, `daf`, `stock`, `in_kind`, `other` |
| `check_number` | `varchar(32)` | yes | | |
| `check_date` | `date` | yes | | |
| `processor` | `varchar(32)` | yes | | Such as `stripe` |
| `processor_payment_id` | `varchar(255)` | yes | | The processor's payment or refund identifier |
| `asset_description` | `text` | yes | | Required for `stock` and `in_kind` |
| `memo` | `text` | yes | | Internal note, editable after posting. On a reversal, the explanation, frozen with the entry |
| `is_anonymous` | `boolean` | no | `false` | Editable after posting |
| `batch_id` | `bigint` | yes | | FK `gift_batches`, restrict |
| `pledge_id` | `bigint` | yes | | FK `pledges`, restrict. Editable after posting |
| `recurring_plan_id` | `bigint` | yes | | FK `recurring_plans`, restrict. Editable after posting |
| `giving_page_id` | `bigint` | yes | | FK `giving_pages`, restrict. The giving page the gift was made on |
| `acknowledged_elsewhere` | `boolean` | no | `false` | The gift was acknowledged before it was imported, and asks for no receipt |
| `reverses_gift_id` | `bigint` | yes | | FK `gifts`, restrict. Set on reversals |
| `reversal_reason` | `enum` | yes | | `entry_error`, `refund`, `returned_payment`, `chargeback`. Set on reversals |
| `replaces_gift_id` | `bigint` | yes | | FK `gifts`, restrict. Set on a corrected re-entry |
| `custom_fields` | `jsonb` | no | `'{}'` | Editable after posting |
| `created_by` | `bigint` | yes | | FK `users`, restrict |
| `posted_by` | `bigint` | yes | | FK `users`, restrict |
| `posted_at` | `timestamptz` | yes | | Set exactly when `status` is `posted` |

Checks:

- `gifts_posted_state`: `status = 'posted'` exactly when `posted_at` is set.
- `gifts_amounts`: for a gift, `amount_cents > 0`, the benefit value is between 0 and the amount, and the deductible amount is between 0 and the amount less the benefit value. For a reversal, the same with signs inverted.
- `gifts_reversal_link`: `reverses_gift_id` and `reversal_reason` are set exactly when `entry_type = 'reversal'`; only a gift may replace another; an entry does not refer to itself.
- `gifts_processor_pair`: `processor` and `processor_payment_id` are both set or both null.
- `gifts_currency_format`: three upper-case letters.
- `gifts_noncash_description`: `asset_description` is set when the method is `stock` or `in_kind`.

Indexes:

- `(donor_id, gift_date)` for giving history and donor totals.
- `(gift_date)` for period reports; `(posted_at)` for accounting exports.
- `(batch_id)`, `(pledge_id)`, `(recurring_plan_id)`, `(giving_page_id)`, `(reverses_gift_id)`.
- Unique `(replaces_gift_id) WHERE replaces_gift_id IS NOT NULL`: an entry is replaced once.
- Unique `(processor, processor_payment_id) WHERE processor_payment_id IS NOT NULL AND replaces_gift_id IS NULL`: a processor event creates one entry, however many times its webhook is delivered. A corrected re-entry repeats the original's payment identifier and is excluded.

**Deductible amount.** `tax_deductible_cents` is stored, not generated. It defaults to the amount less the benefit value and may be set lower, down to zero, for a payment that is not deductible, such as a qualified charitable distribution or a raffle ticket. The check constraint stops it from ever being higher. It is frozen at posting.

**Non-cash gifts.** For `stock` and `in_kind`, `amount_cents` is the value the organization records in its books and `asset_description` says what was given. Receipts describe the asset and do not state a value, as the IRS requires.

**Acknowledged elsewhere.** A gift brought in by an import may have been thanked and receipted before it reached DonorOS. `acknowledged_elsewhere` says so. Such a gift counts as acknowledged without a receipt, and stays out of the unacknowledged queue and out of receipt runs. The flag is set when the gift is recorded and is frozen with it. A corrected re-entry keeps the flag of the gift it replaces.

**Payment data.** No column holds a card number, bank account number, routing number, or security code, and none may be added. A check is identified by its number and date. The gateway's own identifiers are the only payment references stored, which keeps DonorOS out of PCI scope.

### `gift_designations`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `gift_id` | `bigint` | no | | FK `gifts`, cascade. Deleting a draft removes its designations |
| `fund_id` | `bigint` | no | | FK `funds`, restrict |
| `campaign_id` | `bigint` | yes | | FK `campaigns`, restrict. Editable after posting |
| `amount_cents` | `bigint` | no | | Not zero. Same sign as the gift |

- Check: `amount_cents <> 0`.
- Indexes: `(gift_id)`, `(fund_id)`, `(campaign_id)`.

The fund is where the money goes and is an accounting fact. The campaign is why the gift came in and is attribution. Both sit on the designation because one payment can serve two purposes: a 1,000.00 check may put 600.00 toward the annual fund and 400.00 toward a capital campaign, and each campaign's progress should count only its share.

### Enforcing the split invariant

The rule: for every posted gift, the designation amounts sum to `amount_cents`, and each has the gift's sign.

**In the application.** Actions are the only code that writes gifts.

- `RecordGift` creates a draft and its designations in one transaction. Splits entered as percentages are allocated with the remainder assigned cent by cent, so they always total the amount.
- `PostGift` and `PostGiftBatch` lock each gift row, recompute the designation total, refuse to post on a mismatch, and set the posted state.
- `ReverseGift` and `CorrectGift` build reversal and replacement entries through the same two actions, so they pass the same checks.

**In the database.** On PostgreSQL, two triggers back the actions. The full definitions are under [Database enforcement and portability](#database-enforcement-and-portability).

- A gift may only be inserted as a draft. The update that posts it fails unless its designations total its amount.
- Once a gift is posted, its frozen columns cannot change, it cannot be deleted, and its designations cannot be added, removed, moved, or changed in fund or amount.

Together these make the invariant hold for every posted gift. It is checked at the one transition into the posted state, and nothing that could break it afterwards is permitted. A deferred constraint that re-checks the sum at every commit is not needed, and drafts are free to be out of balance while they are being keyed.

Database triggers are worth having here and nowhere else in this design. The ledger is the one place where a defect in application code would produce wrong financial statements without any visible error.

## 3. Hard credit and soft credit

### Definitions

**Hard credit** belongs to the legal donor: the constituent whose money it was, named in `gifts.donor_id`. Only the hard-credited donor receives a tax receipt.

**Soft credit** recognizes someone who influenced or is associated with a gift they did not legally make. It is a row in `soft_credits` and has no financial or tax effect.

| Gift | Hard credit | Soft credit |
| --- | --- | --- |
| A grant from a donor-advised fund | The sponsoring organization | The advisor who recommended it, as `daf_advisor` |
| An employer's matching gift | The employer | The employee whose gift was matched, as `employer_match` |
| A gift raised by a supporter's fundraising page | The person who paid | The supporter, as `peer_to_peer` |
| A gift in honor of a constituent | The person who paid | The honoree, as `tribute` |

A donor-advised fund advisor received their deduction when they funded the account. Sending them a receipt for the grant would invite a second deduction. In this model that cannot happen by accident, because the advisor has no hard credit to receipt.

### `soft_credits`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `gift_id` | `bigint` | no | | FK `gifts`, cascade |
| `constituent_id` | `bigint` | no | | FK `constituents`, restrict |
| `type` | `enum` | no | | `daf_advisor`, `employer_match`, `household_member`, `peer_to_peer`, `tribute`, `solicitor`, `other` |
| `amount_cents` | `bigint` | no | | Not zero. May be part of the gift amount |
| `created_by` | `bigint` | yes | | FK `users`, restrict |

- Check: `amount_cents <> 0`.
- Indexes: unique `(gift_id, constituent_id)`; `(constituent_id)`.

The action that saves soft credits enforces three rules the database cannot express in a column check: the credited constituent is not the gift's donor, each amount is no larger than the gift amount, and each has the gift's sign. Soft credits on one gift may total more than the gift, since two people can each be credited in full.

Soft credits stay editable after posting. They are recognition, not accounting.

### Rollup rules

1. **Revenue is read from `gifts.amount_cents`,** over posted entries. Reversals are negative, so they net out without special handling.
2. **Fund and campaign totals are read from `gift_designations.amount_cents`.** Because designations total their gift, fund totals add up to revenue.
3. **Aggregate one child table at a time.** Joining gifts to designations and to soft credits in one query repeats each gift once per combination and inflates the sum. Total each table separately, then combine the totals.
4. **Hard credit is `gifts.donor_id`.** Receipts and annual statements read hard credit only. `soft_credits` does not appear in a receipt query.
5. **Soft credit is reported in its own column.** A constituent's recognition total is hard credit plus soft credit. The two can be added because nobody is soft-credited on their own gift and nobody holds two soft credits on one gift.
6. **A household is credited at most once per gift, and never more than the gift.** If a member is the donor, the household's credit for that gift is the gift amount and soft credits to other members are ignored. Otherwise it is the members' soft credits, capped at the gift amount.
7. **Recognition totals are not additive.** Two constituents can both be credited for one gift. A report that lists recognition totals shows revenue from rule 1 as its total, never the sum of the column.
8. **Totals are grouped by currency.**

A 5,000.00 grant from a donor-advised fund, advised by Elena and also soft-credited to her spouse David, illustrates the rules. Revenue is 5,000.00. Elena's hard credit and receipt total are zero and her soft credit is 5,000.00. Their household's recognition for the gift is 5,000.00, not 10,000.00.

### Reference queries

These use only SQL that runs unchanged on PostgreSQL and SQLite. Parameters are written `:name`.

Revenue for a period (rule 1):

```sql
SELECT currency, SUM(amount_cents) AS revenue_cents
FROM gifts
WHERE status = 'posted'
  AND gift_date BETWEEN :from AND :to
GROUP BY currency;
```

Revenue by fund (rule 2):

```sql
SELECT d.fund_id, g.currency, SUM(d.amount_cents) AS revenue_cents
FROM gift_designations d
JOIN gifts g ON g.id = d.gift_id
WHERE g.status = 'posted'
  AND g.gift_date BETWEEN :from AND :to
GROUP BY d.fund_id, g.currency;
```

A campaign with its appeals (rule 2):

```sql
WITH RECURSIVE tree AS (
    SELECT id FROM campaigns WHERE id = :campaign_id
    UNION ALL
    SELECT c.id FROM campaigns c JOIN tree t ON c.parent_id = t.id
)
SELECT g.currency, SUM(d.amount_cents) AS raised_cents
FROM gift_designations d
JOIN gifts g ON g.id = d.gift_id
WHERE g.status = 'posted'
  AND d.campaign_id IN (SELECT id FROM tree)
GROUP BY g.currency;
```

A constituent's giving and receipt total (rule 4). Non-cash gifts are listed on a receipt by description, so their value is left out of the stated total:

```sql
SELECT g.currency,
       SUM(g.amount_cents) AS given_cents,
       SUM(CASE WHEN g.payment_method IN ('stock', 'in_kind') THEN 0
                ELSE g.tax_deductible_cents END) AS receipt_total_cents
FROM gifts g
WHERE g.status = 'posted'
  AND g.donor_id = :constituent_id
  AND g.gift_date BETWEEN :from AND :to
GROUP BY g.currency;
```

A constituent's soft credit (rule 5):

```sql
SELECT g.currency, SUM(s.amount_cents) AS soft_credit_cents
FROM soft_credits s
JOIN gifts g ON g.id = s.gift_id
WHERE g.status = 'posted'
  AND s.constituent_id = :constituent_id
  AND g.gift_date BETWEEN :from AND :to
GROUP BY g.currency;
```

A household's recognition (rule 6):

```sql
WITH member AS (
    SELECT id FROM constituents WHERE household_id = :household_id
),
hard AS (
    SELECT g.id AS gift_id, g.currency, g.amount_cents AS cents
    FROM gifts g
    WHERE g.status = 'posted'
      AND g.gift_date BETWEEN :from AND :to
      AND g.donor_id IN (SELECT id FROM member)
),
soft AS (
    SELECT s.gift_id, g.currency, g.amount_cents AS gift_cents, SUM(s.amount_cents) AS cents
    FROM soft_credits s
    JOIN gifts g ON g.id = s.gift_id
    WHERE g.status = 'posted'
      AND g.gift_date BETWEEN :from AND :to
      AND s.constituent_id IN (SELECT id FROM member)
      AND s.gift_id NOT IN (SELECT gift_id FROM hard)
    GROUP BY s.gift_id, g.currency, g.amount_cents
),
credit AS (
    SELECT currency, cents AS hard_cents, 0 AS soft_cents FROM hard
    UNION ALL
    SELECT currency, 0, CASE WHEN ABS(cents) > ABS(gift_cents) THEN gift_cents ELSE cents END FROM soft
)
SELECT currency,
       SUM(hard_cents) AS hard_credit_cents,
       SUM(soft_cents) AS soft_credit_cents
FROM credit
GROUP BY currency;
```

Number of gifts. A gift counts when it and its reversals net to more than zero, so a voided entry is not counted and its corrected re-entry is:

```sql
SELECT COUNT(*) AS gift_count
FROM (
    SELECT COALESCE(g.reverses_gift_id, g.id) AS original_id
    FROM gifts g
    WHERE g.status = 'posted'
      AND g.gift_date BETWEEN :from AND :to
    GROUP BY COALESCE(g.reverses_gift_id, g.id)
    HAVING SUM(g.amount_cents) > 0
) net;
```

## 4. Pledges, recurring plans, and batches

### Rationale

A pledge and a recurring plan are promises. A gift is money. Keeping them in separate tables means the ledger holds only what was received, and a promise can be changed without touching it. Both are ordinary editable records and neither is exported to accounting in version 1.

A **pledge** is a commitment to a total. A **recurring plan** is an open-ended schedule, usually a gateway subscription. A plan can fulfil a pledge.

### `pledges`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, restrict |
| `fund_id` | `bigint` | yes | | FK `funds`, restrict. Default for installment gifts |
| `campaign_id` | `bigint` | yes | | FK `campaigns`, restrict. Default for installment gifts |
| `total_cents` | `bigint` | no | | Positive |
| `currency` | `char(3)` | no | `USD` | |
| `frequency` | `enum` | no | | `one_time`, `monthly`, `quarterly`, `annual`, `irregular` |
| `installment_cents` | `bigint` | yes | | Expected amount per installment |
| `pledged_on` | `date` | no | | The date of the commitment |
| `starts_on` | `date` | no | | First installment due |
| `ends_on` | `date` | yes | | Last installment due |
| `status` | `enum` | no | `active` | `active`, `fulfilled`, `written_off`, `canceled` |
| `created_by` | `bigint` | yes | | FK `users`, restrict |

- Checks: amounts are positive; `ends_on` is not before `starts_on`.
- Indexes: `(constituent_id)`, `(status)`.

An installment is a gift whose `pledge_id` names the pledge. Pledged, received, and remaining are computed, not stored:

```sql
SELECT p.id,
       p.total_cents AS pledged_cents,
       COALESCE(SUM(g.amount_cents), 0) AS received_cents,
       p.total_cents - COALESCE(SUM(g.amount_cents), 0) AS remaining_cents
FROM pledges p
LEFT JOIN gifts g ON g.pledge_id = p.id AND g.status = 'posted'
WHERE p.id = :pledge_id
GROUP BY p.id, p.total_cents;
```

A reversal carries its original's `pledge_id`, so a refunded installment reopens the balance. The action that applies a gift to a pledge sets `fulfilled` when nothing remains and returns the pledge to `active` if a reversal reopens it. The expected schedule is derived from `frequency`, `installment_cents`, and the dates. A gift is applied to a pledge as a whole. A payment that covers a pledge installment and a separate gift is entered as two gifts.

### `recurring_plans`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `constituent_id` | `bigint` | no | | FK `constituents`, restrict |
| `fund_id` | `bigint` | yes | | FK `funds`, restrict. Default designation |
| `campaign_id` | `bigint` | yes | | FK `campaigns`, restrict. Default designation |
| `pledge_id` | `bigint` | yes | | FK `pledges`, restrict. The pledge this plan fulfils |
| `giving_page_id` | `bigint` | yes | | FK `giving_pages`, restrict. The giving page the plan was started on |
| `amount_cents` | `bigint` | no | | Positive |
| `currency` | `char(3)` | no | `USD` | |
| `frequency` | `enum` | no | | `weekly`, `monthly`, `quarterly`, `annual` |
| `status` | `enum` | no | `active` | `active`, `past_due`, `paused`, `canceled`, `failed` |
| `payment_method` | `enum` | no | | The values of `gifts.payment_method` |
| `payment_method_expires_on` | `date` | yes | | The last day of the month the card on file expires in, as the gateway last reported it. Null for any other method, and when the gateway does not say |
| `processor` | `varchar(32)` | yes | | Such as `stripe` |
| `processor_subscription_id` | `varchar(255)` | yes | | Such as a Stripe `sub_…` identifier |
| `started_on` | `date` | no | | |
| `next_charge_on` | `date` | yes | | Next expected charge |
| `failure_count` | `integer` | no | `0` | Consecutive failed charges since the last success |
| `last_failed_at` | `timestamptz` | yes | | |
| `last_failure_reason` | `varchar(255)` | yes | | Why the last charge failed, in a few words a person can read, and when the gateway will try again. Never the gateway's own message or any part of its payload |
| `canceled_at` | `timestamptz` | yes | | |

- Checks: `amount_cents > 0`; `failure_count >= 0`; `processor` and `processor_subscription_id` are both set or both null; `payment_method_expires_on` is set only while `payment_method` is `card`.
- Indexes: `(constituent_id)`; `(giving_page_id)`; `(status, next_charge_on)`; `(status, payment_method_expires_on)`; unique `(processor, processor_subscription_id) WHERE processor_subscription_id IS NOT NULL`.

| Status | Meaning |
| --- | --- |
| `active` | Charging normally |
| `past_due` | The latest charge failed and the processor is still retrying |
| `failed` | Retries are exhausted. The donor needs to be contacted |
| `paused` | Suspended by the donor or staff |
| `canceled` | Ended |

Each successful charge becomes a posted gift with `recurring_plan_id` set. A success resets `failure_count`. The stewardship queue is the set of plans in `past_due` or `failed`, most recent failure first. A plan without a processor records an expectation, such as a donor who mails a check each month.

A plan with a processor is kept by the gateway's events (section 6). The first paid charge of a subscription creates the plan, and no plan exists before money has been received.

**The card on file.** DonorOS never holds a card number. What it keeps of a card is the month it expires, which is not the number and identifies no card. A gateway also reports a card's brand and last four digits, which may be kept on the same terms, and neither is stored today. The month is stored as its last day, so `2027-03-31` for a card that expires in 03/27: the card is good through that day, and a comparison with a date needs no other rule. It is what the gateway last reported and can be behind the gateway, which may have been given a newer card since.

An active plan whose card has expired, or expires within 60 days, is a stewardship cue: the donor can be asked for a new card before a charge fails. Once a charge has failed the plan is `past_due` or `failed` and belongs to the stewardship queue, and it leaves the cue.

**Why a charge failed.** `last_failure_reason` begins with the reason the gateway's driver gives, when it gives one, and ends with what happens next: `Insufficient funds. Next attempt on Jan 13, 2027`. The reason is the driver's own few words for the gateway's code. The core keeps it to one line of at most 120 characters, and keeps no reason that holds eight or more digits, so that an account number cannot arrive in one.

### `gift_batches`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `name` | `varchar(255)` | yes | | Such as "Monday mail" |
| `currency` | `char(3)` | no | `USD` | Every gift in the batch uses it |
| `expected_count` | `integer` | yes | | Number of gifts on the tally sheet |
| `expected_total_cents` | `bigint` | yes | | Total on the tally sheet |
| `deposit_date` | `date` | yes | | The day the batch goes to the bank. The gift date offered for each entry |
| `default_payment_method` | `enum` | no | `check` | The values of `gifts.payment_method`. Offered for each entry |
| `default_fund_id` | `bigint` | yes | | FK `funds`, restrict. Offered for each entry |
| `default_campaign_id` | `bigint` | yes | | FK `campaigns`, restrict. Offered for each entry |
| `status` | `enum` | no | `open` | `open`, `closed`, `posted` |
| `closed_at` | `timestamptz` | yes | | |
| `closed_by` | `bigint` | yes | | FK `users`, restrict |
| `posted_at` | `timestamptz` | yes | | |
| `posted_by` | `bigint` | yes | | FK `users`, restrict |
| `created_by` | `bigint` | yes | | FK `users`, restrict |

- Checks: expected values are not negative; `status = 'posted'` exactly when `posted_at` is set.

| Status | Meaning |
| --- | --- |
| `open` | Draft gifts can be added, changed, and removed |
| `closed` | Entry is finished and the batch balances. It awaits posting |
| `posted` | Every gift in the batch is posted |

A batch can be closed only when the count and total of its draft gifts equal the expected values. Posting re-checks the balance and posts every gift in one transaction, so a batch is never partly posted. Closing and posting are separate steps so that one person can key a batch and another can post it.

The expected count and total are optional. A batch with neither balances by definition. A batch whose entries differ from its expected values is posted only when the person posting has seen the difference and accepted it: `PostGiftBatchAction` takes that acceptance as an argument, and refuses without it. An empty batch is never posted.

The defaults are offered for each new entry and stored on none: every draft gift carries its own date, payment method, and designation. Each entry is saved as a draft gift as it is keyed, so nothing is held only in the browser.

## 5. Receipts, tributes, interactions, tags, custom fields, and external references

### `receipts`

A receipt is a numbered record of something sent to a donor. It stores what was sent, so a reprint reproduces the original even after names, addresses, templates, or gifts have changed.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `receipt_number` | `bigint` | no | | Unique. Issued from `number_sequences` |
| `type` | `enum` | no | | `single_gift`, `annual_statement` |
| `constituent_id` | `bigint` | yes | | FK `constituents`, restrict |
| `household_id` | `bigint` | yes | | FK `households`, restrict |
| `delivery_method` | `enum` | no | | `email`, `pdf_print`, `letter` |
| `period_start` | `date` | yes | | Annual statements |
| `period_end` | `date` | yes | | Annual statements |
| `currency` | `char(3)` | no | `USD` | |
| `total_amount_cents` | `bigint` | no | | As stated on the receipt |
| `total_tax_deductible_cents` | `bigint` | no | | As stated on the receipt |
| `recipient_name` | `varchar(255)` | no | | The name it was addressed to |
| `snapshot` | `jsonb` | no | | Every value merged into the document: recipient, address or email, organization details, each gift line, and wording |
| `body_html` | `text` | no | | The rendered document |
| `issued_at` | `timestamptz` | no | | |
| `issued_by` | `bigint` | yes | | FK `users`, restrict |
| `voided_at` | `timestamptz` | yes | | |
| `void_reason` | `varchar(255)` | yes | | |
| `replaces_receipt_id` | `bigint` | yes | | FK `receipts`, restrict. Unique |
| `receipt_run_id` | `bigint` | yes | | FK `receipt_runs`, restrict. The bulk run that issued it |
| `emailed_to` | `varchar(255)` | yes | | The address the mail provider last accepted it for |
| `emailed_at` | `timestamptz` | yes | | When the provider last accepted it |
| `email_queued_at` | `timestamptz` | yes | | When an email still on the queue was asked for. Null once the provider has answered |
| `email_failed_at` | `timestamptz` | yes | | When the email last asked for could not be sent. Null once it is asked for again |

- Checks: exactly one of `constituent_id` and `household_id` is set; an annual statement has a period; `emailed_to` and `emailed_at` are both set or both null; `email_queued_at` and `email_failed_at` are never both set.
- Indexes: `(constituent_id)`, `(household_id)`, `(receipt_run_id)`, `(email_queued_at)` where it is set, `(email_failed_at)` where it is set.
- A receipt is emailed when the mail provider has accepted its message, and not when the message is put on the queue. Until then it is waiting, and a message the provider refuses leaves it marked as not sent. Nothing of what the provider said is kept. A message the provider accepts can still fail to arrive: the provider reports that, or the address the mail is sent from receives it, and DonorOS does not see it.

Rules:

- A reprint serves `body_html`. It is never rendered again from live data.
- A receipt is not edited. If its gift is reversed or it was issued in error, it is voided, and a corrected receipt is a new row that `replaces` it.
- Receipts are issued for posted gifts only, to the hard-credited donor or their household. A thank-you to a soft-credited person is logged as an interaction.
- An annual statement to a household lists the gifts of every member.
- The issuing action builds the snapshot and renders `body_html` from it inside its own transaction, so the document and the record cannot differ. A PDF is produced from `body_html` when it is asked for and is not stored.
- A receipt is issued only once the organization has a legal name and an EIN, because a letter without them does not substantiate a gift.
- A gift has one single-gift receipt in force, and a recipient has one statement in force for a period. Another is issued by voiding the first, which keeps both rows.
- A statement covers a calendar year, which is the donor's tax year, whatever the organization's fiscal year.
- A receipt is emailed only to a constituent who has an email address and has not asked for no email, and printed only for one who has a mailing address and has not asked for no mail. A recipient who can be reached neither way is held back and listed with the reason.

Storing the rendered document in the database keeps one thing to back up. The cost is row size, which PostgreSQL compresses.

### `receipt_runs`

A run issues many receipts at once: for a posted batch, for every gift that has none, or as year-end statements. It is worked on the queue, and its row is what the page shows while it runs and afterwards.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `type` | `enum` | no | | `batch`, `unacknowledged`, `annual_statements` |
| `gift_batch_id` | `bigint` | yes | | FK `gift_batches`, restrict. Set for a batch run |
| `tax_year` | `smallint` | yes | | Set for a run of statements |
| `status` | `enum` | no | `queued` | `queued`, `running`, `finished`, `failed` |
| `listing_cursor` | `jsonb` | yes | | Where the listing of recipients stands: the last record read. Null before the listing begins and once it is whole |
| `recipient_count` | `integer` | no | `0` | Recipients the run set out to reach |
| `issued_count` | `integer` | no | `0` | Receipts issued |
| `emailed_count` | `integer` | no | `0` | Of those, handed to email. Whether each was accepted is on the receipt |
| `print_count` | `integer` | no | `0` | Of those, to be printed and mailed |
| `held_count` | `integer` | no | `0` | Recipients held back |
| `failed_count` | `integer` | no | `0` | Recipients whose receipt could not be issued |
| `exceptions` | `jsonb` | no | `[]` | Each recipient held back or failed, with the reason |
| `created_by` | `bigint` | yes | | FK `users`, restrict |
| `started_at`, `finished_at` | `timestamptz` | yes | | |

- Checks: `gift_batch_id` is set exactly for a batch run and `tax_year` exactly for a run of statements; no count is negative.

In a year-end run, a household of two or more people receives one joint statement, unless one of them already has a statement of their own for that year. The receipts of a run that are to be printed are downloaded as one PDF. A later run issues only what is still missing: a gift or a recipient that already has a receipt in force is not listed again.

### `receipt_run_recipients`

One row for each receipt a run sets out to issue, listed when the run begins. It has no timestamps.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `receipt_run_id` | `bigint` | no | | FK `receipt_runs`, cascade |
| `position` | `integer` | no | | The order the run takes its recipients in |
| `name` | `varchar(255)` | no | | The recipient's name when the run began |
| `gift_id` | `bigint` | yes | | FK `gifts`, set null. Set for a gift's receipt |
| `constituent_id` | `bigint` | yes | | FK `constituents`, set null. The donor, or the recipient of a statement |
| `household_id` | `bigint` | yes | | FK `households`, set null. Set for a joint statement |
| `channel` | `enum` | no | | `email`, `print`, `missing_address`, `not_permitted`. How the receipt can be sent |
| `status` | `enum` | no | `pending` | See below |
| `reason` | `text` | yes | | Why the recipient was held back, refused, or passed over |
| `receipt_id` | `bigint` | yes | | FK `receipts`, set null. The receipt issued |

- Indexes: unique `(receipt_run_id, position)`; `(receipt_run_id, status)`; `(gift_id)`; `(constituent_id)`; `(household_id)`; `(receipt_id)`.

| Status | Meaning |
| --- | --- |
| `pending` | Not yet reached |
| `issued` | A receipt was issued, and its email asked for where the channel is `email` |
| `held` | Cannot be sent a receipt. Set when the run begins, with the reason |
| `failed` | A rule refused the receipt, with the rule's own words |
| `skipped` | Nothing was left to receipt by the time the recipient was reached |

A run works through its recipients a slice at a time. A job takes the next pending rows, saves where the run stands, and queues the next job while rows are left, so no job runs long enough for the queue to hand it to a second worker. A recipient's receipt and the row's new status are saved in one transaction, under a lock on the row. One recipient who cannot be receipted does not stop the rest, and none is receipted twice, whether the run was interrupted or two workers took it up at the same moment. The run's counts and its `exceptions` are read from these rows.

### `gift_receipt`

Links a receipt to the gifts it covers. A gift can appear on its own receipt and on an annual statement.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `receipt_id` | `bigint` | no | FK `receipts`, cascade |
| `gift_id` | `bigint` | no | FK `gifts`, restrict |

- Primary key `(receipt_id, gift_id)`; index `(gift_id)`. No `id` or timestamps.

### `number_sequences`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `name` | `varchar(64)` | no | | Primary key, such as `receipt` |
| `next_value` | `bigint` | no | `1` | Positive |

No `id` or timestamps. The issuing action increments the row inside its transaction, which gives numbers without gaps and works on both database engines. An organization moving from another system sets `next_value` to continue its numbering.

### `gift_tributes`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `gift_id` | `bigint` | no | | FK `gifts`, cascade. Unique: one tribute per gift |
| `type` | `enum` | no | | `in_honor_of`, `in_memory_of` |
| `honoree_name` | `varchar(255)` | no | | |
| `honoree_constituent_id` | `bigint` | yes | | FK `constituents`, set null. When the honoree is on file |
| `notifyee_name` | `varchar(255)` | yes | | Who to tell about the gift |
| `notifyee_email` | `varchar(255)` | yes | | |
| `notifyee_line1`, `notifyee_line2` | `varchar(255)` | yes | | |
| `notifyee_city` | `varchar(120)` | yes | | |
| `notifyee_region` | `varchar(64)` | yes | | |
| `notifyee_postal_code` | `varchar(20)` | yes | | |
| `notifyee_country` | `char(2)` | yes | | |
| `notified_at` | `timestamptz` | yes | | When the notification was sent |

A tribute is a separate table so that the gift row stays frozen while a misspelled name can still be fixed. The notifyee is often not a constituent, so their details are stored on the tribute.

### `interactions`

One table holds calls, emails, meetings, notes, and tasks.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `type` | `enum` | no | | `call`, `email`, `meeting`, `note`, `task` |
| `constituent_id` | `bigint` | yes | | FK `constituents`, cascade |
| `household_id` | `bigint` | yes | | FK `households`, cascade |
| `gift_id` | `bigint` | yes | | FK `gifts`, cascade |
| `subject` | `varchar(255)` | yes | | |
| `body` | `text` | yes | | |
| `occurred_at` | `timestamptz` | yes | | When the call, email, or meeting took place |
| `due_on` | `date` | yes | | For tasks and follow-ups |
| `assigned_to` | `bigint` | yes | | FK `users`, restrict |
| `completed_at` | `timestamptz` | yes | | |
| `created_by` | `bigint` | yes | | FK `users`, restrict |

- Check: exactly one of `constituent_id`, `household_id`, and `gift_id` is set.
- Indexes: `(constituent_id, occurred_at)`; `(household_id, occurred_at)`; `(gift_id)`; `(assigned_to, due_on) WHERE due_on IS NOT NULL AND completed_at IS NULL` for open tasks.

The three subjects are a closed set, so they are real foreign keys. The timeline shown on a record is composed when it is read: interactions together with gifts, receipts, and pledges from their own tables. Nothing is copied into `interactions` when a gift is posted, so the timeline cannot drift from the ledger.

### `tags` and `taggables`

`tags`:

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `name` | `varchar(100)` | no | Unique |

`taggables`:

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `tag_id` | `bigint` | no | FK `tags`, cascade |
| `taggable_type` | `varchar(32)` | no | Morph alias: `constituent`, `household`, or `gift` |
| `taggable_id` | `bigint` | no | |
| `created_at` | `timestamptz` | yes | |

- Primary key `(tag_id, taggable_type, taggable_id)`; index `(taggable_type, taggable_id)`. No `id` or `updated_at`.

Tags are polymorphic because the set of taggable records is expected to grow. An enforced morph map stores short aliases, not class names, so a model can be renamed without rewriting data. The map holds `constituent`, `household`, `gift`, `gift_batch`, `interaction`, `fund`, `campaign`, and `user`.

### Custom fields

Organizations define their own fields without a schema change. A definition says what the field is. The value lives in the record's `custom_fields` column, keyed by the definition's `key`.

`custom_field_definitions`:

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `entity` | `enum` | no | | `constituent`, `household`, `gift` |
| `key` | `varchar(64)` | no | | Stable identifier, such as `t_shirt_size`. Never changes |
| `label` | `varchar(255)` | no | | Shown in the interface. May be renamed freely |
| `type` | `enum` | no | | `text`, `number`, `boolean`, `date`, `select`, `multi_select` |
| `options` | `jsonb` | yes | | Choices for `select` and `multi_select` |
| `is_required` | `boolean` | no | `false` | |
| `sort_order` | `integer` | no | `0` | |
| `archived_at` | `timestamptz` | yes | | Hidden from forms. Stored values are kept |

- Index: unique `(entity, key)`.

How it works:

- An action validates each value against its definition before saving, so `custom_fields` holds only defined keys with values of the declared type.
- Renaming a field changes `label` only. A field is archived, not deleted, and its type is fixed once values exist.
- Each record is read with its custom values in one row, with no joins. On PostgreSQL a GIN index on `constituents.custom_fields` serves filters such as "t-shirt size is large". Households and gifts get the same index when their fields are filtered often enough to need it.

A table of one row per value was set aside: it needs a join per field in every list and filter. Adding real columns per organization is not possible in a product whose migrations are shared by every installation.

### `external_references`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `referenceable_type` | `varchar(32)` | no | Morph alias of the DonorOS record |
| `referenceable_id` | `bigint` | no | |
| `source` | `varchar(64)` | no | The other system, such as `stripe`, or the name an import keeps identifiers under: `legacy_import`, or `legacy_import:` and a source's key |
| `external_id` | `varchar(255)` | no | The record's identifier in that system |

- Indexes: unique `(source, referenceable_type, external_id)`; `(referenceable_type, referenceable_id)`.

An import or sync looks up each incoming record by source, type, and external identifier, updates the match, and creates a record and a reference when there is none. Running it twice changes nothing the second time. A record can hold several references, such as an identifier from a previous donor database and a gateway customer identifier. Core tables gain no column per integration, and search can match a donor by the identifier staff already know.

Two identifiers stay on their own rows as typed columns: `gifts.processor_payment_id` and `recurring_plans.processor_subscription_id`. They are checked on every webhook and need unique indexes with conditions that a general table cannot express.

### `organization_settings`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | `bigint` | no | | Always `1` |
| `name` | `varchar(255)` | no | | The organization's display name |
| `fiscal_year_start_month` | `smallint` | no | `1` | `1` to `12` |
| `currency` | `char(3)` | no | `USD` | The base currency for dashboards and goals |
| `annual_goal_cents` | `bigint` | yes | | The fundraising goal for a fiscal year, in the base currency |
| `default_fund_id` | `bigint` | yes | | FK `funds`, restrict. Where a gift goes when nothing names a fund |
| `legal_name` | `varchar(255)` | yes | | The name the organization is registered under, as a receipt states it |
| `ein` | `char(9)` | yes | | The employer identification number, stored as nine digits |
| `address_line1`, `address_line2` | `varchar(255)` | yes | | The organization's mailing address |
| `city` | `varchar(120)` | yes | | |
| `region` | `varchar(64)` | yes | | |
| `postal_code` | `varchar(20)` | yes | | |
| `country` | `char(2)` | no | `US` | ISO 3166-1 alpha-2 |
| `contact_email` | `varchar(255)` | yes | | Printed on receipts for a donor's questions |
| `contact_phone` | `varchar(32)` | yes | | |
| `receipt_tax_status` | `text` | no | The standard sentence | The sentence that states the organization's tax status. `{legal_name}` and `{ein}` are filled in when a receipt is issued |
| `receipt_disclosure` | `text` | yes | | The statement about goods and services. Null uses the standard wording |
| `signer_name`, `signer_title` | `varchar(255)` | yes | | Who signs a receipt |
| `receipt_closing` | `text` | yes | | A closing note printed on every receipt |
| `setup_completed_at` | `timestamptz` | yes | | When first-run setup was finished. Null for an installation set up another way |
| `getting_started_dismissed_at` | `timestamptz` | yes | | When the Getting Started list on the Home page was put away |
| `match_keys_built_at` | `timestamptz` | yes | | When every constituent on file had its match keys (section 1). Null while they are being built |
| `match_keys_cursor` | `bigint` | yes | | The last constituent whose keys were built. Null before the work begins and once it has finished |
| `created_at`, `updated_at` | `timestamptz` | yes | | |

The switches of AI connections and of the assistant are columns of this row as well. [RFC 003](003-mcp-byoai.md) and [RFC 004](004-assistant.md) describe them.

- Checks: `id = 1`; the month is from 1 to 12; the currency is three letters in upper case; the goal is null or greater than zero; the EIN is null or nine digits; the country is two letters in upper case; the tax status is not blank.

One database holds one organization (decision 5), so its settings are one row. The check on `id` keeps it to one. Until the row is saved, the application reads defaults: the application's name, a fiscal year that starts in January, and no goal. Dashboards and pinned views measure "this year" as the fiscal year these settings describe.

The tax status starts as the standard sentence for a 501(c)(3) public charity in the United States, and is the organization's to change. Saved blank, it returns to that sentence. It may ask for the legal name and the EIN to be filled in, and for nothing else.

A receipt copies the organization's details into its snapshot when it is issued, the tax status as the sentence then read, so a later change to these settings alters no receipt already sent. Credentials are not settings: a gateway's keys stay in the environment and are never stored in the database.

First-run setup writes this row together with the first admin and the default fund (section 8), and stamps `setup_completed_at`. The Home page then shows an admin a short Getting Started list until it is dismissed or everything on it is done. An installation without the stamp was set up before the wizard existed, or by a seeder, and is shown no list.

## 6. Gateway payments and webhook events

A payment gateway takes the payment and reports it. DonorOS records what is reported and never handles a card or bank account number. The gateway is reached through the `PaymentGateway` contract, which turns each provider's events into the same few notifications: a payment succeeded, an installment was paid, an installment failed, a subscription changed, or a payment was returned. The core's driver is Stripe, and an extension registers another ([RFC 002](002-extensions.md)). The rules of this section hold for every gateway. What is particular to one stays in its driver, and Stripe's is described at the end of the section.

### `payment_webhook_events`

One row for each event a gateway delivers. It is the record that makes delivery safe to repeat, and the activity log shown in Settings.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `provider` | `varchar(32)` | no | | The name the gateway is registered under, such as `stripe` |
| `external_event_id` | `varchar(255)` | no | | The gateway's identifier for the event |
| `type` | `varchar(120)` | no | | The gateway's name for the event |
| `livemode` | `boolean` | no | `false` | Whether the event is from live payments |
| `status` | `enum` | no | `received` | `received`, `processed`, `skipped`, `failed` |
| `payload_hash` | `char(64)` | no | | SHA-256 of the body as delivered |
| `summary` | `varchar(255)` | yes | | What the event came to, in a sentence |
| `error` | `text` | yes | | Why it failed, in words safe to show |
| `attempts` | `integer` | no | `0` | Times the event has been worked |
| `received_at` | `timestamptz` | no | | |
| `processed_at` | `timestamptz` | yes | | |

- Checks: `attempts >= 0`; `processed_at` is set exactly when the status is `processed` or `skipped`.
- Indexes: unique `(provider, external_event_id)`; `(status, received_at)`.

| Status | Meaning |
| --- | --- |
| `received` | Recorded and not yet worked |
| `processed` | Something was recorded in DonorOS |
| `skipped` | There was nothing to record, and the summary says why |
| `failed` | It could not be applied. The error says why, and it can be retried |

The body of an event is not stored. It can hold a donor's name, email address, and billing details, and the gateway keeps it. A retry reads the event back from the gateway by its identifier.

### Receiving an event

1. The signature is verified against the gateway's signing secret before anything in the body is read. A request that fails is refused and leaves no row.
2. The event is inserted under `(provider, external_event_id)`. The unique index makes a second delivery find the first row and add none.
3. The row is locked and the event is applied in a transaction of its own. What it changes is kept whole or not at all, and the row records the outcome either way. A delivery that finds the row `processed` or `skipped` changes nothing.
4. A rule that refuses the event is a matter for a person: the row is marked `failed`, the gateway is answered with success, and staff retry it from Settings once the cause is fixed. Any other failure is answered with an error, so that the gateway delivers the event again.

The ledger is guarded a second time. A gift carries the gateway's identifier for its payment, which the unique index on `gifts (processor, processor_payment_id)` holds to one gift, so two different events that report one payment record it once. If both are applied at the same moment, the index refuses the second, which is answered with an error and finds the payment recorded when it is delivered again.

A gateway does not promise the order of its events. A failed charge that is reported after the same charge was paid changes nothing, and a plan that is canceled is not reopened by an earlier event that arrives late.

### What each payment becomes

- **A one-time payment** is recorded and posted as a gift by `RecordGiftAction`, under the payment's identifier. Each payment is recorded from one event. Where a gateway reports one payment in several events, its driver answers for one of them and has nothing to record for the rest.
- **A subscription charge** is posted as a gift of its recurring plan, under the identifier the gateway gives that charge. The first creates the plan. A plan whose fund has since been archived gives to the default fund.
- **A failed charge** marks the plan `past_due` while the gateway will try again, and `failed` once it will not. A gateway that never tries again reports no next attempt, and the plan is `failed` at once. The plan keeps why the charge failed, when the driver says. A subscription that changes brings the plan's status, amount, and schedule with it.
- **The card on file.** A paid charge and a changed subscription may each carry the month the card on file expires, and the plan keeps the latest. A notification that carries none leaves the plan's as it is. A charge paid by another method than a card clears it.
- **A refund or a lost dispute** is a reversal by `ReverseGiftAction`, with reason `refund` or `chargeback`. A return says whether its amount is this return alone or the total returned so far. Of a total, only the part the ledger does not yet show is reversed. Either way, never more is reversed than still stands. The reversal carries an identifier of its own, so a return that is reported again changes nothing.

The donor is the constituent who holds the gateway's customer identifier as an external reference, or failing that an active constituent with the payment's email address, or failing that a new individual. The fund and campaign are the ones the notification names. A payment that names no fund, or one that is archived, goes to the organization's default fund, and the event's summary says so. The gateway's other identifiers for a payment are kept as external references on the gift.

A payment that began on a giving page carries what the donor said there as `GivingDetails`: the page, the donor's name, a tribute, a mailing address, and a fee the donor chose to cover. The driver sends them with the payment in whatever way its gateway keeps a merchant's own values, and reads them back from the event. The gift, and a recurring plan with it, keeps the page. A tribute becomes the gift's tribute. A fee the donor chose to cover is part of the amount, and the gift's memo states how much it was. The donor's name is used only when a new constituent is created, and their mailing address is kept only when DonorOS has none for them or their household: nothing a donor types replaces what staff have on file.

The payment method is the one the payment was made with, as the driver reports it. A driver that cannot tell says so for a subscription charge, which then keeps the method of its plan.

### Stripe's driver

What is particular to Stripe, and is no rule for another gateway:

- **One event for each payment.** A hosted checkout is recorded from its session, a subscription charge from its invoice, and any other payment from the payment itself. A subscription charge is stored under its invoice's identifier, which stays the same however many times the charge is tried.
- **Refunds as a running total.** A refunded charge carries the total refunded so far, so a second partial refund reports the sum of both.
- **Metadata.** The fund and campaign travel as `fund_id` and `campaign_id`. What a donor said on a giving page travels under DonorOS's own names: `giving_page_id`, `donor_first_name`, `donor_last_name`, `tribute_type`, `tribute_name`, the `address_*` fields, and `fee_covered_cents`.
- **The payment method.** A hosted checkout or an invoice lists the methods it allowed, not the one the donor used, so the charge is read from Stripe unless every method allowed is recorded the same way. When Stripe has no charge to show, a checkout that cleared days later is taken for a bank debit and any other for a card.
- **The card on file.** Neither an invoice nor a subscription event carries a card's expiry. When a card charge of a subscription is paid, and when a subscription changes, the subscription is read from Stripe for its default payment method, or its customer's when it names none. A subscription that Stripe cannot show, or that names no card, reports no expiry, and the event is applied all the same.
- **Why a charge failed.** A failed invoice does not say why. The invoice's payment is read from Stripe for the last error of its payment, and the error's code becomes one of the driver's own phrases, such as "Insufficient funds" or "The card has expired". Stripe's message is never stored. A code the driver does not know is "The payment was declined", and a payment that Stripe cannot show gives no reason.

## 7. Giving pages

A giving page is a public page where a donor gives once or monthly. DonorOS shows the form and hands the donor to the gateway's hosted checkout to pay. It never sees a card or bank account number.

### `giving_pages`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `title` | `varchar(255)` | no | | The heading donors see |
| `slug` | `varchar(80)` | no | | The page's address under `/give/`. Unique |
| `intro` | `text` | yes | | A message above the form |
| `fund_id` | `bigint` | yes | | FK `funds`, restrict. Set, every gift goes to this fund. Null, the donor chooses among the public funds |
| `campaign_id` | `bigint` | yes | | FK `campaigns`, restrict. The campaign the page's gifts count toward |
| `preset_amounts` | `jsonb` | no | `'[]'` | One to six amounts in cents, ascending, offered as buttons |
| `allow_recurring` | `boolean` | no | `true` | Whether a monthly gift is offered |
| `allow_fee_coverage` | `boolean` | no | `true` | Whether the donor may add the gateway's fee |
| `is_published` | `boolean` | no | `false` | Whether the public can open the page |
| `is_default` | `boolean` | no | `false` | The page that answers at `/give` |
| `archived_at` | `timestamptz` | yes | | |

- Checks: the slug is lower-case letters, digits, and single hyphens; the default page is published and not archived.
- Indexes: unique `(slug)`; unique `(is_default) WHERE is_default`, so there is one default page; `(fund_id)`; `(campaign_id)`.

A page is open to the public while it is published and not archived. Any other page answers as if it did not exist, except to staff who manage pages, who may preview a draft. Amounts are in the organization's base currency, between 1.00 and 999,999.99.

Submitting the form starts a hosted checkout through `PaymentGateway::startCheckout()`, with the fund, the campaign, and the donor's details as metadata (section 6). The gift is recorded when the gateway reports the payment, by the same actions as any other gateway payment, so a payment that is reported twice is still one gift. The thank-you page does not depend on that event having arrived. Where no gateway is connected, the page says that online giving is not set up and offers no form.

The fee a donor may cover is worked out in integer cents from the gateway's rate, which is configuration and not data: `(amount + fixed fee) / (1 - rate)`, rounded up, less the amount. The page shows the donor the total before they continue.

## 8. Users and roles

`users` is the framework's table. This RFC adds what a role and an invitation need.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `role` | `varchar(32)` | no | `viewer` | `admin`, `development`, `finance`, `viewer` |
| `invited_at` | `timestamptz` | yes | | Set while an invitation is open. Cleared when the user chooses a password |
| `deactivated_at` | `timestamptz` | yes | | Set, the user cannot sign in |
| `last_login_at` | `timestamptz` | yes | | |

- Check: `users_role_known`, the role is one of the four.

A user has one role, and a role is a fixed list of abilities. There are no per-user permissions.

| Ability | Admin | Development | Finance | Viewer |
| --- | --- | --- | --- | --- |
| View constituents and households | yes | yes | yes | |
| Manage constituents and households | yes | yes | | |
| Manage gifts, batches, and receipts | yes | yes | yes | |
| View campaigns, funds, and giving pages | yes | yes | yes | yes |
| Manage campaigns, funds, and giving pages | yes | yes | | |
| View reports and export them | yes | yes | yes | yes |
| Manage organization settings and the payment gateway | yes | | | |
| Manage the team | yes | | | |
| Manage imports | yes | | | |
| See what extensions are installed, and configure them | yes | | | |

Each ability is a gate. Policies, page access, and the visibility of actions all ask the same gates, and the actions behind them are reached only through pages that have asked. Finance may add a donor while recording a gift, and changes nothing else about a constituent.

A user's status is read from the row: deactivated, invited, or active. Users are never deleted, because the ledger refers to them. An installation always has at least one active admin: the last one cannot be demoted or deactivated, which the actions enforce under a lock on the admin rows.

The first admin is created by first-run setup, which is open only while the table is empty and writes the admin, the organization's settings, and the default fund in one transaction. Everyone else is invited by an admin and chooses a password through a signed link that expires and is replaced when the invitation is sent again. Users who existed before roles were introduced became admins.

A user who has forgotten their password asks for a link by email and chooses a new one from it. The link works once and for a limited time, and its token is kept hashed in the framework's `password_reset_tokens` table. Only a user who could already sign in is sent one: a deactivated account stays closed, and an invited user still accepts the invitation. The page gives the same answer whether or not an address has an account.

## 9. Imports

An import brings records into DonorOS from a CSV file, or from a source: another system that an extension reads for it ([RFC 002](002-extensions.md)). Funds, campaigns, constituents, historical gifts, and notes can be imported. The rows are staged in tables of their own, checked there without touching the records, and then imported on the queue through the same actions the workspace uses. The run and its rows remain as the history of what the import did.

A migration is a set of runs from one source, one for each kind of record, checked together and imported in order.

### `import_migrations`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `source` | `varchar(32)` | no | | The key of the source the records come from |
| `status` | `enum` | no | `checking` | See below |
| `options` | `jsonb` | no | `'{}'` | `types`, the kinds of record chosen, and `mark_acknowledged`, whether its gifts come in as acknowledged before they were imported |
| `failure_reason` | `text` | yes | | Why it stopped, in words safe to show |
| `created_by` | `bigint` | yes | | FK `users`, restrict |
| `started_at`, `finished_at` | `timestamptz` | yes | | When the import began, and when it ended |

- Index: `(created_by)`.
- Unique: `(source)` where `status` is not `finished` or `canceled`, so that one migration from a source is under way at a time.

| Status | Meaning |
| --- | --- |
| `checking` | Its runs are being read from the source and checked, one after another. Nothing is written to a record |
| `ready` | Every run is checked. The findings are shown, and nothing has been imported |
| `importing` | Its runs are being imported in order |
| `finished` | Every run has finished |
| `failed` | A run stopped. What was imported is kept, and the migration can be continued |
| `canceled` | Discarded before anything was imported. Its staged rows are removed |

### `import_runs`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `type` | `enum` | no | | `funds`, `campaigns`, `constituents`, `gifts`, `notes` |
| `status` | `enum` | no | `mapping` | See below |
| `source` | `varchar(32)` | no | `csv` | How the rows arrived: `csv` for an uploaded file, or the key of a source |
| `reference_source` | `varchar(64)` | no | `legacy_import` | The name its rows' legacy identifiers are kept under in `external_references` |
| `import_migration_id` | `bigint` | yes | | FK `import_migrations`, restrict. Null for a run on its own |
| `position` | `smallint` | yes | | The run's place in its migration's order |
| `original_filename` | `varchar(255)` | no | | The file's name as it was uploaded, or the source and what was read from it. The file itself is not kept |
| `headers` | `jsonb` | no | | The file's column names, in order. For a source, the fields its rows carry |
| `mapping` | `jsonb` | no | `'{}'` | The field each matched column holds, by the column's position. A column left out is ignored |
| `options` | `jsonb` | no | `'{}'` | What a row takes where it leaves a blank: `date_order`, `default_fund_id`, `default_payment_method`, `mark_acknowledged`. For a run from a source, also `source_total`: how many records the source said it holds, when it says |
| `duplicate_policy` | `enum` | no | `skip` | `skip`, `update_blanks`, `create_new` |
| `source_cursor` | `jsonb` | yes | | Where the source said to carry on from. Null before the first page and after the last |
| `staged_at` | `timestamptz` | yes | | When the last row from a source was staged |
| `row_cursor` | `integer` | no | `0` | The last row the check or the import has passed |
| `row_count` | `integer` | no | `0` | Rows in the file, not counting the header, or rows read from the source so far |
| `new_count`, `match_count`, `issue_count` | `integer` | no | `0` | What the check found |
| `processed_count` | `integer` | no | `0` | Rows the check or the import has reached, for the progress shown |
| `created_count`, `updated_count`, `skipped_count`, `failed_count` | `integer` | no | `0` | What the import did |
| `failure_reason` | `text` | yes | | Why the reading, the check, or the import stopped, in words safe to show |
| `created_by` | `bigint` | yes | | FK `users`, restrict |
| `checked_at`, `started_at`, `finished_at` | `timestamptz` | yes | | |

- Indexes: `(created_by)`; `(import_migration_id, position)`.

| Status | Meaning |
| --- | --- |
| `staging` | Its rows are being read from a source, a page at a time. A run that waits its turn in a migration is also here |
| `mapping` | Uploaded. Its columns are being matched to fields. A run from a source is never here: its rows arrive named by field |
| `checking` | The check is on the queue. It reads every row and writes to no record |
| `ready` | Checked. The findings are shown, and nothing has been imported |
| `importing` | The import is on the queue |
| `finished` | Every row that passed the check has been taken up |
| `failed` | The import stopped part of the way. What it imported is kept, and it can be continued |
| `canceled` | Discarded before anything was imported. Its staged rows are removed |

### `import_run_rows`

One row for each row of the file, or each record read from the source. It has no timestamps.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `import_run_id` | `bigint` | no | | FK `import_runs`, cascade |
| `row_number` | `integer` | no | | The row's number as a spreadsheet shows it, where the header is row 1. Records from a source are numbered from 1 |
| `source_id` | `varchar(191)` | yes | | The record's legacy identifier, as the check read it |
| `cells` | `jsonb` | no | | The row as it arrived |
| `parsed` | `jsonb` | yes | | The row's values as the check read them |
| `status` | `enum` | no | `pending` | See below |
| `message` | `text` | yes | | What the check found or the import did, in plain words |
| `constituent_id` | `bigint` | yes | | FK `constituents`, set null. The match, the record created, the donor, or who a note is about |
| `gift_id` | `bigint` | yes | | FK `gifts`, set null. The match, the gift recorded, or the reversal |
| `fund_id` | `bigint` | yes | | FK `funds`, set null. The match, or the fund created |
| `campaign_id` | `bigint` | yes | | FK `campaigns`, set null. The match, or the campaign created |
| `interaction_id` | `bigint` | yes | | FK `interactions`, set null. The match, or the note logged |

- Indexes: unique `(import_run_id, row_number)`; `(import_run_id, status)`; `(import_run_id, source_id)`; one on each of the five links.

| Status | Set by | Meaning |
| --- | --- | --- |
| `pending` | Upload or staging | Not yet checked |
| `new` | Check | Will create a record |
| `match` | Check | Describes a record already on file, or an earlier row of the same run |
| `issue` | Check | Has a problem, and is left out of the import |
| `created`, `updated`, `skipped` | Import | A record was created, a record on file had a blank filled in, or the row was passed over as already on file |
| `failed` | Import | A rule refused the row. Nothing was saved for it |

The links are `SET NULL` because a duplicate constituent with no history can be merged away. The audit row outlives the record it names.

### `import_run_row_keys`

What makes a row the same as another row of its run: a legacy identifier, an email address with a name, a name with a postal code, a fund's name. The check writes a row's keys as it passes the row and looks a later row's keys up here, so that a file of any length is compared through an index. The keys are removed when the check ends.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `import_run_id` | `bigint` | no | FK `import_runs`, cascade |
| `key` | `char(64)` | no | The SHA-256 of the key |
| `row_number` | `integer` | no | The first row the key was seen on |

- Index: unique `(import_run_id, key)`.

### How rows arrive

- **From a file.** A CSV file of up to 10 MB and 50,000 rows, in UTF-8 with or without a byte order mark, UTF-16, or Windows-1252, with any line ending, and delimited by commas, semicolons, tabs, or pipes. Space around a value is dropped. A row with more values than the file has columns is an issue, not a guess. A larger export is split into files, or read from its source.
- **From a source.** A source hands over a page of records at a time, each already named by field, with where to carry on from. A job stages a page and saves that place in one transaction, and queues the next. A source that cannot be reached, or that asks to be called less often, leaves the run where it stands, to be carried on later. No page is staged twice. A source has no limit on its rows. A source that finds its records changed while it read them says so: the rows staged for the run are let go, and the run waits to be read again from the start. What a source read and did not hand over is counted by what it is, and the counts are kept with the run and shown with it. The text of such a record is never kept.
- **Columns.** A field is suggested for each column from its header: by the names it commonly goes by, by the field's label, and by its key. The suggestion can be changed, and a column can be ignored. A file with the same headers as an earlier import starts from the matching chosen then. A file whose headers are the fields' keys needs no matching, which makes those keys the format one system writes for another.
- **Amounts.** Read to integer cents with no floating point: `$1,250.00`, `1250`, and `1,250` are the same amount. A gift row may give its currency, in a column of its own or as a three-letter code beside the amount. A gift in any currency but the organization's is an issue: an import converts nothing.
- **Dates.** `2024-03-15`, `3/15/2024`, and `3/15/24` are read. Whether the day or the month comes first is a choice of the run, suggested from the dates in the file. A date that fits only the other order is an issue and is never swapped. A source writes its dates as `2024-03-15`.
- **Legacy identifiers.** A record's identifier in the system it came from is kept as an external reference: of a fund, a campaign, a constituent, a household, a gift, or a note. An uploaded file's are kept under `legacy_import`, and a source's under `legacy_import:` and the source's key, so that the same number from two systems names two records. A file can be uploaded into a source's name, which is how rows that a migration set aside come back once they are corrected.

### Matching

A legacy identifier names one record and settles the question: a row whose identifier is on file is never imported a second time, whatever was chosen for duplicates. That makes a file safe to upload again, and a migration safe to run again.

Without one, a constituent row matches a record when the email and the name agree, or the name and the postal code, and an organization when its name does. A person's name and postal code are compared through `constituent_match_keys` (section 1), and an organization's name through the index on `lower(organization_name)`, so the search is an index lookup however many constituents are on file. While an installation is still building its match keys, a person's name and postal code are read from the records themselves, which is slower and finds the same record. A name alone matches nothing. A gift row matches a posted gift from the same donor on the same date for the same amount that carries no identifier from the row's own source. When the row has a check number, the gift on file has that number or none.

A fund row matches the fund with its legacy identifier, then its code, then its name. A campaign row matches the same way, except that a name several campaigns share is an issue and never a guess, and a campaign that already carries another identifier from the same source is a different campaign. A fund or campaign on file is used as it is, and keeps the row's identifier. A note matches by its identifier alone.

A row that matches a record on file leaves its legacy identifier with that record, whatever is done with the row. Later rows that name the identifier, such as the gifts of a constituent who was already on file, then find the record.

The donor of a gift row is the constituent with its legacy identifier, or failing that the one with its email address. Constituents are therefore imported before their gifts. An email address shared by several constituents is narrowed by the row's first and last name, and a row that still fits more than one is an issue. A gift row names its fund and campaign by legacy identifier, or by name or code.

Rows that share a household identifier join one household. A row may state its person's role in it. Whoever is stated as the primary member becomes so, in whatever order the rows come, unless the household had a primary member before the run. A person whose row states no role joins as another member, and a role that cannot be read is an issue. A row that names two people is an issue: each person is a row of their own. One email address and one phone number are imported for a constituent: the row's own, or, when that is blank, the first of the others it gives. A row may give more, and the check counts the rows whose others are not the same, so that staff know what was left behind.

A row for a person may name one organization they belong to, by its legacy identifier or by its name, with their role there and a title. The organization is on file or on an earlier row, and the affiliation is saved with the person. A role that cannot be read is an issue, and a row that gives none makes the person a contact. An organization that is not found, or a name that more than one has, does not hold the person back: they are imported without the affiliation, the row says so, and the check counts such rows. Connections between people are not imported.

What happens to a match is chosen before the import starts:

| Policy | Constituents | Gifts |
| --- | --- | --- |
| `skip` | The record on file is left as it is | The gift on file is left as it is |
| `update_blanks` | A blank name part, email, phone, address, or legacy identifier is filled in, and so is the role in the household of someone who has none, and an affiliation they do not have. An opt-out in the file is added. Nothing on file is replaced or removed | Not offered: a gift on file is never changed |
| `create_new` | The row is imported as a new record beside the match | The row is recorded as a new gift |

Funds, campaigns, and notes offer no choice: one on file is used as it is.

### Gifts that keep their shape

- **Split gifts.** Rows of one run that share a gift identifier are one gift, with a designation for each row. Rows that go to the same fund and campaign make one designation. The rows agree on the donor, the date, and the payment method. The gift's amount, the value of its benefits, and its tax-deductible amount are the rows' totals, where a row that states no deductible amount counts for its amount less its benefit. Its memo, check number, description, anonymity, and whether it was acknowledged are the first row's. A gift is split across at most 50 rows.
- **One gift, checked and imported whole.** A split gift is matched as one gift: by its identifier, or by its donor, its date, and the total of its rows. A problem with one row holds all of them back, and each says which row that is. A row that could not be read holds its gift back too, when its identifier could be. The rows are imported together under one lock, in one transaction, and each takes the same outcome.
- **Refunds.** A row with a negative amount is a refund. It names the gift it refunds by that gift's legacy identifier, and becomes a reversal through `ReverseGiftAction`, for the amount and on the date the row gives. The gift is on file or on an earlier row of the run. The donor, the funds, and the payment method are the gift's, and the row's own are not read. A refund has an identifier of its own, apart from its gift's and any other row's, or none. One on file is matched by that identifier, or as a refund of the same gift on the same date for the same amount that carries no identifier from the row's own source. A negative amount that names no gift is an issue. So are an amount of zero, and an amount that is not negative on a row that names a gift it refunds.
- **Soft credit.** A row may name one constituent to recognize, by legacy identifier, with an amount and a kind. Without an amount the credit is the row's, and without a kind it is `other`. The constituent is never the gift's own donor. What the rows of one gift credit one constituent is added up.
- **Anonymity.** A row may say that the gift is anonymous. A row that does not leaves it to the donor's own preference.

### Notes

A note row is a past call, email, meeting, or note about a constituent on file, who is found as a gift's donor is. It has a date, and a subject, a text, or both. A row that gives no kind is a note, and a kind DonorOS does not have, such as a task, is an issue. It is logged through `LogInteractionAction` on the date the row gives, with the person who started the import as its author.

Only a legacy identifier makes two notes the same. Two notes about one person on one day are two notes, so a file whose notes have no identifiers logs them again each time it is imported.

Pledges and recurring plans are not imported. A subscription cannot be moved from one payment processor to another by an import.

### The check and the import

The check reads every row and writes only to the import's own tables. It finds each row new, a match, or an issue, and writes the reason beside the row. Nothing is imported until a person has seen the findings and confirmed.

The import takes the rows that are `new` or `match`, in order, each in a transaction of its own. Fund and campaign rows go through `ManageFundsAction` and `ManageCampaignsAction`. Constituent rows go through the constituent, contact, and address actions. Gift rows go through `RecordGiftAction` as posted gifts, and refunds through `ReverseGiftAction`, so every ledger rule and trigger applies to them. Notes go through `LogInteractionAction`. A row a rule refuses is marked `failed` with the rule's own words, and the rows after it are still imported.

A row's record and the row's new status are saved in the same transaction, under a lock on the row. A row is therefore imported once: an import that stopped is continued and not started over, and two workers that take up one run do not both import a row. The check keeps the same rule: what it finds for a row is saved with the row's keys in one transaction under the row's lock, and a row that has been checked is passed over.

The check and the import work through the rows a slice at a time. A job takes the next rows after `row_cursor`, saves where the run stands, and queues the next job while rows are left. The work a slice does is the same however many rows came before it: the next rows are read through the index on the row's number, an earlier row is found through `import_run_row_keys` or `source_id`, and the figures shown are counters. While a run is worked through, its counters say what became of the rows up to `row_cursor`, and a worker moves the two together and never backwards. The rows themselves are counted once when the check ends, when the import ends or stops, and, up to `row_cursor`, when an import that stopped is carried on. No job runs long enough for the queue to hand it to a second worker, and a job that is lost shows as a stopped run within the queue's retry interval.

Each imported gift raises `GiftPosted`, and each refund `GiftReversed`, as every ledger entry does, and each constituent `ConstituentCreated` or `ConstituentUpdated`. Before a person confirms, the page says how many records the import may write and which enabled extensions listen for their events. An extension is taken to listen when a listener registered for one of those events, or for `DomainEvent`, is a class in the namespace of the extension's own class.

The rows that were not imported can be downloaded as they arrived, with an `import_error` column that gives each row's reason. A file that comes back with that column has it written over.

### Migrations

A migration reads the kinds of record a person chose from one source, in this order: funds, campaigns, constituents, gifts, notes. Each is a run. One run is read and checked at a time, so that a later run's check can see the rows before it.

The check of a migration is one dry run across its runs. A gift whose donor is not yet on file is new when the donor's row, found by its identifier in the constituents' run, passed its check, and an issue when that row has one. Funds, campaigns, the constituent a soft credit names, and who a note is about are found the same way. When the import reaches a row, each record it names is found again among the records on file.

A migration creates every constituent its source holds. A row that looks like someone on file, by name and email or by name and postal code, is imported beside them, and the pair is left to the duplicate review of section 1. Only a legacy identifier is taken as proof that a row is already on file. Two people are never folded into one on a resemblance. Gifts follow the same rule. The check leaves a note with each such row, so that the page can count them and a person can find them.

Because the identifier decides, a constituent, a gift, a refund, or a note of a migration that has none is an issue. A gift's donor is the constituent its row names by identifier, on file or among the migration's rows, and no one else: an email address the row also carries is not used to find them.

The runs are imported in order. A run that stops holds those after it, and continuing the migration continues that run. A run with no row to import is passed through. Running a migration again from the same source creates nothing that the first one created.

One migration from a source is under way at a time: another is refused until the first has finished or been discarded. A run of a migration is started, continued, and discarded only with its migration. A migration is discarded only before its import begins.

## Eloquent relationship map

Models live in `App\Models`, one per table except the two pivots and `number_sequences`. `PaymentWebhookEvent` has no relationships: it names records only in its summary.

| Model | Relationship | Type | Related |
| --- | --- | --- | --- |
| `Household` | `members` | HasMany | `Constituent` |
| | `addresses`, `receipts`, `interactions` | HasMany | `Address`, `Receipt`, `Interaction` |
| | `gifts` | HasManyThrough | `Gift` through `Constituent` (`donor_id`) |
| `Constituent` | `household` | BelongsTo | `Household` |
| | `emailAddresses`, `phoneNumbers`, `addresses` | HasMany | `EmailAddress`, `PhoneNumber`, `Address` |
| | `affiliations` | HasMany | `Affiliation` (`constituent_id`) |
| | `affiliates` | HasMany | `Affiliation` (`organization_id`) |
| | `connectionsFrom`, `connectionsTo` | HasMany | `ConstituentConnection` |
| | `gifts` | HasMany | `Gift` (`donor_id`) |
| | `softCredits`, `pledges`, `recurringPlans`, `receipts`, `interactions` | HasMany | `SoftCredit`, `Pledge`, `RecurringPlan`, `Receipt`, `Interaction` |
| `EmailAddress`, `PhoneNumber` | `constituent` | BelongsTo | `Constituent` |
| `Address` | `household`, `constituent` | BelongsTo | `Household`, `Constituent` |
| `Affiliation` | `constituent`, `organization` | BelongsTo | `Constituent` |
| `ConstituentConnection` | `from`, `to` | BelongsTo | `Constituent` |
| `ConstituentMatchKey` | `constituent` | BelongsTo | `Constituent`, which has `matchKeys` |
| `DuplicateDismissal` | `constituent`, `otherConstituent` | BelongsTo | `Constituent` |
| | `dismissedBy` | BelongsTo | `User` |
| `Fund` | `designations` | HasMany | `GiftDesignation` |
| | `externalReferences` | MorphMany | `ExternalReference` |
| | `givingPages` | HasMany | `GivingPage` |
| `Campaign` | `parent` | BelongsTo | `Campaign` |
| | `children` | HasMany | `Campaign` |
| | `designations` | HasMany | `GiftDesignation` |
| | `externalReferences` | MorphMany | `ExternalReference` |
| `Gift` | `donor` | BelongsTo | `Constituent` |
| | `designations`, `softCredits`, `interactions` | HasMany | `GiftDesignation`, `SoftCredit`, `Interaction` |
| | `tribute` | HasOne | `GiftTribute` |
| | `batch`, `pledge`, `recurringPlan`, `givingPage` | BelongsTo | `GiftBatch`, `Pledge`, `RecurringPlan`, `GivingPage` |
| | `reverses`, `replaces` | BelongsTo | `Gift` |
| | `reversals` | HasMany | `Gift` (`reverses_gift_id`) |
| | `replacement` | HasOne | `Gift` (`replaces_gift_id`) |
| | `receipts` | BelongsToMany | `Receipt` through `gift_receipt` |
| `GiftDesignation` | `gift`, `fund`, `campaign` | BelongsTo | `Gift`, `Fund`, `Campaign` |
| `SoftCredit` | `gift`, `constituent` | BelongsTo | `Gift`, `Constituent` |
| `GiftTribute` | `gift`, `honoree` | BelongsTo | `Gift`, `Constituent` |
| `Pledge` | `constituent`, `fund`, `campaign` | BelongsTo | `Constituent`, `Fund`, `Campaign` |
| | `gifts`, `recurringPlans` | HasMany | `Gift`, `RecurringPlan` |
| `RecurringPlan` | `constituent`, `fund`, `campaign`, `pledge`, `givingPage` | BelongsTo | `Constituent`, `Fund`, `Campaign`, `Pledge`, `GivingPage` |
| | `gifts` | HasMany | `Gift` |
| `GiftBatch` | `gifts` | HasMany | `Gift` |
| | `defaultFund`, `defaultCampaign` | BelongsTo | `Fund`, `Campaign` |
| `Receipt` | `constituent`, `household`, `replaces`, `run` | BelongsTo | `Constituent`, `Household`, `Receipt`, `ReceiptRun` |
| | `replacedBy` | HasOne | `Receipt` (`replaces_receipt_id`) |
| | `gifts` | BelongsToMany | `Gift` through `gift_receipt` |
| `ReceiptRun` | `batch`, `createdBy` | BelongsTo | `GiftBatch`, `User` |
| | `recipients` | HasMany | `ReceiptRunRecipient` |
| `ReceiptRunRecipient` | `run`, `receipt` | BelongsTo | `ReceiptRun`, `Receipt` |
| | `receipts` | HasMany | `Receipt` |
| `OrganizationSetting` | `defaultFund` | BelongsTo | `Fund` |
| `GivingPage` | `fund`, `campaign` | BelongsTo | `Fund`, `Campaign` |
| | `gifts`, `recurringPlans` | HasMany | `Gift`, `RecurringPlan` |
| `ImportMigration` | `runs` | HasMany | `ImportRun` |
| `ImportRun` | `rows` | HasMany | `ImportRunRow` |
| | `migration` | BelongsTo | `ImportMigration` |
| | `createdBy` | BelongsTo | `User` |
| `ImportRunRow` | `run`, `constituent`, `gift`, `fund`, `campaign`, `interaction` | BelongsTo | `ImportRun`, `Constituent`, `Gift`, `Fund`, `Campaign`, `Interaction` |
| `Interaction` | `constituent`, `household`, `gift` | BelongsTo | `Constituent`, `Household`, `Gift` |
| | `assignee`, `author` | BelongsTo | `User` (`assigned_to`, `created_by`) |
| | `externalReferences` | MorphMany | `ExternalReference` |
| `Tag` | `constituents`, `households`, `gifts` | MorphedByMany | `Constituent`, `Household`, `Gift` |
| `Constituent`, `Household`, `Gift` | `tags` | MorphToMany | `Tag` |
| | `externalReferences` | MorphMany | `ExternalReference` |
| `ExternalReference` | `referenceable` | MorphTo | Any mapped model |

## Enums

Each is a string-backed enum in `App\Enums`, cast on its model.

| Enum | Values |
| --- | --- |
| `ConstituentType` | `individual`, `organization` |
| `HouseholdRole` | `primary`, `spouse`, `child`, `other` |
| `EmailType` | `personal`, `work`, `other` |
| `PhoneType` | `mobile`, `home`, `work`, `other` |
| `AddressType` | `home`, `work`, `seasonal`, `other` |
| `AffiliationRole` | `board_member`, `employee`, `daf_advisor`, `owner`, `contact`, `other` |
| `ConnectionType` | `parent_child`, `sibling`, `family`, `friend`, `introduction` |
| `FundRestriction` | `unrestricted`, `restricted` |
| `GiftEntryType` | `gift`, `reversal` |
| `GiftStatus` | `draft`, `posted` |
| `PaymentMethod` | `card`, `ach`, `check`, `cash`, `daf`, `stock`, `in_kind`, `other` |
| `ReversalReason` | `entry_error`, `refund`, `returned_payment`, `chargeback` |
| `SoftCreditType` | `daf_advisor`, `employer_match`, `household_member`, `peer_to_peer`, `tribute`, `solicitor`, `other` |
| `TributeType` | `in_honor_of`, `in_memory_of` |
| `PledgeFrequency` | `one_time`, `monthly`, `quarterly`, `annual`, `irregular` |
| `PledgeStatus` | `active`, `fulfilled`, `written_off`, `canceled` |
| `RecurringFrequency` | `weekly`, `monthly`, `quarterly`, `annual` |
| `RecurringPlanStatus` | `active`, `past_due`, `paused`, `canceled`, `failed` |
| `GiftBatchStatus` | `open`, `closed`, `posted` |
| `ReceiptType` | `single_gift`, `annual_statement` |
| `DeliveryMethod` | `email`, `pdf_print`, `letter` |
| `ReceiptRunType` | `batch`, `unacknowledged`, `annual_statements` |
| `ReceiptRunStatus` | `queued`, `running`, `finished`, `failed` |
| `ReceiptRunRecipientStatus` | `pending`, `issued`, `held`, `failed`, `skipped` |
| `ReceiptChannel` | `email`, `print`, `missing_address`, `not_permitted` |
| `WebhookEventStatus` | `received`, `processed`, `skipped`, `failed` |
| `UserRole` | `admin`, `development`, `finance`, `viewer` |
| `ImportType` | `funds`, `campaigns`, `constituents`, `gifts`, `notes` |
| `ImportRunStatus` | `staging`, `mapping`, `checking`, `ready`, `importing`, `finished`, `failed`, `canceled` |
| `ImportMigrationStatus` | `checking`, `ready`, `importing`, `finished`, `failed`, `canceled` |
| `ImportRowStatus` | `pending`, `new`, `match`, `issue`, `created`, `updated`, `skipped`, `failed` |
| `DuplicatePolicy` | `skip`, `update_blanks`, `create_new` |
| `ImportDateOrder` | `mdy`, `dmy`. Kept in a run's options |
| `InteractionType` | `call`, `email`, `meeting`, `note`, `task` |
| `CustomFieldEntity` | `constituent`, `household`, `gift` |
| `CustomFieldType` | `text`, `number`, `boolean`, `date`, `select`, `multi_select` |
| `MatchKeyKind` | `email`, `phone`, `email_name`, `phone_name`, `name_postal`, `name_street`, `phonetic` |
| `DuplicateConfidence` | `likely`, `possible`. Worked out from the keys a pair shares, and stored nowhere |

## Database enforcement and portability

The actions enforce every rule in this RFC on both database engines. PostgreSQL enforces the structural and financial rules a second time.

| Mechanism | PostgreSQL | SQLite | Declared with |
| --- | --- | --- | --- |
| Foreign keys | Enforced | Enforced | Schema builder |
| Unique indexes | Enforced | Enforced | Schema builder |
| Partial unique indexes | Enforced | Enforced | One `CREATE UNIQUE INDEX … WHERE` statement, valid on both |
| Enum value checks | Enforced | Enforced | Schema builder `enum()` |
| Named `CHECK` constraints | Enforced | Absent | `ALTER TABLE … ADD CONSTRAINT`, which SQLite does not support |
| Ledger triggers | Enforced | Absent | Raw statements in the migration |
| `jsonb` and GIN indexes | Native | JSON stored as text, not indexed | Schema builder `jsonb()` and one statement |
| `timestamptz` | Native | Stored as text | Schema builder `timestampTz()` |

The PostgreSQL-only items are every constraint named in a "Checks" list above other than enum values, the two triggers below, and the GIN index on `constituents.custom_fields`.

Tests of these database-level guards can only pass on PostgreSQL. They are in the `pgsql` test group and are skipped on SQLite. CI runs the suite on both engines and fails if any test is skipped on PostgreSQL.

### Ledger triggers

```sql
CREATE FUNCTION gifts_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    mutable text[] := ARRAY['pledge_id', 'recurring_plan_id', 'is_anonymous', 'custom_fields', 'updated_at'];
    designated bigint;
    wrong_sign integer;
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'draft' THEN
            RAISE EXCEPTION 'gifts are inserted as drafts and posted by update';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.status = 'posted' THEN
        IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'posted gift % cannot be deleted', OLD.id;
        END IF;
        IF OLD.entry_type = 'gift' THEN
            mutable := mutable || 'memo'::text;
        END IF;
        IF to_jsonb(NEW) - mutable <> to_jsonb(OLD) - mutable THEN
            RAISE EXCEPTION 'posted gift % is immutable; record a reversal instead', OLD.id;
        END IF;
        RETURN NEW;
    END IF;

    IF TG_OP = 'UPDATE' AND NEW.status = 'posted' THEN
        SELECT coalesce(sum(amount_cents), 0),
               count(*) FILTER (WHERE sign(amount_cents) <> sign(NEW.amount_cents))
          INTO designated, wrong_sign
          FROM gift_designations
         WHERE gift_id = NEW.id;
        IF designated <> NEW.amount_cents OR wrong_sign > 0 THEN
            RAISE EXCEPTION 'gift % cannot be posted: designations total % but the gift amount is %',
                NEW.id, designated, NEW.amount_cents;
        END IF;
    END IF;

    RETURN coalesce(NEW, OLD);
END $$;

CREATE TRIGGER gifts_guard
    BEFORE INSERT OR UPDATE OR DELETE ON gifts
    FOR EACH ROW EXECUTE FUNCTION gifts_guard();

CREATE FUNCTION gift_designations_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    gift_status text;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        SELECT status INTO gift_status FROM gifts WHERE id = OLD.gift_id FOR SHARE;
        IF gift_status = 'posted' THEN
            RAISE EXCEPTION 'designations of posted gift % are immutable', OLD.gift_id;
        END IF;
    END IF;
    IF TG_OP <> 'DELETE' THEN
        SELECT status INTO gift_status FROM gifts WHERE id = NEW.gift_id FOR SHARE;
        IF gift_status = 'posted' THEN
            RAISE EXCEPTION 'designations of posted gift % are immutable', NEW.gift_id;
        END IF;
    END IF;
    RETURN coalesce(NEW, OLD);
END $$;

CREATE TRIGGER gift_designations_guard
    BEFORE INSERT OR DELETE OR UPDATE OF gift_id, fund_id, amount_cents ON gift_designations
    FOR EACH ROW EXECUTE FUNCTION gift_designations_guard();
```

Notes on the triggers:

- **Frozen by default.** `gifts_guard` compares the whole row apart from a short list of editable columns. A column added to `gifts` later is frozen unless it is added to that list. `giving_page_id` and `acknowledged_elsewhere` were added that way, and are frozen.
- **The memo.** The memo of a gift is an internal note and is on the editable list. The memo of a reversal explains a correction, so it stays frozen.
- **The row lock matters.** `FOR SHARE` makes a designation change wait for a posting that is in progress on the same gift, and the reverse. Without it, two sessions can each pass their check and leave a posted gift whose designations do not total its amount.
- **What the triggers do not cover.** They guard against application defects and ad hoc edits made through the application's database role. They do not stop someone with administrative access to the database. That boundary is the operator's.

### Validation

The schema, both triggers, and every query in this RFC were run against PostgreSQL 16 with a sample ledger containing split gifts, a benefit-reduced gift, a donor-advised fund grant with two soft credits, an employer match, a corrected entry, a partial refund, and an unposted draft. The triggers rejected each change to a posted gift and accepted each permitted one, including under two concurrent sessions. The queries were also run unchanged on SQLite and returned the same figures.

## Deferred

These belong to version 1 or soon after, and each needs its own design. None requires restructuring the tables above.

- Accounting export, period locking, and an explicit accounting date.
- The organization's time zone.
- A second factor at sign-in.
- Import of two people from one row, of more than one email address or phone number for a constituent, and of pledges and recurring plans.
- A history of changes to records outside the ledger, such as who changed an address.
- A stored installment schedule for pledges, and pledges as receivables.
- Import of connections between people, and connections and affiliations in the reporting views.
- Deliverability of contact points: bounced email, returned mail, and seasonal date ranges for addresses.
- A history of each attempt to charge a recurring plan, with the gateway's decline code.
- Receipts from an organization that has no EIN, and receipt wording for donors outside the United States.
- Name search indexes.

## Decisions

Each of these is hard to change once data exists. The recommendation for each was accepted.

### 1. Primary keys: `bigint` or UUID

**Decision: `bigint` identity keys.**

They are Laravel's default, match the existing `users` table, are half the size of a UUID in every index, and are easy to read in logs and support requests. The cost is that identifiers are sequential and visible in URLs to signed-in staff, and that combining two databases needs identifiers to be remapped.

UUIDv7 keys cannot be guessed and can be generated before insert. They cost wider keys and indexes, and either a second key type alongside `users` or a change to the framework's own tables.

The main reason to want UUIDs is a link that a donor will see. Donor-facing links, such as a payment recovery page or a public receipt, will use signed URLs or opaque tokens and will not expose a sequential identifier. A token can be added as a column when a feature needs one. Changing the key type later is the expensive direction; adding that column is not.

### 2. Households: for every individual, or on request

**Decision: every individual belongs to exactly one household, created with the person.**

One rule then serves every mailing, salutation, and recognition total, because every individual has a household to address and to total. The interface shows a household only when it has more than one member, so a single donor appears as a person. The cost is one extra row per individual and a household that must be created, renamed, and removed along with its members.

With households on request, `household_id` is null for most individuals. There are fewer rows, and every mailing, salutation, and total needs two paths: one for people in a household and one for people without.

### 3. Spouse recognition: through the household, or by automatic soft credit

**Decision: a gift has one legal donor, and the household view totals its members' gifts. No soft credits are created automatically.**

Recognition for a spouse comes from membership, so it is always current and adds no rows. The `household_member` soft credit type remains for cases a person decides, such as crediting a relative in another household.

Creating a soft credit for each other adult in the household on every gift would let an individual's own page show a total that includes their spouse's giving. It would also add rows to every gift from a couple, and those rows would need to be added and removed whenever someone joins or leaves a household. Household totals would depend on the per-gift cap in rule 6 to avoid counting such gifts twice.

### 4. Removal: archive status, or soft deletes

**Decision: an `archived_at` column, and no soft deletes.**

An archived constituent, fund, or campaign stays in every report and total and is no longer offered for new work. A record that gifts, pledges, or receipts refer to cannot be deleted, which the foreign keys enforce. A record with no such history can be deleted outright. A request to erase a person's data is met by clearing their personal fields and keeping their ledger entries.

Soft deletes hide rows from Eloquent queries by default but not from SQL. A soft-deleted donor's gifts would be missing from some totals and present in others. That is the wrong default for financial records.

### 5. Tenancy: one organization per database, or a tenant column

**Decision: one organization per database, with no tenant column.**

This matches the self-hosted deployment DonorOS is built for. Isolation is absolute, unique indexes stay simple, and no query can return another organization's donors. A host serving several organizations runs one database for each.

A tenant column on every table would let many organizations share one database. Every unique index and every query would have to include it, and a single query that omits it would expose one organization's donors to another. Adding it later means changing every table, so it was decided at the start.

### Also decided

- **Payment method `card`.** The method list names how the donor paid, not who processed the payment. `gifts.processor` records the processor, so a card payment and a bank debit made through the same gateway stay distinct.
- **Currency on child rows.** Designations and soft credits take their gift's currency and store none of their own. The project rule "alongside its ISO 4217 currency code" is read as "on the row or its gift".
- **PostgreSQL-only tests.** Tests of the check constraints and triggers run on PostgreSQL only. This is the one agreed exception to the project rule against skipped tests.

## Amendments

Changes made to the accepted design after it was implemented. The sections above describe the schema as amended.

| Date | Change | Reason |
| --- | --- | --- |
| 2026-12-12 | The memo of a posted gift can be edited. The memo of a reversal stays frozen. | The memo is an internal note that staff correct and add to. It reaches neither the accounting system nor a receipt. |
| 2026-12-12 | Added `organization_settings`. | The Home page measures revenue against an annual goal for the organization's fiscal year, and both must be editable. |
| 2026-12-12 | Added a deposit date and entry defaults to `gift_batches`. The expected count and total are optional, and a batch that differs from them is posted only with the difference accepted. | Checks are keyed quickly against one deposit, and a tally sheet is not always to hand. The person posting decides about a difference they have seen. |
| 2026-12-12 | Added the organization's legal name, EIN, address, contact details, receipt wording, signer, and default fund to `organization_settings`. | A receipt must state who the organization is, and a gift that names no fund needs somewhere to go. |
| 2026-12-12 | A receipt is rendered by the action that issues it and is refused without a legal name and an EIN. One receipt is in force for a gift, and one statement for a recipient and period. Added `receipt_run_id`, `emailed_to`, and `emailed_at` to `receipts`, and the `receipt_runs` table. | Receipts are issued in bulk on the queue, a run must be safe to start again, and staff need to see what was sent and what was held back. |
| 2026-12-12 | Added `payment_webhook_events` and section 6. | A gateway delivers an event more than once. Recording each under its identifier before it is applied keeps the ledger to one gift for each payment. |
| 2026-12-12 | Added `receipt_tax_status` to `organization_settings`. | An organization that is not a 501(c)(3) public charity states its tax status in its own words. The default is the sentence receipts carried before. |
| 2026-12-12 | A gateway payment's method is read from the charge that settled it. | A checkout or an invoice that allows a card and a bank debit does not say which was used. |
| 2026-12-12 | Added `role`, `invited_at`, `deactivated_at`, and `last_login_at` to `users`, and section 8. Roles and permissions leave the deferred list. | Staff, finance, and board members need different access, and an organization must always keep an admin who can sign in. |
| 2026-12-12 | Added `giving_pages`, `funds.is_public`, and `giving_page_id` on `gifts` and `recurring_plans`, and section 7. The page is frozen with a posted gift. | An organization takes gifts online from pages of its own, and each gift should say which page it came from. |
| 2026-12-12 | Added `import_runs`, `import_run_rows`, and `gifts.acknowledged_elsewhere`, and section 9. The flag is frozen with a posted gift. | A file is checked in full before it changes a record, and what it did is kept. History that was receipted elsewhere must not ask for receipts again. |
| 2026-12-12 | Added `setup_completed_at` and `getting_started_dismissed_at` to `organization_settings`. | A new installation is set up in the browser, and the Home page then points its admin to the first things to do. |
| 2026-12-12 | Added `receipt_run_recipients`. A run lists its recipients when it begins and works through them a slice at a time. | A run that outlasted the queue's retry interval could be marked stopped while still at work. Short jobs and a lock on each recipient keep the run's state true and each receipt single. |
| 2026-12-12 | A user who can sign in may choose a new password from an emailed link. | A forgotten password should not need access to the server. |
| 2026-12-12 | Added the ability to see and configure extensions, held by Admin. Extensions and their tables are the subject of [RFC 002](002-extensions.md). | Work that is not part of the core is added beside it, and never changes this schema. |
| 2026-12-14 | Added `mcp_enabled` and `mcp_read_only` to `organization_settings`, `created_via` to `interactions` and `gift_batches`, and `gift_batch` and `interaction` to the morph map. AI connections and their tables are the subject of [RFC 003](003-mcp-byoai.md). | A person's own AI reads and drafts for them through the same actions as the workspace, and a note or batch it drafted says so. |
| 2026-12-15 | Added `constituent_match_keys`, and `match_keys_built_at` and `match_keys_cursor` to `organization_settings`. The import's matching reads a name and a postal code by the same rules. | Two records for one person are found by comparing what their names and contact details come to. Kept in a table of their own, the keys are compared through an index, and no existing table changes shape. |
| 2026-12-15 | Added `duplicate_dismissals`, and the rules by which two constituents are a pair to review. | A pair that a person has found to be two different people should not be shown to them again. |
| 2026-12-16 | Funds and campaigns are written through actions of their own, and can keep external references: `fund` and `campaign` join the morph map. | An import writes a record only through the action the workspace uses, and a gift from another system names its fund by that system's identifier. |
| 2026-12-16 | Added `source`, `reference_source`, `source_cursor`, `staged_at`, `row_cursor`, `import_migration_id`, and `position` to `import_runs`, the `staging` status, and the types `funds`, `campaigns`, and `notes`. Added `source_id`, `fund_id`, `campaign_id`, and `interaction_id` to `import_run_rows`. Added `import_migrations` and `import_run_row_keys`. | Records are read from another system as well as from a file, a kind at a time and in order, with one check across all of them. Identifiers from two systems must not collide, and a run of any length must cost each slice the same. |
| 2026-12-16 | A row that matches a record on file leaves its legacy identifier with the record. Name matching reads `constituent_match_keys`. A gift on file that carries another identifier from the row's source is not a match. | The gifts of a constituent who was already on file could not find their donor. Loading every constituent of one surname for each row did not scale, and two gifts of one amount on one day are two gifts when their source numbers them apart. |
| 2026-12-16 | Rows that share a gift identifier are one split gift, a negative amount is a refund recorded as a reversal, and a gift row may carry a soft credit and anonymity. | Without them a migrated ledger cannot equal the one it came from. |
| 2026-12-16 | A split gift has at most 50 rows, takes its details from the first, and is matched by the total of its rows. A refund has an identifier of its own. A soft credit has a kind. A note is logged in the name of the person who imported it. | Settled as the import of each was built: the rows of one gift are locked and imported together, so their number has a bound, and a refund that shared an identifier could not be told from a part of a gift. |
| 2026-12-16 | Added an index on `lower(organization_name)` to `constituents`. The check locks each row as the import does. | An import found an organization by its name by reading every constituent, for each row. A second worker that took up a check after it had ended would have found its rows again without the keys of the rows before them. |
| 2026-12-16 | A constituent row whose email address or phone number is blank brings over the first of the others it gives, and only another that is not the same is counted as left behind. | A record kept in a second column, or a work address only, was left behind and counted, though nothing on file held it. |
| 2026-12-17 | A gift row may give its currency, and a gift in another currency than the organization's is an issue. A source may say that its records changed while it read them, which lets go of what was staged, and may count what it read and left out. | An amount written as `EUR 100.00` was read as 100.00 in the organization's currency. A source that reads by position can miss a record that is deleted while it reads, and one that leaves records out has to be able to say so. |
| 2026-12-29 | Added `assistant_enabled` and `assistant_monthly_limit_cents` to `organization_settings`. The assistant and its tables, `assistant_conversations`, `assistant_messages`, and `assistant_usage`, are the subject of [RFC 004](004-assistant.md). | An assistant inside the workspace reads and drafts through the same actions as an AI connection, and no table of the core's records changes. |
| 2026-12-29 | Affiliations are kept by an action. `affiliations` gains the role `contact`, is unique only while current, and has one primary contact for an organization. A merge carries a title, dates, and the primary contact over to the affiliation that is kept. | The table was there and nothing a person used wrote to it. Its index let no one return to a role, its flag let an organization have two primary contacts, and a merge of two records with the same role lost what the second one held. |
| 2026-12-29 | Added `constituent_connections`, a link between two people. This leaves the deferred list. | Family across households, friends, and who introduced whom are what a fundraiser knows about a donor, and there was no place for them but a note. |
| 2026-12-29 | A constituent row may give a person's role in their household, and an organization they belong to. | An import left the second person of a couple out of a joint statement, and dropped who works where. |
| 2026-12-29 | Added `listing_cursor` to `receipt_runs`. A run lists its recipients a page at a time, over as many jobs as that takes, and issues nothing until the list is whole. | A year's statements for 300,000 donors were listed in one job, which took as long as a job is allowed. |
