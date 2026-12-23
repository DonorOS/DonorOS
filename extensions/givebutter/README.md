# Givebutter

Reads funds, campaigns, contacts, households, transactions, and notes from Givebutter over its API, for a migration to DonorOS. It only reads: it sends no request that would change a record in Givebutter, and it keeps no table of its own. It is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done.

This extension is part of DonorOS. It is not affiliated with Givebutter.

This extension is part of DonorOS. It is not made, endorsed, or supported by the makers of Givebutter, and the name is used only to say what it reads.

> **Pending verification.** This source is written from Givebutter's published API reference and tested against a stand-in that answers as that reference describes. It has not yet been run against a live Givebutter account. Until it has, run a migration on a copy of your DonorOS database first, and compare its report with Givebutter before you import. [What a live account confirms](#what-a-live-account-confirms) lists what is still to check.

## Turn it on

1. In Givebutter, open **Settings**, then **Integrations**, then **API Keys**, and create a key. The key could change any record: DonorOS only reads with it, and keeps it in the environment, never in its database.
2. Add `givebutter` to `DONOROS_ENABLED_EXTENSIONS` in `.env`:

   ```ini
   DONOROS_ENABLED_EXTENSIONS=givebutter
   ```

3. Put the key in `.env.extensions` beside `.env` when DonorOS runs with Docker Compose, or in `.env` when it does not:

   ```ini
   EXT_GIVEBUTTER_API_KEY=your-key
   ```

4. Restart DonorOS. Settings → Imports lists Givebutter, and **Test connection** says how many campaigns the key reads, for you to know the account by.

| Variable | Default | What it is |
| --- | --- | --- |
| `EXT_GIVEBUTTER_API_KEY` | none | The API key |
| `EXT_GIVEBUTTER_API_URL` | `https://api.givebutter.com` | Where Givebutter's API answers, without its version |

On a public demo no source is offered, whatever key is set.

## Before you start

- **Pause changes in Givebutter** while the migration reads it, as far as you can. Givebutter hands records over by page number, and a record deleted from a page already read moves the rest along by one. The source counts what it read against what Givebutter said it held. When a record may have been missed, it stops, lets go of what it read, and reads that kind again from the beginning once you carry on.
- **Allow time for the notes.** Givebutter lists activities for one contact at a time, so the notes take at least one request for each contact, and Givebutter allows 500 requests a minute. Twenty thousand contacts take 40 minutes at the least.
- **Read [Migrating to DonorOS](../../docs/migrating.md)**, which explains the dry run, the report, and how to correct what was left out.

## Which amount is the gift

A Givebutter transaction has several amounts. The gift is what the donor gave to your organization, and it is read from `amount` alone.

| Givebutter's field | What it is | In DonorOS |
| --- | --- | --- |
| `amount` | What the donor chose to give | The gift |
| `fee_covered` | The part of the processing fee the donor paid | Counted in the report, and not added |
| `fee` | The processing fee | Not used |
| `donated`, `payout` | What was left after fees, and what was paid out | Not used |
| A tip to Givebutter | The donor's payment to Givebutter | Never part of the gift |

For example, Nora Vale gives $100.00, covers a fee of $3.20, and adds a tip of $12.00 for Givebutter. Her card is charged $115.20.

- When Givebutter reports an `amount` of 100.00 and a `fee_covered` of 3.20, DonorOS records **$100.00**. Nora also paid the $3.20 on your behalf. The report counts it, under fees donors covered.
- When Givebutter reports an `amount` of 103.20, which already holds the fee, DonorOS records **$103.20**.
- The $12.00 is recorded in neither. If a transaction's lines show that its amount holds a tip, the tip is taken off and counted.
- When a donor gives $100.00 and covers nothing, DonorOS records $100.00, whatever Givebutter kept of it.

**Why the fee is not added.** A fee the donor chose to cover is part of what they gave. Givebutter's reference does not say whether `amount` already holds it, and adding it to an amount that does would record more than was given. So a gift may be recorded for too little, by the covered fee and no more, and never for too much. Compare one transaction with a covered fee against Givebutter before you import.

### Tickets and other purchases

