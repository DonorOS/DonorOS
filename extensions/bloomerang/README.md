# Bloomerang

Reads funds, campaigns, constituents, transactions, notes, and interactions from Bloomerang over its API, for a migration to DonorOS. It only reads: it sends no request that would change a record in Bloomerang, and it keeps no table of its own. It is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done.

This extension is part of DonorOS. It is not made, endorsed, or supported by the makers of Bloomerang, and the name is used only to say what it reads.

> **Pending verification.** This source is written from Bloomerang's published API reference and tested against a stand-in that answers as that reference describes. It has not yet been run against a live Bloomerang database. Until it has, run a migration on a copy of your DonorOS database first, and compare its report with Bloomerang before you import. [What a live database confirms](#what-a-live-database-confirms) lists what is still to check.

## Turn it on

1. In Bloomerang, sign in as an administrator, open the user menu, choose **Edit My User**, and generate a private API key. The key could change any record: DonorOS only reads with it, and keeps it in the environment, never in its database.
2. Add `bloomerang` to `DONOROS_ENABLED_EXTENSIONS` in `.env`:

   ```ini
   DONOROS_ENABLED_EXTENSIONS=bloomerang
   ```

3. Put the key in `.env.extensions` beside `.env` when DonorOS runs with Docker Compose, or in `.env` when it does not:

   ```ini
   EXT_BLOOMERANG_API_KEY=your-key
   ```

4. Restart DonorOS. Settings → Imports lists Bloomerang, and **Test connection** names the database the key reads.

| Variable | Default | What it is |
| --- | --- | --- |
| `EXT_BLOOMERANG_API_KEY` | none | The private API key |
| `EXT_BLOOMERANG_API_URL` | `https://api.bloomerang.co/v2` | Where Bloomerang's API answers, with its version. Change it here if Bloomerang gives you another address |

On a public demo no source is offered, whatever key is set.

## Before you start

- **Pause changes in Bloomerang** while the migration reads it. Bloomerang hands records over a page at a time, by position, and a record deleted from a page already read moves the rest along by one. The source counts what it read against what Bloomerang said it held when reading began. When they differ, it stops, lets go of what it read, and reads that kind again from the beginning once you carry on.
- **Read [Migrating to DonorOS](../../docs/migrating.md)**, which explains the dry run, the report, and how to correct what was left out.

## What each record becomes

| In Bloomerang | In DonorOS |
| --- | --- |
| Fund | A fund, with its name and whether it is active |
| Campaign | A campaign, with its name, dates, goal, and whether it is active. A goal of zero is no goal |
| Constituent | A person or an organization. People in one Bloomerang household are in one household in DonorOS |
| Transaction | A gift, split between funds as it was designated, with a refund after it for each refund Bloomerang holds |
| Note | A note on the constituent's timeline |
| Interaction | A call, an email, a meeting, or a note on the constituent's timeline |

Each record keeps its Bloomerang ID, so a later migration finds it again. A note keeps `N-` and its ID, an interaction `I-` and its ID, and a refund `R-` and its ID, as Bloomerang numbers each kind apart.

### Constituents

- **Email addresses and phone numbers.** DonorOS keeps one of each: the primary one, or the first that is not bad when the primary one is. The import page counts the people who have more. An address or number Bloomerang marks as bad is left out, as is a fax number.
- **Postal address.** The primary address comes over, unless Bloomerang marks it as bad. A street of two lines keeps both.
- **Households.** The head of a Bloomerang household becomes its primary member. The source reads nothing of how the others belong to it, so they come in as other members, and a joint statement does not name them. The import page counts those households. Set each spouse's role on their profile, or from the list Data Health keeps.
- **Preferences.** Someone opted out of all email asks for no email. Do not call and do not mail come over as they are. Do not solicit has no place in DonorOS, and is not brought over.
- **Deceased** constituents are marked deceased. Inactive ones come over as any other.

### Transactions

