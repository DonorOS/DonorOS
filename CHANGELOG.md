# Changelog

All notable changes to DonorOS are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and DonorOS follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Upgrading

- This release adds no migration and no setting.

### Fixed

- **The check of an uploaded file of gifts counts what the import will record.** Where two or more rows with legacy IDs of their own looked like one gift on file that had no ID, the check listed every one of them as already on file. The import then took the gift on file for the first row and recorded the others as new gifts, which is right for a file that numbers its gifts apart, and is not what the check had said. The check now takes a gift on file for one such row, as the import does, and lists the others as new. The same holds for refunds. No gift was recorded wrongly: only the check's count and each row's line were off.

## [1.9.4] - 2026-12-30

An uploaded file brings in two people it numbers apart as two.

### Upgrading

- This release adds no migration and no setting.
- **If you have imported a file of constituents with legacy IDs, look for two people brought in as one.** The fix below says how that happened. A record that two rows were taken for holds both of their IDs, as does a record a person merged. This statement lists them:

  ```sql
  select referenceable_id as constituent_id, count(*) as ids
  from external_references
  where referenceable_type = 'constituent' and source = 'legacy_import'
  group by referenceable_id
  having count(*) > 1;
  ```

- People who are on file with an ID from an uploaded file now come in again when a later file gives them another ID. If that file is from a different system, leave its ID column unmatched: [Rows already on file](docs/migrating.md#rows-already-on-file) says what then happens.

### Fixed

- **An uploaded file no longer brings two people in as one because they look alike.** A constituent row with a legacy ID of its own was taken for a record on file, or for an earlier row of the file, that had the same name and postal code, the same name and email address, or, for an organization, the same name, even where the other had a different ID. With **Skip them**, the row's ID was then kept with the other record: that person's gifts were recorded as the other's, and their email address, phone number, and address were not brought in. A file numbers its records apart, so such a row now comes in as a record of its own. The check says which record it looks like, the page says how many such rows there are, and the row's line in the finished import names the record again, for a person to compare the two and merge them if they are one. A row is still taken for a record that has no ID from an uploaded file, such as one entered by hand, and only one row is. A migration from another system was not affected: it takes only an ID as proof that a record is on file.

## [1.9.3] - 2026-12-30

A receipt and an invitation each say what became of their email.

### Upgrading

- The upgrade adds two columns to `receipts`, which the stack applies when it starts. A receipt emailed before the upgrade keeps the date it shows.

### Fixed

- **A receipt says it was emailed only once it was.** A receipt was marked as emailed when its message was put on the queue, and stayed so when the mail provider refused the message. A receipt now says that it is waiting to be emailed until the provider has accepted the message, and that it could not be emailed when the provider refuses it or the queue gives up. The Receipts tab says how many are waiting and how many could not be emailed in the last 30 days, and lists those with a link to each donor and each PDF. A run's column is headed **To email**, which is what it counts. Why a message was refused is in the server's log, and is not kept with the receipt.
- **Team & Access no longer says "Invitation sent" where no email is set up.** Until the installation sends email it says that the invitation is ready and that nothing was emailed, and points to the link to copy. The link's dialog offers to renew the link in place of emailing it again.

## [1.9.2] - 2026-12-30

Pages that open at once for an organization with a very large file, a faster search for a letter or two, and new icons in the sidebar.

### Upgrading

- This release adds no migration and no setting.

### Changed

- **Views count themselves apart from their rows.** A view under Views & Reports shows its rows with Previous and Next, and how many are in the view on a line above the table, which arrives a moment after the rows. The gift ledger does the same while it is filtered to acknowledged or unacknowledged gifts, without the count. Counting those rows read the whole ledger, and the page waited for it.
- **A receipt run of more than 5,000 is not broken down before it starts.** The dialog says that it is a large run, and the run shows how many were emailed, how many went into the PDF to print, and who was held back as it works. A smaller run is broken down as before.
- The sidebar has new icons, in two tones with the green of the logo. Gifts is a hand and a heart, on a donor's timeline too, and Campaigns & Funds is a flag. AI Connections is a plug, and no longer shares its icon with **Ask**.

### Fixed

- **Home, Data Health, and the Receipts tab open at once.** Each waited for figures over the whole ledger before it showed anything: with ten million gifts on file, 16 to 18 seconds for Home and for Data Health. The page is now drawn first, and each figure arrives when it has been worked out. The Receipts tab no longer counts again every few seconds while a run is under way.
- **The dialog for a year's statements opens in seconds.** With 340,000 donors in the year it took more than a minute.
- **Duplicates** opens in about a quarter of the time: 6 seconds, where it took 26, with a million constituents.
- **LYBUNT and lapsed donors**, on Home, under Views & Reports, and over an AI connection, take a third to a half of the time they did.
- **Searching for one or two letters.** In the top bar it took about 8 seconds with a million constituents, and now takes under 2. The donor picker on a gift answers in under half a second.

## [1.9.1] - 2026-12-29

Fixes for an organization with a very large file: exports, statement runs, search, and Campaigns & Funds.

### Upgrading

- This release adds one migration: a column on `receipt_runs` that keeps where the listing of a run's recipients stands. A receipt run that is under way during the upgrade carries on issuing.

### Fixed

- **Exporting a long list.** The Export button of a view under Views & Reports, or of a check under Data Health, now downloads the file as it is read, with the table's search and sort. It read the list again for every 200 rows and built the whole file in memory first, so with a million constituents an export of All Active Donors ran out of time. Its 413,825 rows now download in under a minute.
- **Statements for a large organization.** A receipt run lists its recipients over as many short jobs as that takes, and then issues them. It listed everyone in its first job, which for a year of 300,000 donors took 60 to 75 seconds, and a job that passes 75 fails its run.
- **Search in the top bar with a common name.** With ten million gifts on file, a search for a short, common name took two to five seconds, most of it reading the ledger for gifts by people of that name. It now reads only the gifts it found: a name such as "Lee" takes under a second. One or two letters alone still take several seconds.
- **Campaigns and Funds open at once.** Each page added up what every campaign or fund has raised before it showed anything: ten seconds with ten million gifts. The table is now drawn first, and the amounts arrive a few seconds later.
- With the assistant open on a laptop's screen, nothing on the page beside it is cut off. A donor's profile, Home, Data Health, and possible duplicates kept as many columns as the whole window has room for, and a gift's fund and campaign ran past the edge of their card. A page now takes fewer columns while the assistant stands beside it, and a long fund name takes a second line.

## [1.9.0] - 2026-12-29

An assistant beside your work, the people around a donor, and an example to build an extension from.

### Upgrading

- This release adds five migrations: tables for the assistant, its settings, a third way for AI activity to arrive, a table for Volunteer Hours, `ext_volunteer_hours_shifts`, and a table for connections between people, `constituent_connections`. The tables for the assistant and the extension stay empty until each is turned on.
- The last of them also changes two rules of `affiliations`. A person may return to a role they once held at an organization, and an organization has one primary contact. Where one already has more than one, the current one that was added first stays, and the others keep their affiliation without the mark.
- The assistant is off, and nobody sees any part of it, until a provider's key is on the server and an admin turns it on. AI connections work as they did.

### Added

- **An assistant in the workspace.** Choose **Ask** at the top of any page and ask about what is on your screen. It knows which donor, gift, or batch you have open, starts with the tools that suit that screen, and can look further when it needs to. It sees what your role sees. It can prepare a note, a contact detail, a new donor, or gifts in a draft batch: you read exactly what would be saved, and nothing is saved until you agree. Posting, receipts, refunds, charges, users, and settings stay with people. [The assistant](docs/assistant.md) is the guide.
- **Your choice of AI provider.** The assistant works with an API key of the organization's own from Anthropic or OpenAI, or with any server that speaks OpenAI's Chat Completions API, which may be a model on your own hardware. The key stays on the server. A Claude or ChatGPT subscription is used through [AI connections](docs/ai-connections.md) instead, as before.
- **What it costs, in view.** AI Connections has an **Assistant** tab, where an admin turns it on, tests the connection, sees the month's estimated cost, and sets a monthly limit that stops it.
- **Volunteer Hours**, an official extension. Log the time a person gives from their profile, see their total there, and see everyone's under Views & Reports. Turn it on with `DONOROS_ENABLED_EXTENSIONS=volunteer_hours`.
- **An example to read before building an extension.** Volunteer Hours is also written to be read: a dozen short files, each showing one thing and saying why it is done that way. [Its README](extensions/volunteer_hours/README.md) gives the order, and the guide, the agent guidelines, and what `make:extension` writes all start from it.
- `get_gift_detail`, a read tool for AI connections and the assistant: one gift with its designations, soft credits, reversals, and receipts.
- For whoever builds an extension: `App\Casts\DateOnly`, a cast for a day with no time, joins the public seams, and an extension's AI tools are offered by the assistant on the pages the extension adds to. [RFC 004](docs/rfcs/004-assistant.md) records the assistant's design.
- **Who works and serves where.** A person's profile lists their roles at organizations, and an organization's profile lists its people: staff, board members, owners, DAF advisors, and contacts, each with a title and dates. Add, edit, end, or remove one on either profile. An organization has one primary contact. A role that has ended stays as history. Admin and Development staff keep them.
- **Connections between people.** A profile lists the people someone is connected to: a parent or a child in another household, a brother or a sister, other family, a friend, and whoever introduced them, each with a few words of your own. Add one on either profile and it shows on both. A connection is there to know someone by: no giving is added up through it, and no credit follows from it. A couple shares a household, as before.
- **A suggested soft credit for a DAF advisor.** When the donor of a gift is an organization with a current DAF advisor, the gift form offers to credit that person. Choose their name to add the credit. Nothing is credited until someone does.
- **An import can say where someone works or serves.** A file of constituents takes columns for a person's organization, their role there, and their title. A person whose organization is not found is still imported, and the page of the import says how many came without it. A migration source passes on the organization where the other system holds it. [Migrating to DonorOS](docs/migrating.md) says how.
- **An import can say how a person belongs to their household.** A file of constituents takes a column for each person's role: primary, spouse, child, or other. A household's name and salutation, and so its joint year-end statement, name the primary member and their spouse, in whatever order their rows come. A word DonorOS does not know is a problem with that row, never a guess. [Migrating to DonorOS](docs/migrating.md) says how.
- **Household role not set**, a check under Data Health. It lists the people an import placed in a household without a role, where no one is the primary member's spouse. It changes nothing: choose Spouse or Child on each profile. Or upload the file again with a role column and choose to fill in what is blank.
- The page of an import, and of a migration, says how many households have someone whose role is not given.
- An answer about a donor, from the assistant or over an AI connection, includes their roles at organizations and their connections. Neither one changes them.

### Changed

- **Limit AI connections to reading**, under AI Connections, also stops the assistant from preparing anything to save.
- Home and a donor's profile fit the space they are given, so that both stay readable beside the assistant.
- **Matching Gifts** starts with the donor's employer filled in, when their profile names one.
- In a file of constituents, an organization's name on a person's row is now read as the organization they belong to. It was ignored before.

### Fixed

- **A refund written with the minus sign after the currency sign is read as a refund.** An import read an amount written `$-25.00`, `$ -25.00`, or `USD -25.00` as 25.00, so a row meant as a refund came in as a gift, or was set aside when it named the gift it refunds. `-$25.00`, `-25.00`, and `($25.00)` were always read correctly. If you imported a file that writes negative amounts the first way, compare the total of that import with your file's, and look for gifts on the dates of your refunds: reverse each one, and record the refund.
- **An import compares the currency of every amount, not only a gift's.** A soft credit, the value of a benefit, a tax-deductible amount, or a campaign's goal written with another currency's code, such as `GBP 50.00`, was read as an amount in your own currency. It is now a problem with its row, as it always was for a gift's amount, and so is one written with another currency's sign. If your organization imported such a file, check those figures on the gifts and campaigns it brought in.
- An amount with one parenthesis and not the other, such as `(25.00`, or with a hyphen inside it, such as `50-00`, is a problem with its row. Each was read as a positive amount.
- An amount written with a typographic minus sign is read. It was refused.
- **An import reads the currency signs of other currencies.** An amount written `£50.00` or `€50.00` is read, and compared with your organization's currency as a code beside an amount is: a gift in another currency is still set aside. Before, every such row was a problem, in an organization that keeps its books in pounds or euros too. A yen sign is read only where your organization keeps its books in yen or yuan.
- An import knows more of the headers a file may use: Forenames, Tel, Txn Ref, Txn Date, and Cheque No among them.
- Merging two records of one person kept only one record's title, dates, and mark as primary contact when both had the same role at an organization. What the other record held is now carried over where the kept one has nothing.
- **A couple brought over by an import kept only one name on a joint statement.** Everyone after the first person of a household came in as another member, whom a statement does not name. A migration source now passes on what the other system says of a household: who its primary member is and who is their spouse, where it holds that. Each source's guide says what it reads.

### Security

- `openspout/openspout`, a package Filament uses to write spreadsheets, is updated past two flaws published on 2026-12-29 ([GHSA-7g7f-p94m-g5hm](https://github.com/openspout/openspout/security/advisories/GHSA-7g7f-p94m-g5hm) and [GHSA-pq3h-25qj-3r5g](https://github.com/openspout/openspout/security/advisories/GHSA-pq3h-25qj-3r5g)). Both need an application to open a spreadsheet someone else made. DonorOS opens none: it reads CSV files, and with a reader of its own. No installation was open to either.

### Pending verification

- The two AI providers' drivers were built from the providers' published documentation and are tested against stand-ins. Neither has yet been run against a live account. **Test the connection**, on the Assistant tab, checks yours before you turn it on.

## [1.8.0] - 2026-12-29

More that an extension can do, and a new one built on it.

### Upgrading

- This release adds one migration: a table for Matching Gifts, `ext_matching_gifts_matches`. It stays empty until the extension is turned on.
- Nothing changes for an installation that turns no extension on. An extension written for an earlier release keeps working as it was.

### Added

- **Matching Gifts**, an official extension. Many employers match what their staff give. On a gift's page, choose **Expect an employer match** under More and name the employer. Note the day the request was sent. When the employer's payment arrives, record it from the same place: DonorOS adds the employer's gift to the ledger, with a soft credit to the donor whose gift it matches. **Matching Gifts**, under Views & Reports, lists every match with what is still awaited first. A match that is awaited is never counted as revenue, and one whose gift is refunded in full is closed. Turn it on with `DONOROS_ENABLED_EXTENSIONS=matching_gifts`. Development and Finance staff follow matches. A public demo starts with a sample match at each stage.
- **An extension can add to a gift's page and to Views & Reports.** `ContributesToGift` adds cards below a gift's details and actions to its More menu, and `ContributesToReports` adds a card that leads to a view of the extension's own. A card or a view that fails is set aside, and the page is drawn without it.
- **An extension can declare an ability of its own**, held by the roles it names and by Admin, when the core's abilities do not draw the line it needs. Settings, under Extensions, lists each extension's abilities with the roles that hold them. Roles stay fixed lists: nothing assigns a permission to one person, and nobody holds an extension's ability while the extension is off.
- **An extension can add tools to an AI connection.** A tool from an extension only reads: DonorOS undoes anything it writes. It is offered by role, limited, and written to the activity log as the core's tools are, and the AI Connections page names the extension beside it. Matching Gifts adds `matching_gifts_list`.
- `php artisan donoros:extension:check` reports an ability or an AI tool that is not named for its extension, whether or not the extension is turned on.
- For whoever builds an extension: `RequiresExtensionAbility`, `BelongsToViewsAndReports`, `RecordLinks`, and `ExtensionTool` join the public seams. [Building an extension](docs/building-extensions.md) shows each, and [RFC 002](docs/rfcs/002-extensions.md) records the design. `make:extension` writes the new rules into the extension's `AGENTS.md`.

### Changed

- Nothing is added to a giving page by an extension, and RFC 002 now says so. It is where a donor pays.

### Security

- `nette/php-generator`, a package Filament uses to write files for developers, is updated from 4.2.6 to 4.2.7, past a flaw published on 2026-12-28 ([GHSA-gf66-crvh-w4mc](https://github.com/nette/php-generator/security/advisories/GHSA-gf66-crvh-w4mc)). The flaw needs an application to give the package text from someone it does not trust and then run what it writes. DonorOS gives it nothing a person typed, so no installation was open to it.

## [1.7.2] - 2026-12-29

A security release. Upgrade to it from any earlier release as soon as you can.

### Security

- Livewire, a package DonorOS is built on, is updated from 4.4.13 to 4.4.14, which closes a critical flaw published on 2026-12-29 ([GHSA-cj62-77f8-5j8p](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p)). Through a page that shows a list in parts, an attacker could read the application's key, settings, and records, and run code on the server. Every release from 1.0.0 to 1.7.1 has the flaw, and nothing but the update closes it. In DonorOS those pages are for people who have signed in: the sign-in, password reset, setup, and giving pages have none.

### Upgrading

- This release adds no migration, and changes nothing else.
- If you think someone used the flaw before you upgraded, change the credentials your server holds: the database's passwords, those of your mail provider and payment gateway, and `APP_KEY`. Under a new `APP_KEY` DonorOS cannot read the secrets it stored, so set up again any two-step sign-in, AI connection, or webhook that used one. `php artisan donoros:two-step-off` lets an admin back in, and `php artisan donoros:oauth-keys --rotate` makes the key AI connections use.

## [1.7.1] - 2026-12-29

### Upgrading

- Until this release, DonorOS recorded a receipt as emailed even where no mail provider was set up, and nobody received it. If anyone chose email for a receipt, or started a run of receipts or statements, before you set `MAIL_MAILER`, check them: one that says "Emailed to" on a day before email was set up was not sent. Open the gift or the donor, and choose **Resend email** once email is set up, or **Download PDF** to print it. The Receipts page shows how many each run counted as emailed, and when.

### Fixed

- A receipt or year-end statement is no longer marked as emailed by an installation that sends no email. Until a mail provider is set up, DonorOS offers the receipt to print and says why. A run puts its receipts in the PDF to print, and holds back a donor who has no mailing address, whom a later run can email once email is set up.
- Until email is set up, Data Health lists a donor who gave this year and has an email address but no mailing address among those who cannot be sent a receipt.

## [1.7.0] - 2026-12-28

### Upgrading

- In the Compose stack, `app`, `worker`, and `scheduler` now connect to PostgreSQL as `donoros_app`, a login that reads and writes records and owns nothing. `migrate` makes it during the upgrade, and nothing has to be done. To give it a password of its own, set `DB_APP_PASSWORD`. To connect as the owner throughout, as before, set `DB_APP_USERNAME=donoros`.
- A command that changes the database's own rules runs as the owner: `docker compose run --rm migrate php artisan donoros:reporting-role`, in place of `docker compose exec app`.
- What a finished import read is now cleared 90 days after the import finished, by the scheduler. On the first night after the upgrade that covers every import older than that: download the rows that were not imported from any of them you still mean to fix. Each row keeps its outcome and its link to the record it became.
- This release adds two migrations: four columns for two-step sign-in, and one that records when an import's rows were cleared.

### Security

- The running application no longer connects to its database as the owner, which in the Compose stack is PostgreSQL's superuser. Its login cannot drop or disable the triggers that keep a posted gift from being changed, alter or empty a table, make a login, or read a file or run a program on the database server. Migrations run under the owner's login, in a container that exits before the others start.
- A giving page starts no checkout for a program that fills in every field of a form it finds. A donor sees no difference, and no puzzle is asked of them.
- An import no longer keeps a copy of everything it read for good. Ninety days after an import finishes, its rows are cleared of what the file held, of what was read from it, and of the note about each row, which can name a person. The import's page says when, before and after.
- First-run setup asks for a code that is read on the server with `php artisan donoros:setup-code`. Until now, whoever opened a new installation's address first could create its admin. An installation that is already set up is not affected.

### Changed

- When an AI connection sets a donor's email address, phone number, or mailing address, a note on the donor's timeline now says which were set, by whom, and through which connection. The note holds none of the details.

### Added

- **Two-step sign-in.** After a password, DonorOS can ask for a six-digit code. Each person turns it on for their own account under **Sign-in security**, in the menu beside their name: an authenticator app, with recovery codes for a lost phone, or a code by email once the installation sends email. An admin sees who uses it under **Settings**, **Team & Access**, can ask it of everyone, and can turn it off for someone who has lost their phone. Where it is asked of everyone, a person who has not set it up is brought to it when they next open DonorOS, and nobody is signed out: until they have, the rest of the workspace and their AI connections stay closed to them. An authenticator app's code is taken for about a minute, and ten wrong codes for one account close its second step for an hour.
- `php artisan donoros:two-step-off` turns two-step sign-in off for one person from the server, for an admin who has lost their phone and their recovery codes with no other admin to ask.
- `AGENTS.md` opens with what an AI follows when it helps someone install or run DonorOS: the self-hosting guide, and a few rules that keep secrets out of the chat and donors' records where they are.

## [1.6.0] - 2026-12-28

A review of DonorOS's security, and what it led to. Read **Upgrading** before you install this release.

### Upgrading

- DonorOS now answers only under the host name in `APP_URL`. If your team reaches it under another address as well, list each in the new `TRUSTED_HOSTS` setting, or a request under that address is answered with 400 and a line that says why. `localhost` and `127.0.0.1` are always answered.
- A new password is at least 12 characters. Passwords already chosen keep working.
- Choosing a new password through an emailed link disconnects that person's AI connections, who then connects again.
- `php artisan donoros:oauth-keys --rotate` now disconnects every AI connection, so that none made under the old key outlives it.
- `php artisan db:seed` no longer creates a user. It created an admin with a known password, which no installation should hold. Create the first admin through `/setup` or `php artisan donoros:admin`.
- An AI app that asks for a connection must use PKCE with S256, as the MCP specification requires.

### Security

- A person whose role only reads campaigns and funds could save one by calling the page directly. Saving now checks the role, as the button did.
- A password reset link could be made to carry a host name a visitor supplied. DonorOS refuses a request under a name it was not given.
- Text a donor typed into a giving page, or that arrived in an imported file, was shown as markup in some notices to staff. It is now shown as text everywhere, and a giving page takes no `<` or `>` in a name or an address.
- Choosing a new password left that person's AI connections working. They are now disconnected.
- A person could be signed out of the workspace by an address that asked for a new sign-in on the page that approves an AI connection. That request is no longer honoured.
- Text a person typed could close the marker that tells an AI app it is information, not instructions. The marker is removed from such text, however it is written.
- The log of AI requests could keep a name or an email address put where an id belongs. It now keeps only numbers, dates, and fixed choices as given.
- A column heading that a spreadsheet would run as a formula is marked as text in an exported file, as values already were.
- A query that fails is logged without its values, which could hold a donor's details.
- Dependencies are updated past every published advisory.

### Added

- Sign-in is limited for each email address as well as for each visitor's address: ten wrong tries close sign-in for that address for fifteen minutes.
- Every answer carries headers that tell a browser not to draw DonorOS inside another site, to keep to HTTPS once it is served that way, and to read each file as the type it is given.
- The sign-in cookie is sent over HTTPS only once `APP_URL` is an `https://` address. `SESSION_SECURE_COOKIE` overrides it, and `SESSION_LIFETIME` sets how many idle minutes sign a person out.
- Requests to `/mcp` without a valid token are limited by address.
- Each container's log is kept to 50 MB, and the example nginx configuration refuses a request for any other host name.
- A weekly check of the locked dependencies against published advisories.
- `SECURITY.md` lists what DonorOS does not protect against, and the self-hosting guide has a section, Keeping DonorOS secure, on what is left to the operator, with how to encrypt a backup.

### Changed

- "Remember me" keeps a person signed in for 30 days, not 400.
- An import takes a file of up to 500 columns.
- A password reset email is encrypted while it waits on the queue.
- The official migration sources that read an API follow no redirect.

## [1.5.0] - 2026-12-25

### Changed

- The workspace, the sign-in pages, the giving pages, and the emails share the look of donoros.org: sturdier headings, soft corners, mint for the open page and behind icons, and yellow for what could use attention. Text, field borders, and placeholders have more contrast, and table rows are a little closer together. Dark mode follows. The logo is as it was, and nothing has moved.
- Schibsted Grotesk sets the headings, in place of Bricolage Grotesque. It is served by the application, as Inter and JetBrains Mono are.
- An extension that uses the workspace's tokens and `dos-*` utilities takes on the new look with no change. `panel`, `field`, `mint`, `mint-strong`, and `sun` are new tokens, and `dos-tile` is the tile an icon stands in.
- The button a giving page offers to paste into a website is deep green. One already pasted stays as it is.
- On a public demo, the sign-in page is a choice of roles that says what each can see and do, and when the sample data is put back. The email address and password are under it, closed until they are wanted. The sample nonprofit is Mill Street Community Center, and its people have new names.

### Fixed

- On a phone, batch entry and Settings no longer scroll sideways, the Quick Gift button keeps to one line, and the user menu is no longer squeezed at the edge of the top bar.
- The row for keying a gift into a batch fits its card at every width. In a window narrower than about 1,400 pixels, its last fields were cut off.

## [1.4.1] - 2026-12-23

### Fixed

- The official migration source that also reads exported files gave several campaigns one name, when an appeal was used in more than one campaign or was named as a campaign is. A campaign is chosen for a gift by its name, so each now has a name of its own. Their IDs are as they were: a later migration finds the campaigns already imported, and leaves their names as they are.
- The same source took a donor marked for no mail as one with a bad address by the reason's standard code, whatever the organization had described that code to mean. The description now decides, and the code only where there is none, so that a donor who asked for no mail is not sent any.

## [1.4.0] - 2026-12-23

### Added

- Four more official migration sources, each an extension with a guide of its own that says what it reads, what each record becomes, and what it leaves out. Settings → Imports names the system each one reads. One of them reads a folder of the files that system exports as well as its API, for an organization whose API access is closed. Each is pending verification against a live account.
- An uploaded file is matched to fields by more of the headers other systems write, such as `Close Date`, `Contribution Date`, `Mailing Street` and the rest of a mailing address, `State/Region`, `Main Phone`, and `Campaign Title`.
- More words are read as payment methods: cashier's check, Apple Pay, Google Pay, credit/debit card, bank account, DAFpay, Stripe, Square, Zelle, and Cash App among them. A date followed by `UTC` is read.
- On a public demo only, a log of what visitors do, for the demo's operator: each sign-in, page view, and action, under a key drawn from the visitor's session. It keeps no IP address, browser, typed value, name, or record. An ordinary installation logs nothing of the kind.

### Changed

- Of two columns that could hold the same field, the one whose header names it more plainly is suggested, wherever it stands: `Payment Type` before `Gift Type`, and `Contact ID` before `Account ID`. This was already so for email addresses and phone numbers.
- A row that is a household and names no person in it, such as Vale Household with the type Household, is set aside with the reason. It was imported as a person with that name.

## [1.3.0] - 2026-12-17

### Added

- `DeclaresKind` and `ExtensionKind`, for an extension that is a payment gateway or a migration source to say so, and `ExtensionRegistry::ofKind()`. Authorize.net and the two official import sources declare their kinds. [Building an extension](docs/building-extensions.md) describes them.

### Changed

- Settings → Extensions lists payment gateways and migration sources under headings of their own, apart from the extensions that add to the workspace. The heading over migration sources says that a source reads another system so that its records can be brought into DonorOS, changes nothing there, and keeps nothing in step, and it leads to Imports.
- Settings → Imports lists every installed migration source, also while it is turned off, with how to turn it on and a word to turn it off once the migration is done. One that cannot run on the installation says so. A demo lists none.
- The two official import sources describe themselves as a way to bring an organization's records over when it moves to DonorOS.

## [1.2.0] - 2026-12-17

### Added

#### Data health and stewardship

- A review of possible duplicates: two records that share a name with an email address, a phone number, or a street address, or a similar name in one postal code, shown side by side with what they share. A person merges the pair into the record they choose to keep, or sets it aside as two different records. Nothing is merged on its own.
- Data Health, reached from People & Households: six checks of the records on file, each with a count, the list behind it, and a CSV export. They are likely duplicates, this year's donors whom a receipt could reach neither by email nor by mail, constituents marked deceased with a recurring gift, a pledge, or a task still open, constituents with no way to be reached, people with half a name, and records nothing has happened with for three years.
- A First-Time Donors view under Views & Reports: donors whose first gift came in the last twelve months and is not yet on a receipt, whoever has waited longest first.
- Worth a look, on Home beside the stewardship queue: first-time donors from the last twelve months not yet receipted, donors who gave last fiscal year and not yet this year, recurring gifts that failed or are past due, and recurring gifts paid by a card that is expiring. Each is a live count that opens its pinned view and says what takes a donor off it. None creates a task.
- An Expiring Cards view under Views & Reports: active recurring gifts paid by a card that has expired or expires within 60 days, the soonest first, so that a donor can be asked for a new card before a charge fails. DonorOS keeps the month a card expires, as the gateway reports it, and nothing else of the card.
- Why a recurring charge failed, in a few plain words beside when the gateway will try again, such as "Insufficient funds" or "The card has expired". The gateway's own message is never kept.
- Data health on Home, for anyone who may view constituents: what each check found, with a way into its list.
- Two read tools for an AI connection: `get_stewardship_cues`, for the cues and the donors behind each, and `get_data_health`, for what each check found and its records, with likely duplicates as pairs. Neither changes a record.
- A `weekly-stewardship-review` prompt, which walks the cues and drafts a message for each group. Where the connection may draft, it logs a note with `log_donor_note` only once you say a contact happened and have seen the note.

#### Extensions

- An extension is found by its directory under `extensions/`, with no entry in the root `composer.json`, so an organization builds a feature of its own without changing a file DonorOS ships.
- `php artisan make:extension <slug>`, which starts a working extension: its class and provider, a settings page, a sample action, record, and migration, its tests, and an `AGENTS.md` that states the rules for whoever works on it next, an AI assistant included.
- `php artisan donoros:extension:check`, which reads an extension's files and reports each rule it finds broken: a class that is not a public seam, a table without the extension's prefix, a foreign key that would bind a core table, a write to a core table, and a missing test. The suite runs it over every extension.
- [Building an extension](docs/building-extensions.md), a guide to the seams, the rules, and the tests.
- The read services for giving, the money form parts, the constituent picker (`ConstituentSelect`), and the public page layout as public seams, and a record of every seam's public surface that fails the suite when one is renamed or removed.
- `extra.donoros.requires` in an extension's `composer.json`, for the DonorOS it was built for. One built for another major version, or a later release, is listed in Settings with the reason and is not run.
- `LybuntService::lapsedQuery()` and `count()`, for an extension that filters, counts, or pages lapsed donors in the database.
- An optional `.env.extensions` file, which the Compose stack passes to every container, for the settings of an extension of your own.
- An Extensions group in the sidebar, below the core's destinations, for a destination an extension adds.

#### Payment gateways

- Settings lists every connected payment gateway, the one the giving pages use first, each with its own webhook endpoint and connection test. The webhook activity names the gateway an event came from once more than one is involved. An organization that moves to another gateway still receives the recurring gifts that began on the one it left.
- A conformance suite that every payment gateway passes, for the author of a driver: a webhook is verified before it is read, an amount is an integer number of cents, an event is recorded once, and no secret is shown. [Building an extension](docs/building-extensions.md) describes it.
- Authorize.net, an official extension that takes one-time and monthly gifts by card on the payment page Authorize.net hosts, and records a refund or a void when Authorize.net reports it. A monthly gift is a first payment and then a subscription in Authorize.net's Automated Recurring Billing: each charge is recorded to the gift's plan, a charge that fails marks the plan failed with the reason, and a subscription that is suspended, ended, or changed at Authorize.net is followed. Turn it on with `DONOROS_ENABLED_EXTENSIONS=authorize_net` and hand the giving pages to it with `DONOROS_PAYMENT_GATEWAY=authorize_net`. It takes cards only, because Authorize.net reports no bank payment that is later returned, and it keeps no expiry month, which Authorize.net masks. It is pending verification against an Authorize.net sandbox account: [the self-hosting guide](docs/self-hosting.md) says how to try it, and what it leaves out.
- For the author of a driver: `InstallmentPaid` and `SubscriptionChanged` take an optional `paymentMethodExpiresOn`, the month a recurring gift's card expires, and `InstallmentFailed` an optional `reason`. A driver that gives neither works as before.

#### Imports and migrations

- Funds and campaigns are imported from a CSV file, under Settings → Imports, as constituents and gifts are. A row becomes a fund or a campaign, or is taken for the one on file with the same legacy ID, code, or name. That record is used as it is and keeps the row's ID. A campaign row names the campaign it is part of by its legacy ID, its name, or its code.
- A gift file names a gift's fund and campaign by their legacy IDs, in columns such as `Fund ID` and `Campaign ID`, so that a gift finds where it went once the funds and campaigns are imported.
- A column headed with a field's own name, such as `Legacy ID` or `gl_code`, is matched to that field when a file is uploaded.
- Before an import starts, its page names the enabled extensions that act on every constituent or gift that is recorded, and says how many records they will hear of. [Before a large import](docs/self-hosting.md#before-a-large-import) says what to do about it.
- Import sources, a public seam: an extension reads another system's records and hands them to an import a page at a time, named by field. DonorOS stages the rows, checks them, and imports them through the same actions as an uploaded file, so a source cannot reach the ledger. Reading is carried on from where it stopped when the other system is down or asks DonorOS to slow down. [Building an extension](docs/building-extensions.md) describes the contract.
- Migrations, under Settings → Imports: the funds, campaigns, constituents, gifts, and notes of another system, brought over in one piece from a source. Each kind is read and checked in order as one dry run, so a gift finds its donor, fund, and campaign among the rows waiting to be imported. One page shows what the migration would do, and nothing is saved until a person starts the import there. A record on file under the same ID from that system is never brought in twice, so a migration can be run again. A constituent or a gift that only looks like one on file comes in as a record of its own, with a note, for the duplicate review to settle. A kind whose import stops holds the kinds after it, and the migration is carried on from where it stopped.
- A gift split between funds keeps its shape: rows of a gift file that share a gift ID come in as one gift, with a designation for each row. The rows agree on the donor, the date, and the payment method, and the gift's amount is their total. They are imported together, so a problem with one row holds the whole gift back and says which row it is. A gift is split across at most 50 rows.
- Refunds in a gift file: a row with a negative amount, an ID of its own, and the ID of the gift it refunds in a column such as `Refund Of` is recorded as a reversal of that gift, dated as the row says. The gift is on file or on an earlier row of the same file. What is imported then nets to what the file held, to the cent.
- A gift row may give a soft credit, in columns such as `Soft Credit ID`, `Soft Credit Amount`, and `Soft Credit Type`, and may say that the gift is anonymous.
- Notes and contact history, a kind of import: past calls, emails, meetings, and notes about constituents on file, each logged on the constituent's timeline with its date, under the name of the person who started the import. A note with a legacy ID is never imported twice.
- An import's page, and a migration's, says how many constituents have more than one email address or phone number where their records come from. DonorOS keeps one of each for a constituent: the main one is imported, or, when it is blank, the first of the others, and the rest are left behind. One given twice is counted once. Of two email or phone columns in a file, the one whose header names it more plainly is the main one, wherever it stands, such as `Email` before `Work Email`.
- [Migrating to DonorOS](docs/migrating.md), a guide to bringing an organization's records over: the order, the dry run and its findings, correcting the rows left out, what is and is not brought over, and the fields an import reads.
- An uploaded file can say which system its IDs come from, so that rows a migration left out can be corrected in a spreadsheet and still name the records that system gave those IDs to.
- Settings → Imports lists the systems that enabled extensions read from, whether each is connected, and the environment variables that connect one.
- Two official import sources, each an extension that reads another system's records for a migration over that system's API, with a guide in its own directory to what it brings over and what it leaves out. Both are pending verification against live accounts.
- An import's page, and a migration's, counts the records a source read and did not bring over, such as private notes, by what they are. Nothing else of them is kept.
- For the author of a source: `ExactJsonReader`, which reads JSON with every number as the exact text it was written as, so that no amount passes through a float; `ImportSourceChangedException`, for records that changed while they were read, which lets go of what was read and reads it again from the start; and `leftOut` on a `SourcePage`, for what a source read and left out.

#### Reporting

- Reporting views for BI tools such as Metabase, Power BI, Tableau, Looker Studio, and Excel, in PostgreSQL: gifts, designations, soft credits, donors, donor contacts, funds, campaigns, and retention by fiscal year. They follow the workspace's giving rules, so a report's totals agree with DonorOS's own, and hold no memo, check number, gateway identifier, or anything of a card. Within a major version a view only gains columns. [Reporting](docs/reporting.md) describes each column and three ways for a tool to reach the database.
- `php artisan donoros:reporting-role`, which creates the PostgreSQL role a reporting tool signs in as. It reads the views and nothing else, reads names and contact details only when given them, holds at most five connections, and stops a query after two minutes. The password is asked for and never shown, and PostgreSQL receives only its verifier. `--sql` prints the statements for a database in which DonorOS's own user cannot create roles.

#### Scale

- `php artisan donoros:benchmark-seed`, which writes a synthetic nonprofit of up to a million constituents and ten million gifts into an empty database, and `php artisan donoros:benchmark-run`, which times Home, the lists, the pinned views, a profile, search, and the year-end preflight against it. Both refuse production and a demo. [Performance](docs/performance.md) gives the measurements and how to repeat them.
- For the author of an extension: `DonorRetentionService::retained()`, the donors of one period and how many of them gave again in the next, and `PledgeBalanceService::forPledges()`, the balances of many pledges in one query.

### Changed

- Rows of a gift file that share a gift ID are the parts of one gift. Before, the second was set aside as a repeated ID.
- A gift row with a negative amount is a refund when it names the gift it refunds, and is set aside when it names none. Before, every negative amount was set aside.
- A payment gateway cannot be registered under the name `legacy_import`, which imported records keep their earlier identifiers under.
- An empty `DONOROS_PAYMENT_GATEWAY` means Stripe, as an unset one does.
- An extension's own tests run with the extension enabled, wherever it is installed from. `phpunit.xml` no longer has to name it.
- A test that makes a request it did not fake now fails, in the core's suite and in an extension's, so that no test reaches the network.
- Settings, under Extensions, states the version of DonorOS that is running.
- The sample data of the demo nonprofit holds an example of everything Data Health finds: two pairs of likely duplicates, a couple who share an email address and are not a pair, a person with half a name, one with no way to be reached, and a monthly donor marked deceased whose gift still runs. No two of its records share a phone number by chance.
- After an upgrade, the worker compares the constituents already on file for duplicates, once, in short jobs. Data Health says so until it has finished.
- A recurring gift paid through Stripe gains the month its card expires with its next charge, or with the next change to its subscription. Until then it is not listed under Expiring Cards.
- The sample data of the demo nonprofit gives every monthly gift a card with a month it expires: one that expired last month and one that expires this month, on gifts that are still being paid.
- The `year-end-stewardship-audit` prompt also reads the data health checks, for the donors a receipt cannot reach and the pairs that would each be sent a statement.
- A long import takes time in step with its rows. A slice of the check or of the import reads only its own rows, and finds an earlier row, a person's name and postal code, or an organization's name through an index, where each of these read more as a file grew.
- Funds and campaigns are saved through actions of their own, by the workspace, by setup, and by an import alike. A fund's name and code, and a campaign's code, are compared without their case, so a second fund named "general fund" is refused. A new campaign takes the organization's currency.
- A row of an import that matches a record on file leaves its legacy ID with that record, whatever is done with the row. The gifts of a constituent who was already on file now find their donor by the ID in the file.
- Completing a task, on Home or on a profile, names the task and whom it concerns, and the notice offers Undo while it shows. On Home, the task's row fades out of the stewardship queue as the rows below move up, so it is clear which one went.
- A recurring payment that failed with no further attempt scheduled is described as just that. The webhook activity says the payment failed and that no further attempt is scheduled for it, and Home's queue reads "Monthly gift payment failed". Before, both said the plan had stopped, which overstated it: a gateway may still charge the plan's later payments, and a later payment that succeeds makes the plan active again.
- DonorOS needs PostgreSQL's `pg_trgm` extension, which the migrations add. The Compose stack's PostgreSQL has it. When the database user may not add it, the migration says so and changes nothing, and [the self-hosting guide](docs/self-hosting.md#running-the-image-another-way) says what to ask of the database's owner.
- Home shows its figures and the stewardship queue at once. Worth a look and Data health follow a moment later, counted once the page is on screen, and stay live. Views & Reports does the same for the count on each view's card.
- Search in the top bar, and the search of the People list, find a name, an email address, a check number, a payment id, a receipt number, or an ID from another system through an index, so a search takes as long on ten million gifts as on ten thousand.
- Retention on Home, the stewardship cues, the queue of unacknowledged gifts, the First-Time Donors view, and the profile and People list's last gift dates read less of the ledger. [Performance](docs/performance.md) gives the times before and after.
- Home draws the stewardship queue 25 rows at a time, with a button that shows more, and its heading counts every row. A queue of thousands was drawn whole, which slowed Home.
- For contributors: in local development and in tests, reading a relation that was not loaded fails, so that a page cannot quietly run a query for every row.

### Fixed

- A gift in another currency than the organization's is set aside by an import, with the reason, whether a `Currency` column names it or a code stands beside the amount, as in `EUR 100.00`. Before, the code was dropped and the amount taken as the organization's.
- An extension that throws while it starts, or while the workspace asks it for a page, widget, section, or action, no longer takes every page down with it. It is reported, set aside, and named in Settings with the reason, and the rest of DonorOS carries on.
- A widget or a profile section from an extension that throws while it is drawn no longer fails the page it is on. A notice stands in its place, and the rest of the page is drawn.
- A campaign can no longer be made part of one of its own appeals, and a goal of zero is refused with the reason in place of an error from the database.
- Two gifts of one amount on one day from the same donor are both imported when the file gives each an ID of its own. The second was skipped as already on file.
- A gift row that names a campaign by a name two campaigns share is set aside with the reason. The older of the two was chosen.
- The LYBUNT view no longer fails on PostgreSQL once tens of thousands of donors have lapsed. It, and the `find_lapsed_donors` tool, now filter, count, and page lapsed donors in the database, and load only what they show.
- Home, Views & Reports, the Unacknowledged Gifts and First-Time Donors views, and the Gifts list filtered to unacknowledged gifts no longer stop answering once the ledger holds about a million gifts. Finding the gifts no receipt lists compared every gift with the whole list of receipted gifts.
- Open Pledges reads the balances of a page of pledges in one query, where it read each pledge's apart.
- Data Health opens with a million constituents on file. The Compose stack now gives PostgreSQL 256 MB of shared memory: with Docker's 64 MB, a check that PostgreSQL works on with several processes failed.
- Checking a year's statements before a receipt run holds a thousand donors in memory at a time, not the whole year's, and no longer compares every donor with every statement already issued. On a hundred thousand donors it takes half as long.

## [1.1.0] - 2026-12-14

### Added

#### AI connections

- A built-in MCP server at `/mcp`, and over stdio, through which each person connects the AI they already use, such as Claude, ChatGPT, Claude Code, Grok Build, or Visual Studio Code. It signs in as that person through OAuth 2.1 with PKCE, or with a personal access token, and can do only what their role allows.
- Nine read tools for donors, notes, gifts, batches, funds and campaigns, giving summaries, and lapsed donors, with every amount in integer cents and formatted, and at most 50 rows a page.
- Five draft tools that add a donor, update contact details, log a note, open a batch, and key draft gifts into it, each with a link for a person to review. Nothing is posted, receipted, or charged through an AI connection.
- Six prompts for everyday fundraising work, four resources, and server instructions that keep figures to what DonorOS returns.
- An AI Connections page for every role: the address and a guide for each app, a playbook of prompts for the person's role, the person's connections with when each was last used, and recent AI activity.
- A branded consent screen where a person chooses read only, or read and draft, for each app they approve.
- An activity log of every request, with anything a person typed kept only as its kind and length, kept for a year, and a `mcp.invocation_recorded` domain event.
- A quiet "via Claude" mark on notes and batches drafted through a connection.
- Admin switches that turn AI connections off or limit them to reading, and disconnecting one connection, all of a person's, or everyone's. Deactivating a user disconnects them.
- `php artisan donoros:oauth-keys`, which shows or replaces the key that signs AI connections' tokens. DonorOS makes the key itself and keeps it in the database, encrypted.
- `DONOROS_MCP_REDIRECT_DOMAINS`, `PASSPORT_PRIVATE_KEY`, and `PASSPORT_PUBLIC_KEY`, all optional.
- On the public demo, read-only AI connections and sample AI activity.

## [1.0.0] - 2026-12-13

The first stable release.

### Added

#### Constituents and households

- Individuals and organizations as constituents, with contact details and each one's wishes about email and mail.
- Households, created with each person, with shared and personal postal addresses and one primary address for each owner.
- A profile for each constituent: giving at a glance, a timeline, interactions, soft credits, and household giving.
- Merging of duplicate constituents, and archiving in place of deletion.
- Search across constituents from every page.

#### Gifts and the ledger

- An immutable gift ledger. A posted gift is never edited or deleted: a reversal or an adjustment is recorded as a new entry.
- Amounts stored as integer cents with an ISO 4217 currency code.
- Designations to funds and campaigns that total the gift exactly, soft credits, tributes, pledges, and recurring plans.
- Quick Gift, available from every page.
- Check constraints and ledger triggers on PostgreSQL that enforce the financial rules a second time.

#### Batches

- Batch entry for checks and cash. Each entry is saved as it is keyed, the entry in progress is kept in the browser, and a failed save can be retried without retyping.
- Optional expected totals, and posting that accepts a difference only when the person posting says so.

#### Receipts

- Tax receipts for single gifts and year-end statements, rendered to PDF from a stored snapshot and never rendered again from live data.
- Bulk receipt runs on the queue, in short slices, with each recipient receipted once.
- Delivery by email or print according to each constituent's preferences, with voiding and reissuing that keep the original.

#### Online giving

- Stripe as the first payment gateway, through hosted checkout. No card or bank account number reaches DonorOS.
- Verified, idempotent webhooks for one-time gifts, recurring gifts, failed payments, refunds, and disputes, with retry of failed events from Settings.
- Public giving pages at `/give` and `/give/{slug}`, for one-time and monthly gifts, with an option for the donor to cover the processing fee.
- Payment gateway drivers registered by name, so that an extension can add another gateway.

#### Campaigns, funds, and reports

- Campaigns and funds, with progress against goals.
- A Home dashboard for the fiscal year, a stewardship queue, and pinned views with CSV export.

#### Import

- CSV import of constituents and past gifts in three stages: map the columns, check every row without changing a record, and import the rows that passed.
- Matching against records already on file, including by an identifier from previous records, and a downloadable file of rows that had a problem.

#### Access

- Four roles, Admin, Development, Finance, and Viewer, checked on every page, action, and record.
- Invitations by signed link, password reset by email, and deactivation in place of deletion.
- Guided first-run setup, and `php artisan donoros:admin` for an installation that no admin can sign in to.

#### Extensions

- An extension model: Composer packages that are installed with DonorOS and enabled with `DONOROS_ENABLED_EXTENSIONS`, keep their data in `ext_<slug>_*` tables, and change core records only through the core's actions.
- Thirteen domain events, raised once a change is committed.
- Panel hooks for Settings pages, Home widgets, and sections and actions on a constituent's profile.
- Outbound Webhooks, the first official extension: signed requests to addresses an admin chooses, protection against requests to private addresses, retries with growing waits, and a delivery log.

#### Self-hosting

- A production Docker image that runs as an unprivileged user and cannot change its own code.
- A Docker Compose stack of the application, a queue worker, a scheduler, and PostgreSQL 16, with migrations applied by a service of their own before anything else starts.
- A health check at `/up` that answers for the database as well as the application.
- Daily housekeeping on the scheduler.
- `scripts/backup.sh` and `scripts/restore.sh`, and a self-hosting guide with reverse-proxy examples for Caddy and Nginx.

#### Public demo

- Demo mode, turned on with `DONOROS_DEMO_MODE`, for an installation that anyone may try on sample data: sign-in as any of the four roles without a password, and a notice on every page.
- Nothing leaves a demo: email is held back, Outbound Webhooks records each delivery as simulated, and the giving pages use a demo gateway that takes no payment.
- `php artisan donoros:demo-reset`, which erases a demo's database and seeds it again, runs every six hours, and refuses to run anywhere else.

[1.9.4]: https://github.com/DonorOS/DonorOS/releases/tag/v1.9.4
[1.9.3]: https://github.com/DonorOS/DonorOS/releases/tag/v1.9.3
[1.9.2]: https://github.com/DonorOS/DonorOS/releases/tag/v1.9.2
[1.9.1]: https://github.com/DonorOS/DonorOS/releases/tag/v1.9.1
[1.9.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.9.0
[1.8.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.8.0
[1.7.2]: https://github.com/DonorOS/DonorOS/releases/tag/v1.7.2
[1.7.1]: https://github.com/DonorOS/DonorOS/releases/tag/v1.7.1
[1.7.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.7.0
[1.6.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.6.0
[1.5.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.5.0
[1.4.1]: https://github.com/DonorOS/DonorOS/releases/tag/v1.4.1
[1.4.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.4.0
[1.3.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.3.0
[1.2.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.2.0
[1.1.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.1.0
[1.0.0]: https://github.com/DonorOS/DonorOS/releases/tag/v1.0.0
