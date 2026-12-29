# Salesforce (Nonprofit Success Pack)

Reads General Accounting Units, campaigns, contacts, organization accounts, opportunities with their payments, and completed activities from Salesforce with the Nonprofit Success Pack (NPSP) over its API, for a migration to DonorOS. It only reads: it sends no request that would change a record in Salesforce, and it keeps no table of its own. It is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done.

It reads NPSP and nothing else. Agentforce Nonprofit, formerly Nonprofit Cloud, keeps gifts in other places, and **Test connection** says so when it finds it. Bring records over from there as CSV files.

DonorOS is not affiliated with or endorsed by Salesforce.

This extension is part of DonorOS. It is not made, endorsed, or supported by the makers of Salesforce, and the name is used only to say what it reads.

> **Pending verification.** This source is written from NPSP's published object definitions and tested against a stand-in for Salesforce's API. It has not yet been run against a live Salesforce organization. Until it has, run a migration on a copy of your DonorOS database first, and compare its report with Salesforce before you import. [What a live organization confirms](#what-a-live-organization-confirms) lists what is still to check.

## Turn it on

1. In Salesforce, choose the user DonorOS reads as. Give that user the API Enabled permission, and read access to [every object and field below](#what-the-user-must-be-able-to-read). Salesforce leaves out records a user may not see and does not say so, so the user needs to see all of them: the View All Data permission is the surest way. The user needs no permission to change anything.
2. In Setup, create an app that uses OAuth, with the scope to manage user data through APIs. Turn on its client credentials flow, and choose the user from step 1 as the one it runs as. Copy its consumer key and consumer secret.
3. In Setup, open **My Domain** and copy your organization's address, which ends in `.my.salesforce.com`.
4. Add `salesforce` to `DONOROS_ENABLED_EXTENSIONS` in `.env`:

   ```ini
   DONOROS_ENABLED_EXTENSIONS=salesforce
   ```

5. Put the settings in `.env.extensions` beside `.env` when DonorOS runs with Docker Compose, or in `.env` when it does not:

   ```ini
   EXT_SALESFORCE_URL=https://your-organization.my.salesforce.com
   EXT_SALESFORCE_CLIENT_ID=your-consumer-key
   EXT_SALESFORCE_CLIENT_SECRET=your-consumer-secret
   ```

6. Restart DonorOS. Settings → Imports lists Salesforce, and **Test connection** names the organization it reads.

| Variable | Default | What it is |
| --- | --- | --- |
| `EXT_SALESFORCE_URL` | none | Your organization's own address in Salesforce |
| `EXT_SALESFORCE_CLIENT_ID` | none | The app's consumer key |
| `EXT_SALESFORCE_CLIENT_SECRET` | none | The app's consumer secret |
| `EXT_SALESFORCE_API_VERSION` | `v62.0` | The version of Salesforce's API to ask |
| `EXT_SALESFORCE_SOFT_CREDIT_ROLES` | `Soft Credit, Matched Donor` | The contact roles that give a soft credit, separated by commas |

The settings are read from the environment and never stored. On a public demo no source is offered, whatever is set.

When the migration is done, turn off the app in Salesforce and remove its secret.

### What the user must be able to read

Every field the source asks for, on each of these:

- Accounts, Contacts, Campaigns, Opportunities, Opportunity Contact Roles, Tasks, Events, and Users
- NPSP's Payments, General Accounting Units, GAU Allocations, Partial Soft Credits, and Account Soft Credits

When a field or an object is hidden, reading stops and names it, so that it can be shown to the user and reading carried on.

## Before you start

- **Set the contact roles that give soft credit.** NPSP Settings lists the roles your organization counts as soft credit. Put the same ones in `EXT_SALESFORCE_SOFT_CREDIT_ROLES`. NPSP can give every member of a household a role on each other's donations. DonorOS counts a household's giving from its members' own gifts, so that role is not in the default.
- **Pause changes in Salesforce** while the migration reads it. A record added or deleted meanwhile moves no other, so none is passed over or read twice, but a record changed after it was read comes over as it was.
- **Read [Migrating to DonorOS](../../docs/migrating.md)**, which explains the dry run, the report, and how to correct what was left out.

## What each record becomes

| In Salesforce | In DonorOS |
| --- | --- |
| General Accounting Unit | A fund, with its name, description, and whether it is active |
| Campaign | A campaign, with its name, dates, whether it is active, and the campaign it is part of |
| Contact | A person, in the household NPSP keeps them in, and joined to their organization |
| Account of an organization | An organization |
| Opportunity | A gift for each payment received, split between funds as it was allocated |
| Payment | A gift of its own, or a refund |
| Completed task, past event | A call, an email, a meeting, or a note on the contact's timeline |

Each record keeps its Salesforce ID, so a later migration finds it again. A gift keeps the ID of its payment, which stays the same if more is paid later, and the donation's own ID when the donation has no payments.

### Constituents

- **Households.** A household account, or a household record in the older model, is not a constituent: the people in it are, together in one household. An account NPSP made for one person, or to hold everyone without another, is not a constituent either. A contact kept under an organization is a person in a household of their own.
- **Organizations.** A person is joined to their primary affiliation in NPSP, or, when they have none, to the organization they are kept under, as a contact there. NPSP's other affiliations, and the role and dates of each, are not read: add those that matter on the person's profile.
- **Email addresses and phone numbers.** DonorOS keeps one of each: the one Salesforce shows as the contact's email or phone, then the one NPSP prefers, then the first of the others. The import page counts the people who have more. An address Salesforce marks as bounced is left out and counted, as is one that is not an email address. A fax number is not a phone.
- **Postal address.** The mailing address comes over for a contact, and the billing address for an organization. One marked as undeliverable, or with no street, is left out and counted. NPSP's list of other and seasonal addresses is not read.
- **Preferences.** Email Opt Out in Salesforce does not tell a newsletter from any other email, so it is taken for no email at all: that person's receipts are printed and not emailed. Do Not Contact asks for no call and no email. Do Not Call comes over as it is. Salesforce has no preference about mail.
- **Deceased** contacts are marked deceased.

### Opportunities and payments

- **What counts as given.** Where a donation has payments, those marked as paid and not written off are gifts, on the day each was paid, whether or not the donation is won. Where it has none, a won donation is a gift for its amount, on its close date. Pledges, prospects, and lost donations with nothing paid are left out and counted.
- **Won, and not marked as paid.** A won donation whose payments are not marked as paid is left out, and counted apart. Look at these before you import: mark the payment as paid in Salesforce if the money came in.
- **Other records kept as opportunities.** Memberships, grants, ticket sales, and matching gifts are opportunities too, and come over as gifts by the same rule.
- **Who gave it.** A donation of an organization's account is the organization's. Any other belongs to its primary contact, or, when it names none, to the primary contact of its account. When neither names one, the check sets the gift aside.
- **Funds.** A donation's GAU allocations split its gift between funds. What is not allocated goes to your default fund. Where a donation was paid in several payments, a payment with allocations of its own uses them. The others share the donation's: in the order they were paid, each takes from every fund in proportion to what is left of its part, and the cents left over go to the largest remainders. The payments of a donation paid in full come to each fund's part exactly. When allocations come to more than the donation, the whole gift goes to your default fund, and is counted.
- **Soft credits.** DonorOS brings over one soft credit to a gift. It is the first of: the primary contact of an organization's donation, a partial soft credit, a contact role that gives one, and an account soft credit to an organization. The others are left out and counted, as are credits to the donor and to a household. Review those after the migration.
- **Refunds.** A payment that names the payment it refunds becomes a refund of that gift. A negative payment, or one marked as a refund or a chargeback, that does not name its original is set aside by the check: its gift is never guessed.
- **Payment method.** Check with its number, cash, card, bank transfer, donor-advised fund, stock, and in kind come over as they are. Any other name is recorded as other. A gift in kind keeps its description.
- **What an in-kind gift was worth.** NPSP's Fair Market Value is the worth of what was given. DonorOS's is the worth of what the donor received in return, so the two are not the same, and it is not brought over. Salesforce has no standard field for what a donor received: correct the deductible amount of those gifts in DonorOS.
- **Acknowledgement.** A gift whose status in Salesforce is Acknowledged, or that has an acknowledgment date, is recorded as acknowledged before it reached DonorOS, and is never receipted. For the others, one marked Do Not Acknowledge among them, the choice made when the migration starts applies.
- **Currency.** Where Salesforce keeps more than one currency, a gift in another than your organization's is set aside: an import converts no amount.
- **Card and bank details.** None is asked for. Only the method comes over.

### Tasks and events

- **Which.** Completed tasks and past events about a contact come over, those Salesforce has archived among them. An open task, an event still to come, a private event, an event or task about no contact, and one with no text are left out and counted. An activity about several contacts goes to the first.
- **Author.** Each begins with the name of the person who created it in Salesforce. DonorOS records the person who started the migration as its author.
- **Mass emails** are left out: each was sent to many people, and says nothing of one. The report counts them.

## What is not brought over

- Pledges and their schedules, recurring donations, and engagement plans. The payments made toward them come over as gifts.
- Custom fields, campaign members, relationships, affiliations other than the primary one, tributes, tags, and levels.
- Notes and files attached to a record, email messages, leads, cases, reports, and dashboards.
- A campaign's expected revenue, which is a forecast and not its goal.
- Person accounts. This source reads contacts and the accounts NPSP makes for them.
- The giving totals NPSP works out, which DonorOS works out from the gifts.
- Card and bank details.

## How it reads

- Every list is read in order of its records' IDs, and each page asks for the records after the last. Campaigns are read a level at a time, so that each comes after the campaign it is part of.
- A page is 200 records. A page of opportunities takes six or seven requests, and any other page one. Each counts toward the requests Salesforce allows your organization in a day. When it has taken as many as it allows, reading waits 15 minutes, or as long as Salesforce asks if that is less, and carries on by itself.
- Its only requests are a token request, queries, and the description of an object's fields. The token is kept in memory while the process runs, and nowhere else. It is sent to the address you set, or to another of Salesforce's own when Salesforce names one. No redirect is followed.
- Nothing Salesforce answers is stored, logged, or repeated in a message. Each amount is read as the exact number Salesforce wrote, never through a floating-point number.

## What a live organization confirms

These are to be checked against a live organization with NPSP before this notice is removed:

- The app gets a token from the client credentials flow at the My Domain address, and Salesforce's errors for a wrong key, a wrong secret, and a flow that is turned off are told apart.
- A query that asks for archived activities gives those older than a year, in order of their IDs.
- A hidden field and a hidden object are each named when reading stops.
- An organization with several currencies names each gift's, and one with a single currency is read without it.
- Which accounts NPSP marks as an individual's, in the household, one-to-one, and older household models.
- How NPSP writes a refund: its sign, and that it names the payment it refunds.
- How allocations by percentage are rounded, and how payments made after an allocation are allocated.
- The payment methods and contact roles in use, which decide what each becomes.
- The totals for a year agree with a Salesforce report of paid payments.

## Check your work

```sh
php artisan donoros:extension:check salesforce
vendor/bin/pest extensions/salesforce/tests
```

The first reads the files and reports any rule that is broken. The second runs the tests with the extension enabled. Its tests use `DonorOS\Salesforce\Testing\FakeSalesforce`, which answers in Salesforce's place and fails any request it was not prepared for, and so any that would change a record.

`AGENTS.md` states the rules in short. `docs/building-extensions.md` explains them.