- **Designations.** Each designation of money given, whether a donation, a pledge payment, or a recurring donation payment, becomes a part of one gift, to its fund and its campaign. A pledge or a recurring donation schedule is not money given: it is left out and counted. The payments made toward it come over as gifts.
- **Appeals** are not brought over. A gift keeps its campaign.
- **Payment method.** Cash, check with its number, credit card, Apple Pay and Google Pay (as a card), EFT (as a bank transfer), and in kind come over as they are. PayPal, Venmo, and anything else are recorded as other. A gift in kind keeps its description, or its kind when it has none.
- **What the donor received.** The amount Bloomerang records as not deductible is taken as the value of what the donor received, and DonorOS works out the deductible amount from it.
- **Acknowledgement.** A gift Bloomerang marks as acknowledged, or as one not to acknowledge, is recorded as acknowledged before it reached DonorOS, and is never receipted. For the others, the choice made when the migration starts applies.
- **Soft credits.** A designation's soft credit comes with it, to the constituent it credits. DonorOS keeps one soft credit to a designation and none to the gift's own donor, so any other is left out and counted. Review those after the migration.
- **Refunds.** Each refund of a transaction becomes a refund of its gift, on the date and for the amount Bloomerang holds.
- **Card and bank details.** None is read into a row. Only the method comes over.

### Notes and interactions

- **Author.** Each begins with the name of the person who wrote it in Bloomerang. DonorOS records the person who started the migration as its author.
- **Kind.** A phone interaction becomes a call, an email one an email, and an in-person one a meeting. Any other is a note, with its channel as its subject when it has no subject of its own. An interaction's purpose is kept in its text.
- **Mass emails** are left out: each was sent to many people, and says nothing of one. The report counts them. A note with no text is left out and counted.

## What is not brought over

- Appeals, tributes, pledge and recurring donation schedules, and wallet items.
- Custom fields, relationships, tasks, and attachments.
- The engagement score and the giving totals Bloomerang works out, which DonorOS works out from the gifts.
- Card and bank details.

## How it reads

- Constituents are read in order of their IDs. Transactions, notes, and interactions are read in the order they were created, so that one added while they are read comes at the end. Funds and campaigns cannot be sorted, and are read in Bloomerang's own order.
- Bloomerang gives at most 50 records to a request. A constituent's other email addresses and phone numbers, and a page's soft credits and refunds, are read in requests of their own, a page's worth at a time.
- Records created at one moment are remembered by their IDs, so that none is read twice. More than 5,000 created at one moment, or more than 5,000 funds or campaigns, stop the read with that reason.
- When Bloomerang says it has taken as many requests as it allows, reading waits as long as Bloomerang asks and carries on by itself. When Bloomerang cannot be reached, it asks again in a minute. A refused key waits for you to correct it and carry on.
- Nothing Bloomerang answers is stored, logged, or repeated in a message. Each amount is read as the exact number Bloomerang wrote, never through a floating-point number.

## What a live database confirms

These follow the published reference, and are to be checked against a live database before this notice is removed:

- The API answers at `https://api.bloomerang.co/v2`, or at the address you set.
- Transactions, notes, and interactions sorted by when they were created, oldest first, come in the same order on every page, those created at one moment included.
- A list filtered by IDs takes them separated by `|`.
- How long Bloomerang asks a client to wait when it has taken too many requests.
- The names Bloomerang gives payment methods, interaction channels, and designation types, which decide what each becomes.

## Check your work

```sh
php artisan donoros:extension:check bloomerang
vendor/bin/pest extensions/bloomerang/tests
```

The first reads the files and reports any rule that is broken. The second runs the tests with the extension enabled. Its tests use `DonorOS\Bloomerang\Testing\FakeBloomerang`, which answers as Bloomerang's reference describes and fails any request it was not prepared for, and so any that would change a record.

`AGENTS.md` states the rules in short. `docs/building-extensions.md` explains them.
