# Virtuous

Reads projects, campaigns, contacts, gifts, and contact notes from Virtuous over its API, for a migration to DonorOS. It only reads: it sends no request that would change a record in Virtuous, and it keeps no table of its own. It is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done.

This extension is part of DonorOS. It is not made, endorsed, or supported by the makers of Virtuous, and the name is used only to say what it reads.

> **Pending verification.** This source is written from Virtuous's published API reference and tested against a stand-in that answers as that reference describes. It has not yet been run against a live Virtuous account. Until it has, run a migration on a copy of your DonorOS database first, and compare its report with Virtuous before you import. [What a live account confirms](#what-a-live-account-confirms) lists what is still to check.

## Turn it on

1. In Virtuous, create an API key under Settings → Connectivity → API Keys. It needs to read contacts, gifts, projects, campaigns, segments, and notes.
2. Add `virtuous` to `DONOROS_ENABLED_EXTENSIONS` in `.env`:

   ```ini
   DONOROS_ENABLED_EXTENSIONS=virtuous
   ```

3. Put the key in `.env.extensions` beside `.env` when DonorOS runs with Docker Compose, or in `.env` when it does not:

   ```ini
   EXT_VIRTUOUS_API_KEY=your-key
   ```

4. Restart DonorOS. Settings → Imports lists Virtuous, and **Test connection** names the organization the key reads.

| Variable | Default | What it is |
| --- | --- | --- |
| `EXT_VIRTUOUS_API_KEY` | none | The API key. It is read from the environment and never stored |
| `EXT_VIRTUOUS_API_URL` | `https://api.virtuoussoftware.com` | Where Virtuous's API answers |

On a public demo no source is offered, whatever key is set.

## Before you start

- **Pause changes in Virtuous** while the migration reads it. Virtuous hands records over a page at a time, by position, and a record deleted from a page already read moves the rest along by one. The source counts what it read against what Virtuous said it held when reading began. When they differ, it stops, lets go of what it read, and reads that kind again from the beginning once you carry on.
- **Read [Migrating to DonorOS](../../docs/migrating.md)**, which explains the dry run, the report, and how to correct what was left out.

## What each record becomes

| In Virtuous | In DonorOS |
| --- | --- |
| Project | A fund, with its name, code, description, and whether it is active. Its external accounting code is the fund's GL code. A project within another becomes a fund of its own |
| Campaign | A campaign, with its name, description, dates, giving goal, and whether it is archived. A goal of zero is no goal |
| Household contact | A household, with each of its individuals as a person in it, at the contact's address |
| Any other contact, such as an organization or a foundation | An organization at the contact's address, and each individual it lists as a person of their own, in a household of their own, with no address. Each is a contact of the organization on both profiles |
| Gift | A gift, split between funds as it was designated to projects |
| Contact note | A note on the timeline of the constituent its contact's records go to |

### Contacts

- **IDs.** Virtuous numbers contacts and individuals separately, so DonorOS keeps an organization's ID as `C-` and the contact's ID, and a person's as `I-` and the individual's ID. A later migration finds each again by that ID.
- **Email addresses and phone numbers.** The primary one of each kind comes over, or the first when none is primary. The others are listed with the row, and the import page counts the people who have more than one. An archived email address or phone number is left out.
- **Email preferences.** Someone unsubscribed from all email in Virtuous asks for no email in DonorOS. Nothing narrower is brought over: the opt-in of each address, and an opt-out of one channel or one list, stay in Virtuous. Review them there before your first mass email or mailing from DonorOS.
- **Archived contacts** are brought over, with their giving. Deceased individuals are marked deceased.
- **Merged contacts** are left out: the contact each was merged into is read in its place. The report counts them.
- **Couples.** The individual Virtuous marks as primary becomes the household's primary member, and the one it marks as secondary their spouse, so that a joint statement names both. Anyone else comes in as another member of the household: set their role on their profile.
- **A household contact with no individual** is left out and counted, and any gift to it is set aside, as it has no one to credit.

### Gifts

