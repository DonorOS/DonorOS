# Migrating to DonorOS

This guide is for the person who brings an organization's records into DonorOS from the system it used before: funds, campaigns, constituents and their households, past gifts, and notes. It covers two ways in, which share one set of rules:

- **CSV files**, exported from the other system and uploaded under Settings → Imports, one kind of record at a time.
- **A migration**, which reads every kind of record from a system that an extension connects DonorOS to, checks them together, and imports them in order.

Either way, nothing is saved to your records until DonorOS has checked every row, shown you what it found, and you have started the import. [The self-hosting guide](self-hosting.md#before-a-large-import) covers what the server needs before a large import, [Building an extension](building-extensions.md#import-sources) how to write a source for a system of your own, and [RFC 001](rfcs/001-domain-schema.md) the rules in full.

Importing takes the Admin role.

## How an import works

Every import goes through the same three steps.

1. **Staging.** The rows of a file, or the records of a system, are copied into tables that belong to the import. Your records are not touched.
2. **The check.** DonorOS reads every row and finds it new, already on file, or in need of attention, with the reason in plain words. The check writes to no record. It is a full dry run: what it says will be imported is what the import does.
3. **The import.** Once you have seen the findings and confirmed, the rows that passed are imported on the queue. Each becomes a record through the same rules as one entered by hand. A gift is posted to the ledger, and can afterwards be corrected only by a reversal, as any gift can.

A row with a problem is left out, and the rows after it are still imported. The import and its rows stay under Settings → Imports as the history of what was done. An uploaded file is not kept, and what DonorOS read from it is kept for 90 days after the import finishes, so that you can check the import and download the rows that were left out. After that each row keeps its outcome and its link to the record it became, and nothing of what the file held. An import that has not finished keeps what it read until it is finished or discarded.

## The order

A record that names another is imported after it:

1. Funds
2. Campaigns and appeals
3. Constituents and households
4. Historical gifts
5. Notes and contact history

A gift finds its donor, its fund, and its campaign among the records on file, so those come first. A migration keeps this order on its own. With files, upload them in this order and finish each import before starting the next.

## Legacy IDs

Keep the identifier each record had in the system it comes from, and match its column to the legacy ID field. DonorOS stores it with the record, and it does two things:

- **It ties records together.** A gift row names its donor by the constituent's legacy ID, and its fund and campaign by theirs.
- **It makes an import safe to repeat.** A row whose ID is on file is never imported a second time, whatever else you choose. A file can be uploaded again, and a migration run again, and only what is missing comes in.

A gift can also be found by its legacy ID in search.

IDs from an uploaded file and IDs from a connected system are kept apart, so that the same number from two systems names two records.

## Importing from CSV files

Open **Settings**, then **Imports**, and choose **New import**.

1. **Say what is in the file** and upload it. A file holds up to 10 MB and 50,000 rows, in UTF-8, UTF-16, or Windows-1252, delimited by commas, semicolons, tabs, or pipes.
2. **Match the columns.** DonorOS suggests a field for each column from its header and shows a few of its values. Of two columns that could hold the same field, it suggests the one whose header names it more plainly. Change a suggestion that is wrong, and leave a column on Ignore to leave it out. A file with the same headers as an earlier import starts from the matching chosen then.
3. **Read the findings.** The page shows how many rows are new, how many are already on file, and how many need attention, and lists the rows with the ones to fix first.
4. **Choose what happens to rows already on file**, where there is a choice, and start the import.
5. **Download the rows to fix.** They come back as they were uploaded, with an `import_error` column that gives each row's reason. Correct them in a spreadsheet and upload the file again.

Split an export of more than 50,000 rows into several files. Keep the rows of one gift in one file, and a refund in the same file as its gift or a later one.

### How values are read

- **Amounts** are read to whole cents: `$1,250.00`, `1250`, and `1,250` are the same amount. A minus sign or accounting parentheses make an amount negative, on either side of a currency sign: `-$25.00`, `$-25.00`, and `($25.00)` are the same refund. An amount with one parenthesis and not the other is a problem with its row. A three-letter currency code beside an amount, as in `EUR 100.00`, or a sign that one currency writes, as in `£100.00`, is compared with your organization's currency, as a `currency` column is: a gift in another currency is set aside, because an import converts nothing. The same holds for a soft credit, the value of a benefit, a tax-deductible amount, and a campaign's goal.
- **Dates** are read as `2024-03-15`, `3/15/2024`, or `3/15/24`. Whether the day or the month comes first is a choice of the import, suggested from the dates in the file. A date that fits only the other order is set aside and never swapped.
- **Yes or no** is read from `yes`, `y`, `true`, `1`, or `x`, and from `no`, `n`, `false`, or `0`.

A value that cannot be read with certainty is a problem with its row, never a guess.

### Rows already on file

A row whose legacy ID is on file is that record. Failing that, a constituent row is taken for a record on file when the name and the email address agree, or the name and the postal code, and an organization when its name does. A gift row is taken for a gift on file from the same donor on the same date for the same amount. You choose what happens to such rows:

| Choice | Constituents | Gifts |
| --- | --- | --- |
| Skip them | The record on file is left as it is | The gift on file is left as it is |
| Fill in what is blank | A blank name part, email, phone, or address is filled in, and an opt-out in the file is added. Nothing on file is replaced or removed | Not offered: a gift on file is never changed |
| Create new records | The row is imported as a new record beside the one on file | The row is recorded as a new gift |

A fund, a campaign, or a note that is on file is used as it is.

**A file numbers its records apart.** A constituent row with a legacy ID of its own is never taken for a record that has another ID from an uploaded file, or for an earlier row that has another. Two people of one name in one postal code, such as a parent and a child, are two people, and so are two organizations of one name. The row comes in as a record of its own. The check says which record it looks like, the page says how many such rows there are, and the row's line in the finished import names the record again. Compare the two afterwards, and merge them if they are one. The same holds for a gift: a row with an ID of its own is never taken for a gift that has another.

A row with an ID is still taken for a record that has none from an uploaded file, such as one you entered by hand, and the record then keeps the row's ID. Only one row is. The next row that looks like the same record has another ID, and comes in as a record of its own. A gift or a refund you entered by hand is found the same way: it is the gift of the first row that looks like it, and a second row with another ID is a second gift. The check counts each as the import will record it.

If a second file comes from a different system, whose IDs mean something else, the people in it who are already on file come in again for the same reason. To have its rows compared by name with an email address or a postal code instead, leave that file's ID column unmatched. Its gifts then find their donors by email address.

## Migrating from another system

A migration needs a source: an extension that reads the other system. A source is for moving to DonorOS, not for keeping the two systems in step: turn it on for a migration, and off once the migration is done. Settings → Imports lists the systems the installed extensions read from, whether each is turned on and connected, and the environment variables that connect one. One that is turned off is listed with how to turn it on. **Test connection** asks the system whether its credentials work.

1. Choose **Migrate from another system**, the system, and the kinds of record to bring over. Say whether its gifts were acknowledged before they were imported, so that past giving does not ask for receipts.
2. **DonorOS reads and checks each kind in order.** This is one dry run across all of them: a gift whose donor is not yet on file is found among the constituents waiting to be imported. Reading is carried on from where it stopped when the other system is down or asks to be called less often.
3. **Read the report.** One page shows how many records would be imported, how many look like a record on file, and how many need attention, for each kind, with the total of the gifts to import. Open a kind to see its rows and to download those that need attention.
4. Choose **Import these records**. The kinds are imported in order. A kind whose import stops holds the kinds after it, and **Carry on** continues from the row it had reached.

One migration from a system is under way at a time. A migration can be discarded until its import begins.

### Before and after a migration

- **Read the guide of the extension that reads the system.** It says what each kind of record becomes and what it leaves out. The report counts what was read and left out, such as private notes, and keeps none of it.
- **Some sources read exported files as well.** When the other system's API is closed to you, the extension's guide says whether it can read a folder of the files that system exports, and how to put the folder where DonorOS can read it. Delete the files once the migration is done: they hold your donors' details.
- **Pause changes in the other system** while a migration reads it. A system read a page at a time moves its records along when one is added or deleted, and one can be missed. A source that notices stops reading, lets go of what it read, and starts again from the beginning when you carry on.
- **Review gifts given through a donor-advised fund or matched by an employer.** A migration keeps the donor the other system credited, so that its totals and DonorOS's agree. Where that system credited the fund or the employer, the person behind the gift is recognized only by a soft credit the system held.

### What a migration treats differently

- **Only an ID proves that a record is on file.** A constituent or a gift that merely looks like one on file comes in as a record of its own, with a note saying what it resembles. Two people are never folded into one on a resemblance. The pairs are left to the duplicate review, reached from People & Households, where a person merges a pair or sets it aside.
- **Every constituent, gift, refund, and note needs an ID** from the system it comes from. One without is set aside: it could not be told from a copy of itself if the migration were run again.
- **A gift's donor, and the constituent a note is about, is the one the row names by ID**, and no one else. An email address the row also carries is not used to find them.

### Correcting what was left out

Rows that need attention are left out, and nothing else waits for them. There are two ways to bring them in afterwards:

- **Correct the records in the other system** and run the migration again. What is already on file is passed over, and what is new comes in.
- **Correct the rows in a spreadsheet.** Download them from the kind's page, fix them, and upload the file with **New import**, choosing the system under **Where the IDs in the file come from**. An ID in the file then names the record that system gave it to, so a corrected gift still finds its donor.

## What is brought over

### Funds and campaigns

A fund comes with its name, code, GL code, description, whether it is restricted, and whether it is still in use. A campaign comes with its name, code, dates, goal, description, and the campaign it is part of. A row that describes a fund or campaign on file, by its legacy ID, its code, or its name, is taken for that record, which is used as it is and keeps the row's ID. Campaigns may share a name, so a name that more than one campaign has is a problem with the row and never a choice.

### Constituents and households

Each row is one person or one organization. A row that names two people, such as a couple, is set aside: each person is a row of their own. So is a row that is a household and names no person in it, such as Vale Household. Rows that share a household ID join one household, and a person without one gets a household of their own.

**Say who is the spouse.** A household's name and salutation, and so its joint year-end statement, name its primary member and their spouse. Give a file a column such as `Household Role`, with a word for each person: primary or head of household, spouse, partner, husband, or wife, child, or other. The rows of a household may come in any order. A word DonorOS does not know is a problem with that row, never a guess. When nobody in a household is given a role, the first person becomes its primary member and the rest come in as other members, whom a joint statement does not name. The import's page says how many households have someone whose role is not given.

To set the roles of people who are in DonorOS already, choose Spouse or Child on their profile. Data Health lists those an import left without one. You can also upload the file again with a role column and choose to fill in what is blank: a spouse or a child whose role nobody has set is given it, and no other role is changed.

**Say where someone works or serves.** A person's row can name their organization, by its legacy ID or by its name, with their role there and their title. The role is employee, board member, owner, DAF advisor, contact, or other, and is contact when the row gives none. A person's row that has a name in the column for organizations, as in a file with one column for both, is read the same way, unless it is the name of a household, such as "Smith Household". The organization has to be on file, or on a row above its people, so put organizations first. When DonorOS cannot find it, or more than one has its name, the person comes in without it, the row says so, and the import's page counts them. No organization is ever made from a name on a person's row. A second organization for the same person is added on their profile.

To add organizations to people who are in DonorOS already, upload the file again and choose to fill in what is blank. Someone who has or has had a role at the organization keeps what is on file.

A constituent comes with a name, one email address, one phone number, one postal address, the opt-outs for email, mail, and calls, and whether they are deceased. An opt-out is never removed by an import.

**One email address and one phone number are kept for a constituent.** Of two email or phone columns in a file, the one whose header names it more plainly is the main one, wherever it stands: `Email` before `Work Email`, and `Home Phone` before `Mobile`. The other is matched to the field of further ones. A row's main email address is imported, or, when that is blank, the first of the others, and the same goes for its phone number. The rest are left behind, and the import's page says how many constituents have more than one, so that you know what stayed in the other system. An address or a number given twice, such as `617-555-0100` and `(617) 555-0100`, is one.

### Gifts

A gift comes with its donor, amount, date, payment method, check or reference number, fund, campaign, memo, the value of any benefits the donor received, and its tax-deductible amount. A row that names no fund takes the fund chosen for the import, or the organization's default fund. Gifts can come in as already acknowledged, so that they ask for no receipt.

- **A gift split between funds** is a row for each fund, all with the gift's ID. The rows come in as one gift, with a designation for each. They agree on the donor, the date, and the payment method, and the gift's amount is their total. Its memo and check number are the first row's. A gift is split across at most 50 rows. A problem with one row holds the whole gift back, and each row says which one it is.
- **A refund** is a row with a negative amount, an ID of its own, and the ID of the gift it refunds, in a column such as `Refund Of`. It is recorded as a reversal of that gift, dated as the row says, and comes after its gift: on a later row, or once the gift is on file. A negative amount that names no gift is set aside.
- **A soft credit** recognizes one constituent beside the donor, named by legacy ID, with an amount and a kind where the file gives them. Without an amount the credit is the row's. Soft credit is recognition and is never counted as revenue.
- **An anonymous gift** is marked so when its row says so. Otherwise the donor's own preference decides.

Because a split gift keeps its designations and a refund becomes a reversal, the total of what is imported equals the total of the file, to the cent, and each gift stays with the funds it went to. A refund of part of a split gift is taken from each of its funds in the share that fund took of the gift, as any part refund is in DonorOS. Where the other system took such a refund from one fund alone, the two funds' totals differ from its own by that amount between them, and their sum does not.

### Notes and contact history

A note is a past call, email, meeting, or note about a constituent on file, found by legacy ID or by email address. It needs a date, and a subject, a text, or both. A row that gives no kind comes in as a note. It appears on the constituent's timeline on its own date, under the name of the person who started the import.

Only a legacy ID makes two notes the same. A file whose notes have no IDs logs them again each time it is imported.

## What is not brought over

- **More than one email address or phone number** for a constituent, as above.
- **Pledges and recurring gifts.** A subscription cannot be moved from one payment processor to another by an import. The gifts a recurring plan produced come in as gifts. Donors start a new recurring gift from a giving page.
- **Receipts.** A receipt issued by another system is not imported. Mark its gifts as already acknowledged, and DonorOS will not ask for one.
- **Tributes, custom fields, tasks, relationships between two people, and attached files.** A household and a person's organization are brought over, as above. A task is not a kind of note: leave open tasks out, or bring them in as notes.
- **More than one soft credit for one row of a gift**, and more than one postal address for a constituent.
- **Gifts in another currency** than your organization's. An import converts nothing, so such a gift is set aside.

## Large imports

An import of a few thousand rows needs no preparation. [Before a large import](self-hosting.md#before-a-large-import) says what to do before one of tens of thousands: make a backup, decide what your extensions should hear of each record, and leave the worker running. The check and the import are done in short jobs on the queue, so closing the browser changes nothing, and a row late in a long import takes as long as the first.

A connected system has no limit on its rows.

## The fields

These are the fields an import reads, by key. A source names each value by its key, and a file whose headers are these keys needs no matching, which makes them the format one system writes for another. A key is not renamed or removed within a major version.

### Funds

| Key | Holds |
| --- | --- |
| `legacy_id` | The fund's ID in the other system |
| `name` | Its name |
| `code` | Its short code |
| `gl_code` | Its general ledger code |
| `restriction` | Whether it is restricted or unrestricted |
| `description` | A description |
| `archived`, `active` | Whether it is out of use, or still in use. One of the two is enough |

### Campaigns

| Key | Holds |
| --- | --- |
| `legacy_id` | The campaign's ID in the other system |
| `name` | Its name |
| `code` | Its short code |
| `parent_legacy_id` | The legacy ID of the campaign it is part of |
| `parent` | That campaign's name or code, where there is no ID |
| `starts_on`, `ends_on` | Its dates |
| `goal` | Its goal, as an amount |
| `description` | A description |
| `archived`, `active` | Whether it is out of use, or still in use |

### Constituents

| Key | Holds |
| --- | --- |
| `legacy_id` | The constituent's ID in the other system |
| `type` | Individual or organization. Without it, a row with an organization name and no person's name is an organization |
| `prefix`, `first_name`, `middle_name`, `last_name`, `suffix` | A person's name |
| `full_name` | A person's name in one value, where it is not in parts |
| `organization_name` | An organization's name. On a person's row, their organization's |
| `household_key` | The household's ID. Rows that share one join one household |
| `household_role` | The person's role in it: primary, spouse, child, or other. Read only with a household ID |
| `affiliation_legacy_id` | The legacy ID of the organization the person belongs to |
| `affiliation` | That organization's name, where there is no ID |
| `affiliation_role` | Their role there: employee, board member, owner, DAF advisor, contact, or other |
| `affiliation_title` | Their title there |
| `email`, `phone` | The one email address and the one phone number that are kept |
| `other_emails`, `other_phones` | Further ones, several to a value when separated by commas, semicolons, or line breaks. The first is imported when `email` or `phone` is blank. The rest are counted and not imported |
| `address_line1`, `address_line2`, `city`, `region`, `postal_code`, `country` | A postal address |
| `do_not_email`, `do_not_mail`, `do_not_call` | Opt-outs |
| `deceased` | Whether the person has died |

### Gifts

| Key | Holds |
| --- | --- |
| `legacy_gift_id` | The gift's ID in the other system. Rows that share one are one gift |
| `constituent_legacy_id` | The donor's legacy ID |
| `email`, `first_name`, `last_name` | The donor's email address, and a name to tell apart donors who share one, where there is no ID |
| `amount` | The amount. A negative amount is a refund |
| `currency` | The gift's currency, as a three-letter code. A gift in another currency than your organization's is set aside: an import converts nothing |
| `gift_date` | The date of the gift |
| `payment_method` | How it was paid |
| `check_number` | A check or reference number |
| `fund_legacy_id`, `campaign_legacy_id` | The legacy IDs of its fund and campaign |
| `fund`, `campaign` | Their names or codes, where there are no IDs |
| `memo` | A memo |
| `asset_description` | What was given, for a gift that was not money |
| `fair_market_value` | The value of benefits the donor received |
| `tax_deductible` | The tax-deductible amount. Without it, the amount less the benefits |
| `acknowledged` | Whether the gift was acknowledged before it was imported |
| `anonymous` | Whether the gift is anonymous |
| `soft_credit_legacy_id` | The legacy ID of a constituent to recognize |
| `soft_credit_amount` | The amount of that credit. Without it, the row's amount |
| `soft_credit_type` | Its kind: DAF advisor, employer match, household member, peer-to-peer fundraiser, tribute, solicitor, or other |
| `refund_of_legacy_gift_id` | On a refund, the legacy ID of the gift it refunds |

### Notes

| Key | Holds |
| --- | --- |
| `legacy_id` | The note's ID in the other system |
| `constituent_legacy_id` | The legacy ID of the constituent it is about |
| `email`, `first_name`, `last_name` | That constituent's email address, and a name to tell apart constituents who share one, where there is no ID |
| `occurred_on` | The date |
| `type` | Call, email, meeting, or note |
| `subject` | A subject |
| `body` | The text |

## Writing a source

A source is an extension that reads another system and hands its records to an import a page at a time, named by the keys above. It only reads: DonorOS stages, checks, and imports the rows, so a source cannot reach the ledger. [Building an extension](building-extensions.md#import-sources) describes the contract and how to test against it.
