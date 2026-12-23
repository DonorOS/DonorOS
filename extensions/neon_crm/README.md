# Neon CRM

Reads funds, campaigns, accounts, households, donations, pledge payments, and completed activities from Neon CRM over its API, for a migration to DonorOS. It only reads: it sends no request that would change a record in Neon CRM, and it keeps no table of its own. It is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done.

This extension is part of DonorOS. It is not made, endorsed, or supported by the makers of Neon CRM, and the name is used only to say what it reads.

> **Pending verification.** This source is written from version 2.12 of Neon CRM's published API reference and tested against a stand-in that answers as that reference describes. It has not yet been run against a live Neon CRM account. Until it has, run a migration on a copy of your DonorOS database first, and compare its report with Neon CRM before you import. [What a live account confirms](#what-a-live-account-confirms) lists what is still to check.

**If you receipt event registrations, memberships, or store orders, read [Money that is not a donation](#money-that-is-not-a-donation) first.** They are not brought over, and are not counted.

## Turn it on

1. In Neon CRM, find your organization ID in the settings, under **Organization Profile**, with the account information.
2. Under **User Management**, add a user for the migration, turn on its API access, and copy its API key. A key may do what its user may, so give this one permission to read accounts, donations, campaigns, activities, and system settings, and nothing else. Neon CRM's reference does not name a permission for every request: when one is refused, the import page says which.
3. Add `neon_crm` to `DONOROS_ENABLED_EXTENSIONS` in `.env`:

   ```ini
   DONOROS_ENABLED_EXTENSIONS=neon_crm
   ```

4. Put the ID and the key in `.env.extensions` beside `.env` when DonorOS runs with Docker Compose, or in `.env` when it does not:

   ```ini
   EXT_NEON_CRM_ORG_ID=your-organization-id
   EXT_NEON_CRM_API_KEY=your-key
   ```

5. Restart DonorOS. Settings → Imports lists Neon CRM, and **Test connection** names the organization the key reads.

| Variable | Default | What it is |
| --- | --- | --- |
| `EXT_NEON_CRM_ORG_ID` | none | The organization ID |
| `EXT_NEON_CRM_API_KEY` | none | The API key of a user in Neon CRM |
| `EXT_NEON_CRM_API_URL` | `https://api.neoncrm.com/v2` | Where Neon CRM's API answers. A trial account's is `https://trial.neoncrm.com/v2` |

On a public demo no source is offered, whatever is set.

## Before you start

- **Pause changes in Neon CRM** while the migration reads it, and online giving if you can. A gift entered for an account that was read already does not come over, nor does a later change to it. The source counts what it read against what Neon CRM says it holds. When it read fewer, it stops, lets go of what it read, and reads that kind again from the beginning once you carry on.
- **Allow time.** See [How long it takes](#how-long-it-takes).
- **Pause other uses of the API.** Neon CRM limits how many requests an organization makes at once, whoever makes them.
- **Read [Migrating to DonorOS](../../docs/migrating.md)**, which explains the dry run, the report, and how to correct what was left out.

## What each record becomes

| In Neon CRM | In DonorOS |
| --- | --- |
| Fund | A fund, with its name, its code, and whether it is active |
| Campaign | A campaign, with its name, code, dates, goal, and parent, and whether it is active. A goal of zero is no goal |
| Individual account | A person. The members of one Neon CRM household are in one household in DonorOS |
| Company account | An organization |
| Donation | A gift, or one for each payment when it was paid in several |
| Pledge payment | A gift, once it was received |
| Completed activity | A call, an email, a meeting, or a note on the timeline of each account it names |

Each record keeps its Neon CRM ID, so a later migration finds it again.

### Accounts

- **People and companies.** An individual who is linked to a company is still a person, and the link is not brought over. Neon CRM keeps a company's email address, phone number, and postal address with its primary contact, and they become the organization's. Its other contacts come over only when they have accounts of their own.
- **Two people in one account.** DonorOS keeps a person to a record. An account whose first name holds two, such as `Marcus & Elena`, is set aside in the report, and so are its gifts. Give each person an account in Neon CRM, and read it again.
- **Households.** Someone in more than one household joins the first, and the others are counted.
- **Email addresses and phone numbers.** DonorOS keeps one of each: the first email address, and the first number of the primary address. The import page counts the people who have more. An email address that is not written as one is left out and counted. A fax number is left out.
- **Postal address.** The primary address comes over, with its second to fourth lines as one. One with no street, or in a country DonorOS does not recognize, is left out and counted. Other addresses are not brought over.
- **Email preferences.** Someone who has declined email under Neon CRM's consent settings asks for no email in DonorOS. So does someone who has left email campaigns and is also set to receive no system email. Leaving email campaigns alone is not taken as a wish for no email at all, since it would stop their receipts too: it is counted, so review those people before you send a mailing.
- **Mail and phone.** Consent declined for mail or for phone calls comes over as do not mail or do not call. Do not solicit has no place in DonorOS, and is counted.
- **Deceased** people are marked deceased.
- **Merged accounts.** Neon CRM answers for an account that was merged with the one it became part of. That one comes over, and the other is counted.

### Donations

- **Only money received is a gift.** Each payment Neon CRM records as succeeded becomes a gift. One that is pending, processing, scheduled, deferred, held, failed, or canceled is left out and counted.
- **A donation paid in several payments** becomes a gift for each, on the day it was received. The first payment keeps the donation's ID, and each other takes the donation's ID and its own, such as `3004-9005`. A donation paid at once keeps the donation's date.
- **Pledges.** A pledge is a promise, and is counted. Each payment received toward it becomes a gift, to the pledge's fund and campaign. DonorOS does not link the gift to a pledge.
- **Split gifts.** Neon CRM gives each donation one fund, so no gift comes over split. A donation without a fund goes to the organization's default fund.
- **Refunds.** Neon CRM's API says that a payment was refunded, and not when or how much.
  - A payment refunded in full, or lost to a dispute, came to nothing. It is left out and counted, so the net total is right, but the giving and the refund do not show in the year each happened.
  - A payment refunded in part is set aside in the report, with its donation's ID and the words `partly refunded`. Look up what was kept in Neon CRM, and record that gift by hand.
  - A payment received for a donation marked refunded, canceled, or failed contradicts itself, and is set aside in the same way.
- **Payment method.** It is read from the name of the tender. Cash, check with its number, credit card, in kind, and DAFpay come over as they are, and wire transfer and e-check as a bank transfer. PayPal, and a tender of your own whose name says nothing DonorOS knows, are recorded as other.
- **Gifts in kind.** When the donation's amount is zero, the fair market value Neon CRM holds is the amount. A donation of zero of any other kind is left out and counted.
- **What the donor received.** The amount Neon CRM records as not deductible, or in Canada as the advantage, is taken as the value of what the donor received, and DonorOS works out the deductible amount from it.
- **Anonymous gifts.** A donation that hides the donor's name is anonymous. One that hides only its amount is not.
- **Memo.** The payment's note, with the donation's purpose and whom it honors or remembers, which an import has no field for.
- **Acknowledgement.** Neon CRM's API holds an instruction to send an acknowledgement, and not whether one was sent. The choice made when the migration starts applies to every gift.
- **Soft credits.** A soft credit comes with its donation, to the account it credits. DonorOS keeps one to a gift, none to the gift's own donor, and none for more than the gift. Any other is counted, as are those on pledges, events, and memberships.
- **Card and bank details.** None is read into a row. Only the method and a check's number come over.

### Money that is not a donation

Neon CRM also records the fees of event registrations, memberships, and store orders. They are not donations, and this source does not read them or count them. DonorOS has no place in its core for events, memberships, or a store.

Part of such a payment may be deductible. If you have receipted them as gifts, or report them with your giving, the totals in DonorOS will be lower than the ones you know by that amount. Before you migrate, export them from Neon CRM with its reports, decide with your accountant which part of each was a gift, and import those as a CSV file.

### Activities

- **Completed ones only.** An activity is a note when its status, or your own custom status, is Completed and its date is not still to come. Any other is a task, and is counted.
- **Author.** Each begins with who entered it in Neon CRM, when Neon CRM gives a name. DonorOS records the person who started the migration as its author.
- **Kind.** The activity's type decides it: one that names a call, an email, or a meeting or visit is that, and any other is a note. The type is kept in its text.
- **Several accounts.** An activity that names several accounts is a note about each.
- **Private notes.** Neon CRM's API does not say that an activity is private. If yours hold what everyone with access to DonorOS should not read, leave activities out of the migration.

## What is not brought over

- Event registrations, memberships, store orders, volunteers, grants, and prospects.
- Pledges and recurring donation schedules themselves. A recurring schedule stays with Neon CRM until you end it there, so plan for the donors who give through one.
- Purposes, as funds. A purpose narrows a fund, and is kept in the gift's memo. Sources and solicitation methods are not kept.
- Account notes, relationships, and attachments, which Neon CRM's API does not give.
- Custom fields, individual and company types, logins, preferred names, and social media pages.
- Card and bank details.

## How it reads

- **In order of IDs.** Accounts and activities are found through Neon CRM's search, which can ask for the records after the last one read, so that one deleted earlier moves nothing. Before each page, Neon CRM is asked how many records it holds up to there. More than were read stops the migration.
- **By account.** Neon CRM's API lists donations by account, so they are read one account at a time, with the pledges first. Its lists of donations, pledges, and soft credits have page numbers only. Each record is counted once, and the count compared with the total Neon CRM gives.
- **The searches are posts.** Neon CRM takes a search as a `POST`. The two this source makes, of accounts and of activities, are the only requests it makes that are not a `GET`, and they change nothing.
- **Within the limits.** Neon CRM allows five requests at once to an endpoint, and one search. This source makes at most three to an endpoint, and one search.
- When Neon CRM says it has taken as many requests as it allows, or cannot be reached, reading waits and carries on by itself. A refused key or a missing permission waits for you to correct it and carry on.
- Soft credits are kept in the cache while the gifts are read, as IDs and amounts only, for at most seven days.
- Nothing Neon CRM answers is logged or repeated in a message. Each amount is read as the exact number Neon CRM wrote, never through a floating-point number.

### How long it takes

Neon CRM gives the details of most records one at a time, so the time follows from the number of accounts. For 10,000 accounts and 50,000 donations:

| What is read | Requests |
| --- | --- |
| Each account, and each person's household | up to 20,000 |
| Each account's pledges and donations | 20,000 |
| Further pages, for accounts with more donations than fit on one | up to 2,500, at 20 to a page |
| Each pledge's payments | one for each pledge |
| Each activity | one for each activity |

With three requests to an endpoint at once, and half a second for each answer, that is about an hour and a half, and three minutes more for each 1,000 activities. The half second is an assumption and not a measurement: at a second for each answer it is about three hours. It runs on the queue, and nobody needs to wait beside it.

## What a live account confirms

These follow the published reference, or fill in what it leaves out, and are to be checked against a live account before the notice above is removed.

Finding the records:

- A search calls the IDs `Account ID` and `Activity ID`, or something close to it, and takes "greater than" and "less than or equal to" for them, compared as numbers. If it does not, the migration stops and says so.
- A search of the accounts finds companies as well as individuals. If it does not, the report counts the accounts it did not find.
- The lists of funds and campaigns include the inactive ones. If they do not, the gifts to them are set aside for want of a fund or a campaign.
- What Neon CRM answers for an account that was merged, for an account with no household, and for one with no pledges.
- Which permissions the user of the key needs.

Reading the gifts:

- An account's list of donations gives each with its payments. If it does not, each donation is read again on its own, which adds a request for each.
- Whether payments toward a pledge are listed among the donations too. They come over once either way.
- The amount of a donation includes the fee a donor covered.
- A payment refunded in part keeps the amount it had before the refund.
- An account's lists of donations and pledges hold only its own. One that another account gave is counted, and read with that account.
- A donation made for an event registration or a membership is not listed among an account's donations.
- A soft credit on a pledge payment names the payment's ID.

Reading the rest:

- The name of the completed status of an activity, and that an activity says who entered it by name. A number is not shown.
- Notes are plain text, and not HTML.
- What it means that an address is marked as not valid. Such an address comes over.
- How long Neon CRM asks a client to wait when it has taken too many requests. DonorOS waits a minute when it does not say.

## Check your work

```sh
php artisan donoros:extension:check neon_crm
vendor/bin/pest extensions/neon_crm/tests
```

The first reads the files and reports any rule that is broken. The second runs the tests with the extension enabled. Its tests use `DonorOS\NeonCrm\Testing\FakeNeonCrm`, which answers as Neon CRM's reference describes and fails any request or parameter it was not prepared for, and so any that would change a record.

`AGENTS.md` states the rules in short. `docs/building-extensions.md` explains them.