- **Who gave it.** A household contact's gift is credited to the individual it names, or to the household's primary individual when it names no one. An organization's gift stays with the organization, even when it names one of its people, so that a corporate or foundation gift is not moved onto a member of its staff.
- **Funds.** A gift designated to several projects becomes one gift with a part for each, to the cent. A gift with no designation, or whose designations do not add up to its amount, comes in whole to your default fund.
- **Campaign.** A gift's campaign is the campaign of its segment. The source looks each segment up in Virtuous once.
- **Payment method.** Cash, check, credit card, EFT (as a bank transfer), and stock come over as they are, and a non-cash gift as a gift in kind. Any other gift type is recorded as other. A gift of stock or in kind keeps Virtuous's description of what was given, or its notes when there is none.
- **Tax-deductible.** A gift Virtuous marks as not tax-deductible is recorded with nothing deductible. For any other, DonorOS works out the deductible amount as it does for a gift entered by hand.
- **Receipts.** A gift with a receipt date in Virtuous is recorded as acknowledged before it reached DonorOS, and is never receipted again. For the others, the choice made when the migration starts applies.
- **Currency.** A gift in a currency other than your organization's is set aside: an import converts no amount.
- **Reversals.** A reversing transaction becomes a refund of the gift it names. One whose answer from Virtuous does not name that gift is set aside with the reason, for you to record by hand: the gift is never guessed from the transaction's notes.
- **Donor-advised funds and employer matches.** The gift stays credited to the contact Virtuous credits, so that totals agree. The organization it passed through is not brought over, and Virtuous's API reports no soft credits. Review these gifts after the migration, and add a soft credit where the person behind a gift should be recognized.

### Notes

- **Author.** Each note begins with the name of the person who wrote it in Virtuous. DonorOS records the person who started the migration as its author.
- **Kind.** A note whose type speaks of a call, an email, or a meeting or visit is logged as that kind of contact, and any other as a note. A type DonorOS has no kind for is kept as the note's subject.
- **Date.** The note's own date, or the day it was written when it has none.
- **Private notes** are left out. The report counts them, and keeps no word of them. A note with no text is left out and counted.

## What is not brought over

- Pledges, recurring gift schedules, tributes, and premiums. A payment made toward a pledge or a recurring gift comes over as a gift.
- Communications and segments, other than to find a gift's campaign.
- Tags, custom fields, relationships between contacts, and events. An individual listed under an organization is joined to it, as above.
- The organization a gift passed through, as above.
- Card and bank details. The source reads none into a row.

## How it reads

- Each kind is read in order of its records' IDs, 500 to a request.
- Before the gifts, and again before the notes, the source reads every contact once to learn whom each contact's records go to. It keeps that list of IDs in DonorOS's cache while the run lasts, for seven days at most, with no name or contact detail in it. If the cache lets it go, it is read again, and the gifts or notes carry on from where they stood.
- When Virtuous says it has taken as many requests as it allows, reading waits as long as Virtuous asks and carries on by itself. When Virtuous cannot be reached, it asks again in a minute. A refused key waits for you to correct it and carry on.
- Nothing Virtuous answers is stored, logged, or repeated in a message. Each amount is read as the exact number Virtuous wrote, never through a floating-point number.

## What a live account confirms

These follow the published reference, and are to be checked against a live account before this notice is removed:

- A query with no conditions, sorted by ID, returns every record of its kind, archived contacts included.
- A gift's segment names its campaign.
- A reversing transaction names the gift it reverses as `reversedGiftId`. Until that is seen, expect reversals to be set aside.
- Contact method types name the kind of method, such as Home Email or Mobile Phone.
- How an organization's gift that names one of its people in `contactIndividualId` is meant: as the organization's gift or as that person's. This source credits every such gift to the organization.

## Check your work

```sh
php artisan donoros:extension:check virtuous
vendor/bin/pest extensions/virtuous/tests
```

The first reads the files and reports any rule that is broken. The second runs the tests with the extension enabled. Its tests use `DonorOS\Virtuous\Testing\FakeVirtuous`, which answers as Virtuous's reference describes and fails any request it was not prepared for, and so any that would change a record.

`AGENTS.md` states the rules in short. `docs/building-extensions.md` explains them.