A transaction may pay for tickets, auction items, or goods beside a donation. What was paid for something of value is not a donation. Its lines say what it was for, and `fair_market_value_amount` what the donor received was worth.

| The transaction | What is recorded |
| --- | --- |
| A donation alone | The whole amount |
| Purchases, with a fair market value below the amount | The whole amount, with that value as what the donor received |
| Purchases with a donation, and no such value | The donation alone. The purchase is left out and counted |
| Purchases alone, and no such value | Nothing. The transaction is left out and counted |
| Nothing paid, such as a free ticket | Nothing. The transaction is left out and counted |

A fair market value of zero, or of the whole amount, beside a purchase counts as no value: the first is taken for one that nobody set, and the second says that the whole amount was a purchase.

For example, a donor pays $150.00: $100.00 for a gala seat and $50.00 as a donation. If Givebutter says the evening was worth $40.00, DonorOS records $150.00 with $40.00 received in return, which leaves $110.00 deductible. If Givebutter gives no value, DonorOS records $50.00.

The deductible amount is Givebutter's `tax_deductible_amount` when it fits the gift that is recorded. Otherwise DonorOS works it out from the amount and the value received. None is made up.

## What each record becomes

| In Givebutter | In DonorOS |
| --- | --- |
| Fund | A fund, with its name and code |
| Campaign | A campaign, with its title, code, goal, end date, and whether it is active. A goal of zero is no goal |
| Contact | A person or an organization. People in one Givebutter household are in one household in DonorOS |
| Transaction | A gift, to its fund and its campaign, with a refund after it when it was refunded |
| Note on a contact | A note on the constituent's timeline |
| Logged activity | A call, an email, a meeting, or a note on the constituent's timeline |

Each record keeps its Givebutter ID, so a later migration finds it again. A refund keeps `R-` and its transaction's ID, an activity `A-` and its ID, and the note on a contact `N-` and the contact's ID.

A fund or campaign code of more than 32 characters is left off, as DonorOS keeps none that long. Gifts are matched by ID, so nothing else changes.

### Contacts

- **People and companies.** An individual becomes a person, and a company an organization. The company named on a person's record is not brought over, and no link is made between the two.
- **Contacts with no name** are left out and counted. A gift from one is set aside, with the reason, for you to name its donor.
- **Households.** Each person is a constituent of their own. An organization is never in a household.
- **Email addresses and phone numbers.** DonorOS keeps one of each: the primary one, or the first that is valid. The import page counts the people who have more. An address that is not valid, and a phone number of more than 32 characters, is left out and counted.
- **Postal address.** The primary address comes over, or the first that has a street. An address with no street, such as a postal code alone, is left out and counted.
- **Preferences.** A contact unsubscribed from mail, on a date Givebutter holds, asks for no mail. **Unsubscribed from email is not brought over.** Givebutter's subscription is to marketing email, and one who never subscribed looks the same as one who asked for none. In DonorOS, a person who asks for no email is not emailed even a receipt. Set it by hand for anyone who asked for none.
- **Archived** contacts come over as any other, as their gifts do. Givebutter's reference holds nothing that says a contact has died.

### Transactions

- **Which come over.** A transaction that succeeded, or that was refunded. Payments that failed, were canceled, or have not arrived are left out and counted, as is any with a status the source does not know.
- **Date.** The day it was made in the transaction's time zone, so that a gift made on the evening of December 31 stays in its year.
- **The donor** is the contact the transaction names. One that names no contact is set aside with its reason and the name it gave, and is never matched by name or by email.
- **Fund.** Givebutter names one fund for a transaction and none for its lines, so a gift is never split. A gift with no fund goes to your default fund.
- **Payment method.** Cash, check with its number, bank transfer, donor-advised fund, and stock come over as they are. A card, a digital wallet, and a card reader are recorded as a card. In kind and property are recorded as in kind. PayPal, Venmo, Cash App, and anything else are recorded as other.
- **Stock and gifts in kind** are described by the internal note on the transaction, or by the method alone when there is none. DonorOS records the amount Givebutter holds as the value.
- **Refunds.** Givebutter's reference marks a transaction as refunded, with a date and no amount. Givebutter's help center says that every refund is in full, so the refund is for the whole gift, on that date. One with no date is set aside.
- **Acknowledgement.** The API does not say on a transaction whether a donor was thanked. The choice made when the migration starts applies.
- **Card and bank details.** None is read into a row. Only the method comes over.

