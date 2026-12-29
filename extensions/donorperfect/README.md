# DonorPerfect

Reads codes, donors, gifts, contacts, and narratives from DonorPerfect for a migration to DonorOS, either over its API or from the CSV files it exports. It only reads: it sends no request that would change a record in DonorPerfect, writes to none of the files, and keeps no table of its own. It is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done.

This extension is part of DonorOS. It is not made, endorsed, or supported by the makers of DonorPerfect, and the name is used only to say what it reads.

> **Pending verification.** Reading exported files has been checked against one organization's gift export, with the totals agreeing to the cent. Reading over the API, and reading the files of a full export, are written from version 7.2 of DonorPerfect's API manual, of June 2026, and tested against a stand-in, and have not yet been run against a live account. Until they have, run a migration on a copy of your DonorOS database first, and compare its report with DonorPerfect before you import. [What a live account confirms](#what-a-live-account-confirms) lists what is still to check.

## Choose how to read it

| | Exported files | The API |
| --- | --- | --- |
| Needs | CSV files you export, in a folder DonorOS can read | An API key from DonorPerfect |
| Use it when | The API is closed or was never turned on for you, or you want to look through what will be read first | The API answers, and you would rather not handle files |
| Holds | What the files hold | Everything listed below |

Both become the same records in DonorOS, with the same IDs. When a folder is set, the files are read and the API is not asked.

## Read exported files

1. **Make an export template** for gifts under **Settings > Export Templates**, with these columns: `GIFT_ID`, `DONOR_ID`, `RECORD_TYPE`, `AMOUNT`, `GIFT_DATE`, `GIFT_TYPE`, `REFERENCE`, `GL_CODE`, `CAMPAIGN`, `SOLICIT_CODE`, `GIFT_NARRATIVE`, `SPLIT_GIFT`, `GLINK`, `ALINK`, `FMV`, `ANONGIFT`, `RCPT_DATE`, and `CURRENCY` if you have it. `RECORD_TYPE` is required: without it a pledge looks the same as a gift, and the file is refused. Without `ALINK`, a gift adjusted between two migrations is recorded a second time by the second one.
2. **Make another for donors**, with `DONOR_ID`, `ORG_REC`, `TITLE`, `FIRST_NAME`, `MIDDLE_NAME`, `LAST_NAME`, `SUFFIX`, `ADDRESS`, `ADDRESS2`, `CITY`, `STATE`, `ZIP`, `COUNTRY`, `EMAIL`, `HOME_PHONE`, `MOBILE_PHONE`, `BUSINESS_PHONE`, `NOMAIL`, `NOMAIL_REASON`, `NO_EMAIL`, `DECEASED`, `NARRATIVE`, `CREATED_DATE`, and `MODIFIED_DATE`.
3. **Export each** from **Reports > Report Center > Listings > Export to File**: Main/Bio Data for donors, Gift/Pledge Transactions for gifts, and Contact Transactions for contacts. Take everyone, with a selection of Donor ID greater than 0, **Include "NO MAIL" Names** ticked, and the dates cleared. For gifts, tick **Include Linked Gifts**. Tick **Export to Excel (CSV)** each time. Leave **Update Contact Manager** off: it would add a contact to everyone exported.
4. **Export the codes** from **Settings > Code Maintenance**, with **Show only** set to all fields, and save them as CSV.
5. **Put the files in one empty folder**, one file of each kind. Any name will do: DonorOS tells what a file holds from its columns. The files of the full export that DonorPerfect Support prepares can be put there as they are, unzipped.

A gift file alone is enough to begin. If its template has the donor's columns and the description of each code (`GL_CODE_DESCR` and so on), donors, funds, and campaigns are taken from it. Donors with no gift are then missing, as are contacts and narratives.

Two files that hold the same record are refused, and named. So is a line with more values than the file has columns. A file DonorOS has no use for is left alone, and **Test connection** names it.

With Docker Compose, the folder has to be opened to the application and its queue worker. Put this in `docker-compose.override.yml` beside `docker-compose.yml`:

```yaml
services:
    app:
        volumes:
            - ./donorperfect:/imports/donorperfect:ro
    worker:
        volumes:
            - ./donorperfect:/imports/donorperfect:ro
```

The containers run as `www-data`, which must be able to read the folder and its files. The files hold your donors' details: keep them off shared drives, and delete the folder once the migration is done.

## Read over the API

Ask DonorPerfect for an API key. It could change any record: DonorOS only reads with it, and keeps it in the environment, never in its database.

## Turn it on

1. Add `donorperfect` to `DONOROS_ENABLED_EXTENSIONS` in `.env`:

   ```ini
   DONOROS_ENABLED_EXTENSIONS=donorperfect
   ```

2. Put one of these in `.env.extensions` beside `.env` when DonorOS runs with Docker Compose, or in `.env` when it does not:

   ```ini
   EXT_DONORPERFECT_EXPORT_PATH=/imports/donorperfect
   EXT_DONORPERFECT_API_KEY=your-key
   ```

3. Restart DonorOS. Settings → Imports lists DonorPerfect, and **Test connection** says how many donors it can read.

| Variable | Default | What it is |
| --- | --- | --- |
| `EXT_DONORPERFECT_EXPORT_PATH` | none | The folder of exported files, as the application sees it |
| `EXT_DONORPERFECT_API_KEY` | none | The API key, as DonorPerfect gave it |
| `EXT_DONORPERFECT_API_URL` | `https://www.donorperfect.net/prod/xmlrequest.asp` | Where DonorPerfect's API answers. Change it only if DonorPerfect gives you another address |

On a public demo no source is offered, whatever is set.

## Before you start

- **Choose a default fund** in Settings → Organization. A gift with no General Ledger code goes to it.
- **Read [Migrating to DonorOS](../../docs/migrating.md)**, which explains the dry run, the report, and how to correct what was left out.
- **Changes made while DonorPerfect is read.** A donor or gift added during the migration is read if its turn has not passed. A change to one already read is not seen. Finish entry first, or run the migration again afterward for what was added. Files that change while they are read are read again from the beginning.

## What each record becomes

| In DonorPerfect | In DonorOS |
| --- | --- |
| General Ledger code | A fund, named by the code's description, with the code |
| Campaign | A campaign, with its dates, goal, and whether it is active |
| Solicitation | A campaign within each campaign its gifts name, or one of its own |
| Donor | A person or an organization. A couple in one record becomes two people in one household |
| Gift | A gift, split between funds when DonorPerfect splits it |
| Contact | A call, an email, a meeting, or a note on the constituent's timeline |
| Narrative | A note on the constituent's timeline |

Each record keeps its DonorPerfect ID, so a later migration finds it again. A campaign keeps `C-` and its code, a solicitation `S-` and its code, a contact `C-` and its number, and a narrative `D-` and its donor's.

### Funds and campaigns

- **Codes of one description** each keep their code in their name, so that they can be told apart.
- **Solicitations.** DonorPerfect does not say that a solicitation belongs to a campaign: each gift names both, or either. A gift in DonorOS names one campaign, which may be part of a larger one. So Spring Appeal, used with Annual Fund, becomes Spring Appeal within Annual Fund. A solicitation used with several campaigns becomes one in each, and its goal is then left out, as it was set once for all of them.
- **A name for each.** Where you choose a campaign for a gift, DonorOS shows its name and not what it is part of. So a campaign keeps its name, and a solicitation whose name another would share says which it is: Spring Appeal (Annual Fund) within Annual Fund, Spring Appeal (solicitation) within a campaign that is also named Spring Appeal, and Spring Appeal (solicitation, no campaign) for gifts that name no campaign when a campaign has that name. Rename any of them in DonorOS after the import: a later migration finds a campaign by its ID and leaves its name as it is.
- **`SEE_SPLIT`** is what DonorPerfect writes on a split gift in place of a code. It is not a fund or a campaign, and a gift that names it is taken to name none.
- **Sub-solicitations** are not brought over.

### Donors

- **Couples.** A first name such as "Marcus and Elena" or "Marcus & Elena" names two people. The first keeps the donor's ID, its gifts, its email address, and its phone numbers. The second takes the ID with `-2` after it. The first is the household's primary member and the second their spouse, so that a joint statement names both. Both have the address and the preferences. A first name that names more than two people is left as it is, and the check sets the row aside for you to correct. Review the couples in the check before you import.
- **Organizations** are the records with `ORG_REC` set to yes.
- **No mail.** DonorPerfect marks a donor for no mail both when they asked for none and when their address is wrong. Only the first is a wish, so only that is kept as one. When the reason is a bad address or no forwarding address, the address is left out and counted. When the reason is a missing address or ZIP code, nothing is marked. With any other reason, or none, no mail is kept. What a reason means is read from your own description of its code. DonorPerfect's codes `BA`, `FA`, and `NZ` are taken for a bad address, no forwarding address, and a missing ZIP code only where nothing describes them.
- **No email** is kept as it is.
- **Email addresses and phone numbers.** DonorOS keeps one of each: the first email address, and the home, mobile, or business number, in that order. The import page counts the people who have more.
- **Deceased** donors are marked deceased. On a record of two people the mark does not say which of them died, so neither is marked, and it is counted.
- **Not brought over:** the spouse field, the optional line, professional titles, flags, whether a donor asks to be anonymous everywhere, other addresses, links between donors, and the organization's own fields.

### Gifts

- **Record types.** DonorPerfect keeps gifts, pledges, credits, and the history of its corrections in one table. Only a line of type `G`, money given, becomes a gift. The others are left out and counted, so that nothing is counted twice:

  | Type | What it is | What happens |
  | --- | --- | --- |
  | `G` | A gift, or a payment toward a pledge | A gift |
  | `M` | The total of a split gift | Its parts come over, as one gift |
  | `S` | A soft credit | Comes over with the gift it credits |
  | `P` | A pledge | Left out |
  | `A`, `H` | The earlier amount of an adjusted gift, and the adjustment | Left out. The gift comes over at the amount it stands at now, under the ID it had at first |
  | `C`, `J` | A voided gift | Left out |
  | `N`, `R`, `Y` | A notification, a failed payment, and a pending payment | Left out |

- **Gifts adjusted later.** DonorPerfect gives an adjusted gift a new ID. A second migration finds it by its first ID, and leaves the gift on file as it is: adjust it in DonorOS too.
- **Gifts of $0.00** are left out and counted. A negative amount is set aside by the check, as DonorPerfect does not say which gift it takes from.
- **Payment method.** It is read from the description of the gift's type, and then from the code. Check, cash, card, bank transfer, donor-advised fund, stock, and in kind are known. PayPal and anything else are recorded as other. A type left blank takes the choice made when the migration starts.
- **Reference.** For a check it is the check number. Any other reference is left out.
- **What the donor received.** Fair market value is taken as the value of what the donor received. On a gift of stock or in kind, a value as large as the gift is what was given was worth, and is left out.
- **Acknowledgement.** A gift with a receipt date was acknowledged before it reached DonorOS, and is never receipted. For the others, the choice made when the migration starts applies.
- **Soft credits.** DonorOS keeps one soft credit to a gift, for no more than its amount and never to its own donor. A split gift keeps one for all of it. Any other is left out and counted.
- **Card and bank details.** None is read. Only the method comes over.

### Contacts and narratives

- **Author.** Each contact begins with who recorded it in DonorPerfect. DonorOS records the person who started the migration as its author.
- **Mailings.** A contact with no comment, such as those DonorPerfect adds when a letter is sent to many people, is left out and counted. So is one that is due and not completed: enter those as tasks in the system you use for them.
- **Narratives** are dated the day the donor's record was last changed, as DonorPerfect does not date them.

## What is not brought over

- Pledges and their schedules, recurring gift schedules, tributes, events, and volunteers.
- The organization's own fields, flags, links, and attachments.
- The totals DonorPerfect works out, which DonorOS works out from the gifts.
- Card and bank details.

## How it reads

- Over the API, each request is one SELECT statement from the tables this source lists. Any other statement, and any procedure that changes records, is refused before it is sent.
- Donors, gifts, and contacts are read in order of their IDs, 250 at a time.
- A column your organization does not have is not asked for: one record of each table is read first, to see which it has.
- When DonorPerfect cannot be reached or its service is down, reading waits five minutes and asks again by itself, up to five times. When it turns the request away, reading stops until you carry on.
- The key travels in the address of each request, as DonorPerfect asks. DonorOS never logs that address or repeats it in a message.
- Nothing DonorPerfect answers is stored or logged. Each amount is read as text, never through a floating-point number.

## Upload a file instead

Settings → Imports also takes these files one at a time, with their columns matched for you. Use it to add a few records. For a whole database, read the folder: an uploaded gift file has to hold only gifts, as pledges and other record types are not left out of it, and couples are set aside rather than split.

## What a live account confirms

These are to be checked against a live account, or a full export, before this notice is removed:

- The API answers at the address above, with the key as it was given.
- A gift adjusted in DonorPerfect itself is recorded as the manual describes for the API: the earlier line becomes type `A`, and the gift as it stands is a new line that holds the earlier ID in `ALINK`. A soft credit of an adjusted gift is counted when it still names the earlier line.
- A soft credit for a split gift holds the ID of the main gift in `GLINK`.
- `RCPT_DATE` is set only once a gift has been receipted.
- The column names in the files of a full export and in the codes exported from Code Maintenance.
- Whether text over the API arrives whole, however long it is.

## Check your work

```sh
php artisan donoros:extension:check donorperfect
vendor/bin/pest extensions/donorperfect/tests
```

The first reads the files and reports any rule that is broken. The second runs the tests with the extension enabled. Its tests use `DonorOS\DonorPerfect\Testing\FakeDonorPerfect`, which works out the answer to each statement and fails any it was not prepared for, and so any that would change a record.

`AGENTS.md` states the rules in short. `docs/building-extensions.md` explains them.