### Notes and activities

- **What comes over.** The note on a contact, and the notes, calls, emails, meetings, text messages, letters, volunteer activities, and completed tasks that people logged. What DonorOS has no kind for is a note, with what it was as its subject.
- **Author.** Each activity begins with the name of the person who logged it in Givebutter, when Givebutter gives it. DonorOS records the person who started the migration as its author.
- **The note on a contact** has no author and no date in Givebutter. It is dated the day the contact was last changed, and says so.
- **What is left out and counted.** Mass emails, texts, and mailings, the entries Givebutter writes itself (a gift received, a tag added), soft credits, and notes with no text.

## What is not brought over

- **Soft credits.** The API shows one only as an entry in a contact's activity, with neither the gift nor the amount. They are counted. Givebutter's transaction export has them: add them in DonorOS by hand.
- **Credit to a fundraiser or a team.** Givebutter names the owner of a fundraising page and does not tie them to a contact. The gifts are counted, and no one is matched by name.
- Pledges and recurring plans. The payments made toward them come over as gifts.
- Dedications, whether a gift was anonymous, custom fields, tags, tickets, and messages.
- Totals Givebutter works out, which DonorOS works out from the gifts.
- Card and bank details.

## How it reads

- Contacts and transactions are read in the order they were created, so that one added while they are read comes at the end. The other lists cannot be sorted, and are read in Givebutter's own order. A record that comes twice is dropped.
- When Givebutter says it holds fewer records than it did, or fewer were read than it said it held, that kind is read again from the beginning once you carry on. More than 5,000 records created at one moment stop the read with that reason.
- The households are read before the contacts, to learn who is in each. Which household each contact is in, by ID alone, is kept in the cache until the contacts are read.
- Givebutter gives at most 100 records to a request. When it says it has taken as many requests as it allows, reading waits as long as Givebutter asks and carries on by itself. When Givebutter cannot be reached, it asks again in a minute. A refused key waits for you to correct it and carry on.
- Nothing Givebutter answers is stored, logged, or repeated in a message, beyond the rows of the import. Each amount is read as the exact number Givebutter wrote, never through a floating-point number.

## What a live account confirms

These are where the published reference is silent or gives only a type, and are to be checked against a live account before this notice is removed:

- **Whether `amount` holds the covered fee.** One transaction with a covered fee settles it: compare `amount`, `fee`, `fee_covered`, `donated`, and `payout` with what the donor was charged. If `amount` does not hold it, the covered fee can be added to the gift.
- That no tip to Givebutter is in `amount`, and whether a tip appears among a transaction's lines.
- That amounts are in dollars and not in cents, and that a refunded transaction keeps its original amount.
- The words used for a transaction's status and for the kinds of its lines. This source knows `succeeded`, `authorized`, `canceled`, and `failed`, and `donation`, `fee`, and `tip`. It takes any other line that cost something for a purchase.
- Whether a disputed payment can be told from any other, and how a refund shows.
- Whether a fair market value that was never set is null or `0.00`, and what it holds for a gift in kind.
- What `transacted_at` and `timezone` hold for a gift entered by staff with a date alone.
- That sorting by `created_at` gives the oldest first, in the same order on every page, those created at one moment included.
- Whether the households come in pages, and with their contacts. The source reads them either way.
- Whether archived contacts are in the list of contacts, and what Givebutter answers for their activities.
- What an activity's `data` holds, and whether it has formatting to be removed.
- Which transactions the list gives when an account has chapters. The source asks for no other scope.

## Check your work

```sh
php artisan donoros:extension:check givebutter
vendor/bin/pest extensions/givebutter/tests
```

The first reads the files and reports any rule that is broken. The second runs the tests with the extension enabled. Its tests use `DonorOS\Givebutter\Testing\FakeGivebutter`, which answers as Givebutter's reference describes and fails any request it was not prepared for, and so any that would change a record.

`AGENTS.md` states the rules in short. `docs/building-extensions.md` explains them.
