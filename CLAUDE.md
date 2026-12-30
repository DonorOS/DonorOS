# DonorOS

DonorOS is an open-source, MIT-licensed CRM for nonprofits, built on Laravel 13 and Filament 5. These guidelines apply to every contributor, human or agent.

**Helping someone install, deploy, or run DonorOS, and not changing its code?** Read [Installing or running DonorOS](AGENTS.md#installing-or-running-donoros) in AGENTS.md before you plan or answer, and follow it. DonorOS runs with Docker Compose, as `docs/self-hosting.md` shows, and the person creates the first admin account before you set up a domain, a proxy, or HTTPS. Nothing below applies, and neither do the project's skills.

## Stack

- PHP 8.4+, Laravel 13, Filament 5 (Livewire 4, Tailwind CSS 4)
- PostgreSQL 16+ in production; SQLite for local development and tests
- Pest, Larastan (PHPStan level 8), Laravel Pint

## Before a task is complete

Run all three and fix every failure:

```sh
vendor/bin/pint --test
vendor/bin/phpstan analyse
vendor/bin/pest
```

`vendor/bin/pint` applies formatting fixes. Do not silence a check to make it pass: no baselines, ignored errors, or skipped tests without a maintainer's agreement.

The suite runs on SQLite by default. A change to a migration, a query, or the ledger must also pass on PostgreSQL 16, which CI runs with `--fail-on-skipped`. Point the `DB_*` environment variables at a disposable database and run `vendor/bin/pest` again.

## Money

- Store every amount as an integer number of cents alongside its ISO 4217 currency code.
- Never use floats for money, in PHP or in the database.
- Take an amount from a form with `App\Filament\Forms\MoneyInput`. It keeps what was typed as text, validates it, and hands the action integer cents. Do not cast input to a float or multiply it by 100.
- Parse and format amounts with `App\Services\Money\MoneyService`. Show them with `MoneyColumn`, `MoneyEntry`, or `MoneyService::format()`.

## Payments

- DonorOS stays out of PCI scope. Never store, log, or transmit raw card or bank account numbers.
- Payment capture is delegated to the gateway (Stripe first). Store only the tokens and identifiers the gateway issues, and what it reports of a card that is not the card's number: the month it expires, its brand, and its last four digits.
- **One contract.** A gateway is reached only through `App\Contracts\Payments\PaymentGateway`. Its driver holds everything specific to the provider and turns the provider's events into the notifications in `App\Contracts\Payments\Data`. Actions and pages never call a provider's SDK, and `tests/ArchTest.php` keeps Stripe's library to `StripePaymentGateway`.
- **Drivers.** A gateway is registered by name with `PaymentGatewayManager::extend()`, as `AppServiceProvider` registers Stripe. The name is the driver's `provider()`. `DONOROS_PAYMENT_GATEWAY` names the gateway the giving pages hand a donor to, and the manager names no driver. Every connected gateway keeps receiving its webhooks, and Settings lists each through `PaymentActivityService`. Do not branch on a provider's name outside its driver, or name its settings there: a driver returns the environment variables that connect it from `connectionSettings()`, and a page shows the gateway's own label and variables.
- **Webhooks.** A gateway posts to `/webhooks/{provider}`. `ReceiveWebhookAction` verifies the signature before it reads the body, records the event in `payment_webhook_events` under `(provider, external_event_id)`, and only then applies it. An event is applied once, however often it is delivered.
- **Recorded once.** A payment becomes a gift through `RecordGiftAction`, and a refund or a lost dispute becomes a reversal through `ReverseGiftAction`. Each carries the gateway's identifier, and a payment that is reported again changes nothing. Recurring plans and webhook events are written only by the actions in `App\Actions\Payments`.
- **The card on file.** A recurring plan keeps the month its card expires in `payment_method_expires_on`, as the last day of that month, and only while it is paid by card. A driver gives the month on `InstallmentPaid` and `SubscriptionChanged` when its gateway shows it, and null leaves the plan's as it is. Nothing else of a card is kept today.
- **Why a charge failed.** A driver may give `InstallmentFailed` a `reason`: its own few words for the gateway's code, never the gateway's message or any part of its payload. `UpdateRecurringPlanAction` keeps it to one line of at most 120 characters, and keeps none that holds eight or more digits.
- **Failures.** A rule that refuses an event throws `InvariantViolationException`: the event is marked failed for staff to retry from Settings, and the gateway is answered with success. Any other failure is answered with an error, so that the gateway delivers again. A gateway that cannot be asked throws `GatewayUnavailableException` with a message that is safe to show.
- **Secrets.** Gateway keys stay in the environment (`STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`) and are read through `config/services.php`. Never store them in the database. Never store the body of a webhook, which holds donor details: keep its hash.
- **Giving pages.** A public page at `/give` or `/give/{slug}` takes the donor's details and hands them to the gateway's hosted checkout through `StartGivingCheckoutAction`. Nothing is recorded until the gateway reports the payment. What the donor said travels with the payment as `GivingDetails` metadata, and `ApplyGivingDetailsAction` carries it into the gift or plan. It never replaces a name or an address already on file. A fee the donor covers is worked out by `FeeSchedule::toCover()` in integer cents.
- **Tests.** No test reaches a gateway. `Tests\Fixtures\FakeStripe` stands in for Stripe's API in every test and fails a request that was not prepared. Build events with `Tests\Fixtures\StripeEvents` and deliver them with `stripeSends()`. A paid card invoice and a change to a subscription make the driver read the subscription: prepare it with `connectStripeWithSubscription()`. Every driver passes `Tests\Fixtures\Payments\GatewayConformance` through a `GatewayHarness` of its own. A rule of the core about a notification is tested through Northwind Pay, the neutral gateway in `Tests\Fixtures\FakeGateway`, in `NotificationHandlingTest`, and not through one provider's events.

## Domain model

`docs/rfcs/001-domain-schema.md` is the approved design. Changes to the core schema start from an approved design. Do not add donor, household, or gift tables without one.

- **Constituents and households.** A constituent is an individual or an organization. Every individual belongs to a household, created with the person; an organization never does. Never put two people, such as spouses, in one record.
- **Addresses.** A postal address belongs to a household or to a constituent, never both. A person's address is their household's unless it is entered for that person alone; an organization owns its own. An owner with any address has exactly one primary address, kept by `ManageAddressesAction`. Mail to a constituent uses their own primary address if there is one, and the household's otherwise.
- **Affiliations.** `affiliations` holds a person's role at an organization, with a title and dates, and is written only by `ManageAffiliationsAction` and by a merge. It is current until `ended_on` is set, and one that has ended stays as history. A person holds a role at an organization once at a time, and may return to it. An organization has one primary contact at most, whose affiliation is current. Naming another replaces them.
- **Connections.** `constituent_connections` links two people on file: a parent and child, siblings, other family, friends, and whoever introduced someone. Only `ManageConnectionsAction` and a merge write one. It is one row, read from either side through `ConnectionRole`. Spouses have no type: a couple shares a household. No giving is totalled through a connection, no credit follows from one, and no mail is addressed by one.
- **Credit is offered, never added.** `AdvisorCredit` on the gift form offers to credit a donor's current DAF advisor, and a person takes it or leaves it. Do not create a soft credit from an affiliation or a connection.
- **Match keys.** `constituent_match_keys` holds what each constituent's name and contact details come to when records are compared. It is derived, and only `MatchKeyService` writes it. An action that changes a name, an email address, a phone number, an address, or who belongs to a household calls `refresh()` in its own transaction, with the constituent locked. Add a case to `tests/Feature/Actions/Constituents/MatchKeysStayCurrentTest.php` with a new way in. Compare a name, a postal code, a phone number, or a street through the service's key methods, as `ImportMatcher` does.
- **Duplicates.** `DuplicateConstituentService` finds two constituents in use who share a match key: a likely pair shares a name with an email address, a phone number, or a street, and a possible pair the same name in one postal code, or a similar name there or a contact detail between households. Find and count pairs in SQL through it. Finding the pairs is the costly part: `review()` gives a page of them and the counts of both confidences in one pass, and `counts()` both counts in one. Nothing merges a pair but a person, through `MergeConstituentsAction`, and `DismissDuplicateAction` records a pair found to be different. Seeing the pairs takes `ViewConstituents`, and merging or setting one aside `ManageConstituents`.
- **Data health.** A check of the records on file is a class in `App\Services\DataHealth\Checks` that implements `DataHealthCheck` and is listed in `DataHealthService::CHECKS`. It finds and counts in SQL, and changes nothing. `CannotBeReceiptedCheck` is `ReceiptDeliveryService`'s rule written for the database: change the two together, and `ReceiptCheckAgreesWithDeliveryPlanTest` holds them to one answer. The pages are reached from People & Households and from Home, and are not a destination in the sidebar.
- **Stewardship cues.** A cue is a case of `StewardshipCueType`, counted by `StewardshipCuesService` from the pinned view behind it. It is a live count beside the stewardship queue: it is stored nowhere and creates no task. The first-time donor cue covers a first standing gift of the last twelve months, and its words say so. A donor leaves it when a receipt in force lists that gift, and the words say that a receipt clears it, not a call. The expiring cards cue covers an active plan whose card has expired or expires within `StewardshipCueType::CARD_EXPIRY_DAYS` days. A plan whose charge has failed belongs to the recurring cue and not to this one. An answer about it over MCP names the donors and gives nothing of a card.
- **Immutable ledger.** A posted gift is never edited or deleted. A correction is a new entry: `ReverseGiftAction` records a negative entry, and `AdjustGiftAction` reverses the gift and records its replacement. Fundraising attribution stays editable through `UpdateGiftAttributionAction`: the pledge and recurring plan links, anonymity, custom fields, a designation's campaign, soft credits, tributes, and a gift's memo. A reversal's memo is frozen with the entry.
- **Designations.** A gift's designations total its `amount_cents` exactly. Designations and soft credits take their gift's currency.
- **Actions.** Write to constituents, households, addresses, affiliations, connections, duplicate dismissals, funds, campaigns, gifts, batches, receipts, receipt runs, recurring plans, interactions, giving pages, import runs, migrations, AI connections and their activity, the assistant's conversations and usage, users, and organization settings only through `App\Actions`. The benchmark seeder is the one exception, on an empty database only: see Performance. Each action runs in one transaction and throws `InvariantViolationException` when a rule is broken. `RecordGiftAction` posts a standalone gift at once. A gift in a batch stays a draft until `PostGiftBatchAction` posts the batch.
- **Funds and campaigns.** `ManageFundsAction` and `ManageCampaignsAction` save them, for the workspace, for setup, and for an import alike. A fund's name and code, and a campaign's code, are compared without their case. A campaign is never part of itself or of a campaign beneath it. A new campaign takes the organization's currency.
- **Batches.** Each entry is saved as a draft gift as it is keyed. A batch's deposit date, payment method, fund, and campaign are defaults offered for each entry and stored on none. Expected totals are optional. A batch that differs from them is posted only when the person posting accepts the difference, which `PostGiftBatchAction` takes as an argument. An empty batch is never posted.
- **Receipts.** `IssueReceiptAction` builds a receipt's snapshot, renders the document from it, and stores both in one transaction. A stored receipt is never rendered again from live data. Issuing is refused until the organization has a legal name and an EIN. A gift has one single-gift receipt in force, and a recipient has one statement in force for a year. A correction goes through `VoidReceiptAction` or `ReissueReceiptAction`, which keep the voided row. A statement covers the calendar year.
- **Delivery.** `ReceiptDeliveryService` decides how a receipt reaches its recipient. A constituent who has asked for no email is never emailed, and one who has asked for no mail is never printed for. A recipient who can be reached neither way is held back with the reason. Nobody is emailed a receipt until the installation sends email, which `App\Services\Mail\OutgoingMail` answers: a receipt is then printed or held by the same rules, and never marked as emailed. A demo offers email, holds the message back, and says so. A receipt is emailed when the mail provider has accepted its message, and not before: `SendReceiptAction` records that the email is waiting, and `RecordReceiptEmailAction` that it was sent or could not be, called by `ReceiptMail` itself. A page says "Emailed" only from `emailed_at`. Nothing a provider said is kept with a receipt.
- **Receipt runs.** Bulk receipts are issued on the queue. `StartReceiptRunAction` records the run and dispatches its job after the transaction commits. The run lists its recipients before it issues anything, a page at a time from `ReceiptPreflightService::pagesForRun()`, over as many jobs as that takes: `listing_cursor` holds the last record read, saved with the page's rows under the run's lock, and is null once everyone is listed. It then works through them in short jobs, each taking a slice and queueing the next. A recipient's receipt and what became of the recipient are saved in one transaction under a lock on the row, so none is receipted twice. A later run issues only what is still missing. The dialog that starts a run breaks it down by how each receipt would go out only for a run of up to `ReceiptPreflightService::MOST_BROKEN_DOWN`, through the service's `previewFor*` methods. A larger run says that it counts as it works.
- **Long work on the queue.** Work that can outlast one job is done in slices: a job takes the next rows, saves where the run stands, and queues the next. Keep a job's `timeout` under the queue's `retry_after`, and save each row's outcome with what it wrote.
- **Archiving.** Records leave use by setting `archived_at` through `ArchiveRecordAction`, never by `SoftDeletes`. `active()` scopes leave archived records out of choices for new work. Reports and totals keep them.
- **Organization settings.** One row holds the organization's name, the month its fiscal year starts, its annual goal, its default fund, and the legal identity and tax status its receipts state. Read it through `OrganizationSettingsService`, which also gives the fiscal year as a `Period`. "This year" on a dashboard or report means the fiscal year.
- **Morph map.** Polymorphic rows store the aliases enforced in `AppServiceProvider`: `constituent`, `household`, `gift`, `gift_batch`, `interaction`, and `user`. Add an alias there before a model is used in a polymorphic relation.

## Giving totals

Use the services in `App\Services\Giving` and `App\Services\Receipts`. They follow these rules:

- Revenue is the sum of posted gifts. Reversals are negative and net out. Drafts count nowhere.
- Hard credit belongs to the gift's one legal donor. Only hard credit is revenue, and only hard credit is receipted.
- Soft credit is recognition. Show it beside hard credit. Never add it to revenue, to a tax-deductible total, or across constituents.
- Tax-deductible totals sum the stored `tax_deductible_cents` of hard-credited gifts.
- A household's giving is the hard credit of its current members. A soft credit to one member for another member's gift is not counted again.
- A gift is acknowledged while a receipt that has not been voided lists it. `Gift::unacknowledged()` is the queue of standing gifts without one. A gift imported as `acknowledged_elsewhere` was acknowledged before it reached DonorOS: it is never in the queue and is never receipted in a run.

## Access

- **Four roles.** A user has one `UserRole`: Admin, Development, Finance, or Viewer. A role is a fixed list of `App\Enums\Ability` cases, and each ability is a gate. There are no per-user permissions. Add an ability before adding a role.
- **Three places.** Check the same ability wherever something can be reached: a policy for a resource's records, `RequiresAbility` for a custom page, and `->authorize()` on an action of a page that is open to roles that may not act. A link or button that is hidden must also be refused when it is called.
- **Users.** Users are written only through `App\Actions\Users`, and are deactivated, never deleted. The last active admin cannot be demoted or deactivated. An admin invites a user, who chooses a password through a signed link.
- **Two-step sign-in.** A person's second step is one of Filament's providers, listed by `App\Filament\Auth\TwoStepProviders`: an authenticator app with recovery codes, and a code by email once the installation can send one. `App\Services\Auth\TwoStepSignIn` answers what is offered, who uses it, and whether the organization asks it of everyone. What a provider saves reaches the user through `UpdateTwoStepSignInAction`, and the secret and recovery codes are stored encrypted and never serialized. Each person sets theirs up on `SignInSecurity`, which every role may open. The organization's rule is a setting, read on each request by the `RequireTwoStepSignIn` middleware, and not the panel's own `isRequired`, which is decided when routes are cached. A person who owes a step sees `SignInSecurity` in a layout of its own, with nothing else of the workspace on it, approves no AI connection, and is refused by `McpAccess`. `SignInAttempts` counts the codes tried for an address as it counts passwords, and `TwoStepProviders::CODE_WINDOW` keeps an app's code to about a minute. A demo offers none. The words a person reads are DonorOS's own, in `lang/vendor/filament-panels`.
- **Password reset.** The panel's reset pages are the subclasses in `App\Filament\Auth`, which save the password through `ResetPasswordAction`. Only a user who can sign in is sent a link or may use one, and the pages answer the same for every address.
- **Setup.** `/setup` is open only while there are no users, and asks for the code `App\Services\Setup\SetupCode` works out from the application key, which `php artisan donoros:setup-code` shows on the server. `CompleteSetupAction` creates the first admin, the organization's settings, and the default fund in one transaction. `php artisan donoros:admin` creates an admin from the server when none can sign in.
- **Tests.** A factory user is an admin. Use the `role()`, `finance()`, `viewer()`, `invited()`, and `deactivated()` states to test anyone else, and add a new page or action to `tests/Feature/Filament/RoleAccessTest.php`.

## Imports

`docs/migrating.md` is the guide a person follows to bring their records over. Change it with whatever it describes.

- **Three stages.** `StartImportAction` stages a CSV file's rows in `import_run_rows`. `CheckImportRunAction` reads every row and writes to no record. `ProcessImportRunAction` imports the rows that passed, after a person has seen the findings and confirmed. The check and the import run on the queue in short jobs: each takes a slice of rows and queues the next.
- **Through the actions.** A row becomes a fund, a campaign, a constituent, a gift, a refund, or a note through the same actions the workspace uses, in a transaction of its own that also saves what became of the row, so a row is imported once. A row a rule refuses is marked with the rule's own words, and the rows after it are still imported.
- **Long runs.** A slice does the same work wherever in a run it is. It reads the rows after the run's `row_cursor` through `ImportRun::rowsAhead()`, and never reads the rows before. The check finds an earlier row of its run through `ImportRowKeys`, or the other rows of a gift through `GiftRowParts`, and saves what it found for a row with the row's keys, in one transaction under the row's lock, as the import saves a row's record. A run's counters move with its cursor, and never back. `ImportRowCounts` counts the rows themselves when a check or an import ends. Do not add a query to a slice that grows with the run, and add a case to `ImportAtScaleTest` with a new one.
- **Reading values.** Read a cell with `ImportValueParser`: amounts to integer cents without floats, and dates in the order the run was told. A value that cannot be read with certainty is an issue for that row, never a guess.
- **Fields.** `ImportFieldCatalog` lists the fields a column can hold and the headers that suggest each. Add a header variation there.
- **Households.** `household_role` says how a person belongs to their household. `ImportConstituentRowAction` makes the person stated as its primary member so, in whatever order the rows come, and replaces no primary member who was on file before the run. A role that is not given is never guessed: the person joins as another member, `ImportRunService::unstatedHouseholdRolesCount()` counts the household, and `HouseholdRoleNotSetCheck` lists the person.
- **Matching.** `ImportMatcher` decides whether a row is already on file, by an index: a legacy identifier, an email address, a person's name and postal code through `constituent_match_keys`, an organization's name through the index on `lower(organization_name)`. A legacy identifier is kept as an external reference under the run's `reference_source`: `legacy_import` for an uploaded file, and `legacy_import:<key>` for another system, so the same number from two systems names two records. Keep one through `KeepLegacyIdAction`. A row whose identifier is on file is never imported twice, and a row taken for a record on file leaves its identifier with that record. A source numbers its records apart: a constituent row with an identifier of its own is never taken for a record, or an earlier row of its file, that carries another from the same source, however alike the two are. `ConstituentMatch::$hasAnotherId` marks such a record, the row comes in as a record of its own, and its note says what it looks like. It is still taken for a record its source has not numbered, and only one row of a file is: the check remembers which through `ImportRowKeys`, so that it and the import agree. A gift or a refund on file is taken for one numbered row in the same way. The check passes the row it is reading to `ImportMatcher::gift()` or `refund()`, which leaves out an entry that an earlier row of the run with another identifier is taken for, found by the row's `gift_id`.
- **Sources.** A source is another system an import reads, registered by key with `ImportSourceManager::extend()` and reached only through `App\Contracts\Imports\ImportSource`. It only reads. `StartSourceImportAction` records a run with the source's fields as its columns, and `StageImportRunAction` reads it on the queue: a page's rows and the cursor for the next page are saved in one transaction, so reading stops and is carried on without a row staged twice. A source that cannot be read throws `ImportSourceUnavailableException`, and the run stays where it stands. One that finds its records changed while it read them throws `ImportSourceChangedException`: the run's rows are let go, and it is read again from the start once a person carries on. A source reads JSON with `ExactJsonReader`, so that no amount passes through a float, and counts what it reads and does not hand over in a page's `leftOut`, never its text. No source is offered on a demo. A field's key in `ImportFieldCatalog` is what a source names a value by: add one to `tests/Fixtures/Extensions/import-field-keys.php` and to the guide, and never rename or remove one within a major version. Test through `Tests\Fixtures\FakeImportSource`.
- **Migrations.** A migration is the runs of one source, one for each kind of record, in the order of `ImportType`. It is written only through the actions in `App\Actions\Imports\Migrations`. `AdvanceImportMigrationAction` moves it on under a lock: one run is read and checked at a time, and after a person confirms, one is imported at a time. A run of a migration is started, carried on, and discarded only with its migration. The check is one dry run: `SiblingRowResolver` finds the donor, fund, or campaign a gift names, the constituent it credits, and whom a note is about among the rows of a run before it, by `source_id`, and the import finds each again among the records on file. In a migration a constituent, a gift, a refund, or a note needs a legacy identifier, a donor is found by identifier alone, and only an identifier proves a row is on file: a row that looks like a record on file is new, carries a note, and is left to the duplicate review. One migration from a source is under way at a time.
- **Funds and campaigns.** `FundAndCampaignMatcher` finds the fund or campaign a row describes by its legacy ID, then its code, then its name. One on file is used as it is and keeps the row's ID. Campaigns may share a name: a name that more than one has is an issue, never a choice. A gift row names its fund and campaign by legacy ID or by name, and each is found again when the row is imported.
- **Split gifts.** Rows of a run that share a gift ID are the parts of one gift, a designation for each, found through `GiftRowParts` by the index on `source_id`. They agree on the donor, the date, and the payment method, and number at most `GiftRowParts::MOST`. The check reads them as one gift, and a problem with one holds every part back. The import locks them together, records one gift, and gives each row the same outcome.
- **Refunds.** A gift row with a negative amount is a refund. It names the gift it refunds, on file or on an earlier row, has an ID of its own, and becomes a reversal through `ReverseGiftAction`. An imported file nets to what it held, to the cent.
- **Organizations people belong to.** A person's row may name one organization, by its legacy ID or by its name, with a role and a title, and `ManageAffiliationsAction` saves it with the person. A role that cannot be read is an issue. An organization that is not found, or a name that more than one has, never holds the person back: they are imported without it, the row says so, and `ImportRunService::affiliationsLeftOutCount()` counts such rows. A source gives organizations before the people who belong to them. Connections between people are not imported.
- **Notes.** A note row is logged through `LogInteractionAction`, with the person who started the import as its author. Only a legacy ID makes two notes the same.
- **One email, one phone.** A constituent row brings one of each: its `email` and `phone`, or, when one is blank, the first of its `other_emails` or `other_phones`. The others are never imported. `ImportRunService::moreContactDetailsCount()` counts the constituents who have another that is not the same, and the page says how many.
- **Events.** An imported record raises the event any such record raises. `ImportNoticeService` names the enabled extensions that listen, and the page says so before a person starts the import. Add an event an import begins to raise to its list.
- **Kept and not kept.** The run and its rows stay as the history of the import. The uploaded file is not stored. `ClearImportRowsAction` clears a finished run's rows `ImportRun::ROWS_KEPT_DAYS` days after it finished, on the scheduler: a row keeps its status and its links, and its cells, what was read from them, and its message are let go. Only a finished run is cleared, and a run of a migration once the migration has ended. A page or a count that reads a finished run's rows asks `rowsAreCleared()` first, and a count that must outlast them is saved on the run before they are cleared, as `more_contact_details_count` is.

## Extensions

`docs/rfcs/002-extensions.md` is the design, and `docs/building-extensions.md` the guide. A change to a seam starts with the RFC.

- **The example.** `extensions/volunteer_hours` is the extension to read first, in the order its `README.md` gives, and the pattern a new one follows. It is kept small on purpose: each file shows one thing and says why. Change it with whatever it shows, add nothing to it that a first extension would not need, and keep its comments true. `extensions/matching_gifts` and `extensions/webhooks` are the fuller models.
- **Core and extensions.** The core holds what nearly every nonprofit needs. Work that only some need is an extension: a package with a class that implements `App\Contracts\Extensions\DonorOSExtension` and a provider that extends `App\Providers\ExtensionServiceProvider`. `php artisan make:extension <slug>` starts one from the stubs in `stubs/extension`. Change a stub with whatever it shows.
- **Found two ways.** An official extension is a path package in `extensions/<slug>`, which the root `composer.json` requires or `ExtensionDiscovery` finds. Any other directory under `extensions/` is loaded by `ExtensionDiscovery` when the application starts. No core file names an extension found by its directory, and its settings reach the containers through `.env.extensions`. Only a provider that extends `ExtensionServiceProvider` is registered from one.
- **Enabled by configuration.** An installed extension does nothing until its slug is in `DONOROS_ENABLED_EXTENSIONS`, read through `config/donoros.php`. `ExtensionRegistry` decides, and an extension cannot enable itself. Bind, listen, and add routes in `registerExtension()` and `bootExtension()`, which run only while it is enabled. Its migrations load either way.
- **Kinds.** An extension that is a payment gateway or a migration source implements `DeclaresKind` and returns its `ExtensionKind`. Settings → Extensions lists each kind under a heading that says what it is for, and Settings → Imports lists every installed migration source, turned on or not. A source is for moving to DonorOS, and its words never present it as a lasting connection.
- **Set aside, not fatal.** Ask extensions for what they add through `ExtensionRegistry::gather()`, never by calling one directly. An extension that throws there, or while it starts, is reported, recorded in `ExtensionProblems`, and no longer counted as enabled, and the core carries on. A widget or a profile section is drawn by `App\Filament\Extensions\ExtensionParts`, before the page's own view begins: one that throws while it is mounted or drawn is reported through `ExtensionProblems::couldNotDraw()`, a notice stands in its place, and the extension stays enabled. Never mount an extension's component from inside a core view. One whose `extra.donoros.requires` names another major version or a later release is not run. `config('donoros.version')` is the version, kept in step with the changelog by a test.
- **Ledger guardrails.** An extension never writes to a core table, through a model or through SQL, and never alters one. It changes a core record only by calling the action in `App\Actions` that the workspace calls. Its own tables are named `ext_<slug>_*`. It may read core models.
- **Public seams.** An extension builds on the seams RFC 002 lists and on nothing else: domain events, the contract and registry, the panel hooks, `PaymentGatewayManager::extend()`, `ImportSourceManager::extend()`, the abilities and those an extension declares, `ExtensionTool`, the page concerns in `App\Filament\Concerns`, `RecordLinks`, the read services in `App\Services\Giving`, the money form parts, `ConstituentSelect`, `App\Casts\DateOnly`, `InvariantViolationException`, and the public demo contracts. Everything else is internal. `App\Services\Extensions\PublicSeams` is the list in code. Add a seam to it, to the RFC, and to the guide together. Do not rename or remove a seam within a major version: `tests/Fixtures/Extensions/public-seams.php` records what each one offers, and the suite fails when something recorded is gone.
- **The check.** `php artisan donoros:extension:check` runs `ExtensionInspector` over an extension's files, reports an ability or an AI tool that is not named for its extension, and `tests/Feature/Extensions/EveryExtensionTest.php` runs it over every directory under `extensions/`. A rule every extension must keep is added there, with a case in the inspector's tests.
- **Domain events.** A core action raises its event through `DomainEventDispatcher::raise()`, which dispatches once the outermost transaction commits and reports a listener's failure without passing it on. Nothing is raised for work that is rolled back. An event is a `final readonly` class in `App\Events` that implements `DomainEvent` and has a case in `DomainEventType`. It carries ids and plain values: no model, name, contact detail, or secret. Every ledger entry raises exactly one of `GiftPosted` or `GiftReversed`.
- **The events.** `GiftPosted`, `GiftReversed`, `GiftAdjusted`, `BatchClosed`, `BatchPosted`, `ReceiptIssued`, `ReceiptVoided`, `ConstituentCreated`, `ConstituentUpdated`, `ConstituentMerged`, `RecurringPlanCreated`, `RecurringPlanPaymentFailed`, `RecurringPlanCanceled`, and `McpInvocationRecorded`. Add an event to RFC 002 and to `tests/Feature/Events/DomainEventsTest.php` when an action begins to raise it.
- **Panel hooks.** An extension adds pages through `filamentPlugin()`, widgets to Home through `ContributesToHome`, sections and actions to a constituent's profile through `ContributesToConstituentProfile` and to a gift's page through `ContributesToGift`, and cards to Views & Reports through `ContributesToReports`, each leading to a page that uses `BelongsToViewsAndReports`. The giving pages take nothing from an extension. Its settings pages take a slug under `settings/extensions/<slug>`, use `HasSettingsSubNavigation`, and check `Ability::ManageExtensions` or a narrower ability. A destination it adds to the sidebar takes the group `Extensions::NAVIGATION_GROUP`. Do not edit a core view to place extension content.
- **Abilities of an extension.** An extension that needs a line the core's abilities do not draw implements `DeclaresAbilities`. An ability is named `<slug>.<name>` and held by Admin and the roles the extension names: a fixed list, stored nowhere and edited by nobody. `ExtensionAbilities` answers the gate for a name that begins with an installed slug, so it is checked by name wherever a core ability is, and `RequiresExtensionAbility` checks it on a page. Nobody holds one while its extension is off. Do not add a screen that assigns abilities.
- **AI tools of an extension.** An extension adds tools through `ContributesToAi`. Each extends `ExtensionTool`, which is read-only and rolls back whatever its `read()` wrote, and is named `<slug>_<name>`. `ExtensionTools` gathers them, and `DonorOsServer::everyTool()` is the core's tools followed by theirs. The assistant offers them on the extension's own pages and on the pages it adds to. An extension adds no drafting tool, prompt, or resource.
- **Volunteer Hours.** `extensions/volunteer_hours` keeps shifts in one table of its own, in whole minutes. It declares no ability: `ViewConstituents` sees hours and `ManageConstituents` logs them. A shift names its person by an id with no foreign key, so that it follows them through a merge. Hours are never revenue.
- **Matching Gifts.** `extensions/matching_gifts` is the model for an extension that works with the ledger: an ability of its own, a section and an action on a gift's page, a view under Views & Reports, and a read tool. A match is written only through its actions. The employer's gift is recorded by `RecordGiftAction`, with an `employer_match` soft credit to the donor, in the transaction that marks the match received. An awaited match is never revenue. `employer_id` has no foreign key, so that a match follows its employer through a merge. The form starts with the donor's employer when they have one current affiliation as an employee. On a demo `SeedDemoMatchesAction` adds a match at each stage, through the same actions.
- **Outbound Webhooks.** `extensions/webhooks` is the first official extension and the model for one that reacts to events. Its endpoints and deliveries are written only through its own actions. `UrlGuard` checks an address when it is saved and again before each request, which goes only to the addresses that were checked. A signing secret is stored encrypted and shown once. A response body is never stored, and a delivery keeps ids and values, never a name or contact detail. The log keeps thirty days: `webhooks:prune` runs daily on the scheduler, and recording a delivery prunes it at most once a day where there is no scheduler.
- **Authorize.net.** `extensions/authorize_net` is a payment gateway driver, and the model for another. It takes cards only: Authorize.net reports no bank payment that is later returned, so one is never recorded. A webhook only names a transaction. The driver reads it back from Authorize.net's XML API, where an amount is text, and passes that to `MoneyService`: the JSON number in a webhook is never used. A checkout is written only through the extension's actions, and holds what the donor said, encrypted, until the payment is recorded. A recurring gift is a first payment and then a subscription, which the driver starts when that payment is reported. Each step is looked for at Authorize.net before it is made, so an event that is worked again starts nothing twice. A charge that fails is reported with no next attempt, and no expiry month is ever reported: Authorize.net masks it. Its tests use `DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet`, which fails a request that was not prepared. The guides call it pending verification until it has been run against a sandbox account: keep that notice until a maintainer removes it.
- **Migration sources.** An official import source only reads: it sends no request that would change a record in the other system, and its tests fail one that would. It keeps no response body, puts none in a message or a log, and hands over no card or bank detail. One that reads a folder of exported files writes to none of them, tells what each holds from its columns, and throws `ImportSourceChangedException` when they change while it reads. An ID it gives a gift stays the same when the other system adds to that gift later, so that a second migration never records the same money again. Its guide calls it pending verification until it has been run against a live account: keep that notice until a maintainer removes it.
- **Tests.** An extension's tests live in `extensions/<slug>/tests` and run with the suite on both databases. `Tests\TestCase` enables the extension a test file belongs to, so `phpunit.xml` names only what the core's own tests need. Test the disabled state with `Tests\Fixtures\Extensions\BootsWithExtensionsDisabled`. Keep the test that records every statement with `expectWritesOnlyTo()` and fails on a write outside `ext_<slug>_*`. Write a test's own extension to a temporary folder with `Tests\Fixtures\Extensions\ExtensionOnDisk`, under a slug no other test uses. No test reaches the network: `Tests\TestCase` refuses a request that was not faked, and Outbound Webhooks uses `FakeHostResolver::install()` and `Http::fake()`.

## AI connections

`docs/rfcs/003-mcp-byoai.md` is the design, and `docs/ai-connections.md` the guide. The server is `App\Mcp\Servers\DonorOsServer`, at `/mcp` over HTTP and as `donoros` over stdio.

- **Three tiers.** A tool, prompt, or resource reads or drafts, and says which in `tier()`. Reading changes nothing. Drafting writes through the actions the workspace calls, leaves nothing posted, and answers with a `review_url`. What `DonorOsServer::ALWAYS_WITH_PEOPLE` lists is never offered: posting, changing the ledger, receipts, charges, users, and settings.
- **Asked twice.** A primitive extends `DonorOsTool` or `DonorOsPrompt`, or uses `GuardsAccess`, and names the abilities it needs, which for an extension's tool may include its own. `McpAccess` decides in `shouldRegister()` and again in the handler: the organization's switches, an active user, the token's scope, the role, and the demo. Add each primitive to `tests/Feature/Mcp/AccessMatrixTest.php`.
- **Answers.** At most 50 rows a page, each amount as `*_cents` and `*_formatted`, figures from the services in `App\Services\Mcp` and `App\Services\Giving`, and text people typed wrapped as untrusted.
- **Recorded.** `RecordMcpInvocationAction` writes every request to the activity log. An argument is kept as given only when the primitive lists it in `keptArguments()`, and any other as its type and length. A refusal names a record by id, never by a name or contact detail, because the log keeps its words.
- **Connections.** Tokens, clients, and the organization's switches are written only by the actions in `App\Actions\Mcp`. Passport signs with the key `OAuthKeyStore` keeps in the database, unless `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` are set. A note or batch drafted through a connection keeps the connection's name in `created_via`.
- **Demo.** On a demo, connections only read, and a name a visitor typed is shown only when `McpConnection::DEMO_NAMES` lists it.
- **Tests.** No test reaches an AI app. Call `/mcp` with a token from `CreateMcpTokenAction`, or act with `Passport::actingAs()`.

## The assistant

`docs/rfcs/004-assistant.md` is the design, and `docs/assistant.md` the guide. The panel is `App\Livewire\Assistant`, beside every page of the workspace.

- **The same tools.** The assistant has no tool of its own but the one that opens another area. It uses those of `DonorOsServer`, run by `RunAssistantToolAction` inside `McpAccess::assisting()`, which holds it to the signed-in person's role and records it in the activity log under the transport `app`. Never give it another way to read or write a record.
- **By screen.** `AssistantScreens` names the screen from the route, and `AssistantArea` lists the tools a screen starts with. Add a new page to the first, and a new tool to an area, in the order it is useful. `AssistantScreensTest` fails for a page with no entry. The model is told the screen's name and the record's id, and never what is on the page.
- **Nothing saved unread.** A tool that drafts implements `ProposesDraft`: `proposal()` says what it would save, from the values it would use, and the person saves it through `DecideAssistantDraftAction`. Nothing else runs a drafting tool for the assistant. A proposal shows every value that would be saved.
- **Providers.** A provider is reached only through `App\Services\Assistant\Drivers\AssistantDriver`, and registered with `AssistantDrivers::extend()`. Its driver holds everything specific to it, returns its settings from `connectionSettings()`, and throws `AssistantUnavailableException` with words that are safe to show. Never log or show a provider's own message. Keys stay in the environment, and are API keys: never a sign-in to a person's AI subscription. Check a provider's current documentation before changing its driver, with the prices it lists.
- **One step a request.** `ContinueAssistantAction` asks the model once, runs what it asked for, and saves. A conversation is claimed while it does. Within a question, a reply goes back to its provider exactly as it came.
- **Kept briefly.** A conversation belongs to one person's sign-in, is encrypted, and is deleted a day after its last use. `assistant_usage` keeps tokens and an estimated cost, and no words. An answer is shown through `AssistantMarkdown`, which allows no HTML, no image, and no link that leaves DonorOS.
- **Off by default.** An admin turns it on under AI Connections. While it is off or not connected, no page shows any part of it, and no page may fail over it. On a demo `DemoDriver` answers the suggested questions from the sample data and asks no provider.
- **Tests.** No test reaches a provider. Call `scriptAssistant()` and give it replies through `Tests\Fixtures\Assistant\ScriptedAssistant`. Test a driver with `Http::fake()`.

## Demo mode

`DONOROS_DEMO_MODE` makes an installation a public demo: sample data that anyone may sign in to. It is off by default, and off it changes nothing.

- **One switch.** `App\Services\Demo\DemoMode` answers whether demo mode is on. `DemoModeServiceProvider` adds everything the demo shows and does, and adds nothing while it is off. Do not read the setting anywhere else.
- **Nothing leaves a demo.** Anyone may type anything there, so no email, webhook request, or payment goes out. `HoldDemoMail` stops every message and tells the person who asked. The giving pages use `DemoPaymentGateway`, whose checkout asks for no card and records the gift through `ReceiveWebhookAction`, as any gateway's event is. A feature that sends something out is held back on a demo, and says so.
- **Extensions.** An extension asks `App\Contracts\Extensions\PublicDemo`, never the service, and records what it would have sent as simulated. One with sample records of its own implements `ProvidesDemoData`.
- **Demo accounts.** The four accounts in `App\Enums\DemoAccount` are the ones `DemoNonprofitSeeder` creates. On a demo the sign-in page signs a visitor in as one, and the user actions refuse to change its role or password or to deactivate it. Setup stays closed.
- **Activity log.** `DemoActivityLog` writes one JSON line to the `demo_activity` channel for each sign-in, page view, and action, for the demo's operator. A line names a visitor by a key drawn from their session, the demo account, and the route, or the component and the methods called. It keeps no IP address, browser, typed value, name, contact detail, amount, or record, and a line that cannot be written never fails the request.
- **Reset.** `donoros:demo-reset` erases the database and seeds it again. It refuses unless demo mode is on, and refuses a database whose accounts are not the demo's. Keep both checks. The scheduler runs it every `DemoMode::RESET_EVERY_HOURS` hours, which is also what the notice says.
- **Tests.** `Tests\Fixtures\Demo\BootsInDemoMode` boots the application as a demo. Test what a demo changes there, and what an ordinary installation keeps in `tests/Feature/Demo/DemoModeOffTest.php`. `phpunit.xml` sets `DONOROS_DEMO_MODE` to off for the run, so that a value in `.env` never replaces the fixture's.

## Database enforcement

- The actions enforce every rule on both databases. PostgreSQL enforces the financial rules again with check constraints and ledger triggers, declared in migrations that run only on PostgreSQL.
- Tests of those constraints and triggers live in `tests/Feature/Database/Postgres` and belong to the `pgsql` group, which is skipped on SQLite. No other test may be skipped, and none may be skipped on PostgreSQL.

## Performance

`docs/performance.md` records how DonorOS runs at scale and how to measure it.

- **Measured, not guessed.** `php artisan donoros:benchmark-seed` writes a synthetic nonprofit into an empty database, up to a million constituents and ten million gifts, and `donoros:benchmark-run` times the workspace against it. Both refuse production and a demo, and the seeder refuses a database that holds a constituent or a gift. Measure a query that grows with the ledger at the largest preset, with its plan, before and after a change. Add a scenario to `BenchmarkScenarios` for a new page or count.
- **The one writer past the actions.** The seeder copies rows in bulk and raises no domain event, because an event for each would send millions of webhook deliveries. It still inserts each gift as a draft and posts it by update, so PostgreSQL's ledger triggers check every one. Nothing else writes this way.
- **Written to scale.** Find and count in SQL, and load only a page's rows, or a slice at a time. Write `NOT EXISTS`, never `NOT IN` over a subquery: once the list outgrows `work_mem`, PostgreSQL compares it row by row. A search across tables gathers ids through a lookup for each, as `WorkspaceSearchService` and `Constituent::search()` do, and never joins them with `OR`. A word shorter than `TrigramSearch::SHORTEST` characters is the one exception: no trigram index can narrow it, so each of those two tests a row for the word and reads rows in order until the page is full. `Gift::standing()` asks which gifts stand across the ledger. A query that is already about one donor's gifts asks with `standingForOneDonor()`, which looks each gift's reversals up.
- **A page does not wait for a count.** A count or a sum over the whole ledger beside a page's own work is a deferred Livewire component: Home's figures, cues, and data health, the two counts on the Receipts tab, each check on Data Health, and a pinned view's count on its card and above its own table. It stays live and is stored nowhere. A table whose total would be such a count reads a page of rows with `PaginationMode::Simple` and does not count them, as a pinned view and the ledger's acknowledgment filter do. What each campaign and fund has raised is a sum over the ledger too: its table is drawn first, and the page asks for the figures once it is shown.
- **An export reads its query once.** A CSV file of a whole list is streamed by a controller, which reads the rows through `App\Services\Export\RecordReader`: one statement, a slice in memory at a time. Never page through a list to export it, which runs its query again for every page, and never send one from a Livewire action, which holds the whole file in memory.
- **Relations are loaded.** `Model::preventLazyLoading()` is on in `local` and `testing`: load a relation before a loop reads it. `tests/Feature/Performance/QueryCountTest.php` holds Home, the two main tables, each pinned view, and a profile to as many queries with 50 rows as with 5.
- **Indexes for PostgreSQL.** A search compares `lower(column)`, through `LiteralSearchService` or Filament's own, and a trigram index on `lower(column)` serves both. `pg_trgm` is required: the migrations add it, and stop with the reason when they cannot. `tests/Feature/Database/Postgres/ScaleIndexesTest.php` holds each lookup to its index.

## Reporting

`docs/reporting.md` is the guide. Reporting tools read PostgreSQL through views, and through nothing else.

- **The views.** `App\Services\Reporting\ReportingViews` defines the `reporting_*` views, which the `create_reporting_views` migration creates on PostgreSQL only. Each follows the giving rules: posted entries only, signed amounts, hard credit apart from soft credit, the organization's fiscal year. A view holds no memo, check number, gateway identifier, or anything of a card, and only `reporting_donor_contacts` holds a name or contact detail.
- **A contract.** Within a major version a view only gains columns, at its end. `tests/Fixtures/Reporting/view-columns.php` records each view's columns, and `docs/reporting.md` lists them: change the three together. `ReportingViewsTest` holds the views to the answers of the services in `App\Services\Giving`.
- **Changing what a view reads.** A view's definition is replaced with `CREATE OR REPLACE`, which keeps who may read it. A migration that changes a column a view reads makes the change inside `ReportingViews::rebuild()`, which builds the views again and keeps their readers.
- **The role.** `php artisan donoros:reporting-role` creates the login a tool connects as, through `ReportingRoleService`: it reads the views and nothing else, holds a few connections, and its statements time out. It never touches the role DonorOS connects as or a role with more privileges. The password is never printed, logged, or sent: the server receives its SCRAM verifier.

## Deployment

`docs/self-hosting.md` is the guide an operator follows. Change it with whatever it describes.

- **One image.** `Dockerfile` builds the image that runs the application, the queue worker, and the scheduler. It holds no development dependencies and nothing secret, and takes its configuration from the environment. It runs as `www-data`, which can write only to `storage` and `bootstrap/cache`. The code belongs to root.
- **Compose stack.** `docker-compose.yml` defines `postgres`, `migrate`, `app`, `worker`, and `scheduler`. Only `migrate` applies migrations, and the other three start once it has finished.
- **Two logins.** `migrate` connects as the owner of the database, and then runs `donoros:app-login`, which makes the login the other three connect as through `App\Services\Database\AppLoginService`: rows may be read and written, and nothing may be created, altered, emptied, or dropped. Nothing the running application does may need more. A command that does, such as `donoros:reporting-role`, is run with `docker compose run --rm migrate`, and the guide says so. On a demo the login may rebuild the database. `tests/Feature/Database/Postgres/AppLoginTest.php` holds what it can and cannot do. Each container caches its own configuration, routes, views, and events on start. Keep the worker's `--timeout` and every job's `timeout` under the queue's `retry_after`.
- **Health.** `/up` answers for the database as well as the application, through `App\Listeners\CheckDatabaseHealth`. The `app` container is healthy only while it does.
- **Scheduler.** Housekeeping is scheduled in `routes/console.php`, and an extension schedules its own in `bootExtension()`. A task removes only what has expired. Work a person is waiting for belongs on the queue.
- **Environment.** A setting an operator may change is in `.env.example` with a default that is safe in production, is passed to the containers by `docker-compose.yml`, and is explained in the guide. Add a variable to all three. `tests/Unit/Deployment` fails when they part ways. The settings of an extension that is not official are not the core's to name: they reach the containers through the optional `.env.extensions` file.
- **Proxies.** The stack listens on `127.0.0.1` unless `APP_BIND` says otherwise. The image's web server trusts no proxy (`TRUSTED_PROXY=off`), so `TRUSTED_PROXIES` alone decides whose forwarded headers are believed.
- **Everything is in the database.** DonorOS keeps nothing durable on disk, so one dump is a complete backup. A feature that would keep files changes the backup scripts and the guide with it.
- **Scripts.** `scripts/backup.sh`, `scripts/restore.sh`, and `scripts/check-database-login.sh` work against the Compose stack. A script starts with `set -euo pipefail`, prints no secret, and passes ShellCheck. A restore replaces the database only once the backup has been read to the end.
- **Tried for real.** CI's `compose` job builds the image, starts the stack, and makes and restores a backup. Run `docker compose up -d --build --wait` before a change to any of these is complete.

## Code conventions

- Begin every PHP file with `declare(strict_types=1);`.
- Use PHP 8.4 features, such as property hooks and asymmetric visibility, where they make code clearer.
- Prefer Laravel 13's PHP attributes to the equivalent properties where idiomatic, as `App\Models\User` does with `#[Fillable]` and `#[Hidden]`.
- Model fixed sets of values as backed enums in `App\Enums`.
- Put business logic in Action or Service classes. Filament resources, pages, and Livewire components stay thin: they take input, call an action, and present the result.
- Match searched text as it was typed. Write a `LIKE` condition through `App\Services\Search\LiteralSearchService`, which escapes `%` and `_`. Filament's own table and global search already do.
- An address names a record by its id. List a route parameter that holds one in `AppServiceProvider::RECORD_KEYS`, so that any other key is answered with 404 before it reaches a query. An extension sets the pattern for its own in `registerExtension()`. `tests/Feature/Http/RecordAddressesTest.php` fails for a parameter that is neither listed nor text by design.
- Forwarded headers are trusted only from the proxies named in `TRUSTED_PROXIES`, read through `config/trustedproxy.php`. Unset, none are trusted.
- Cover every change in behavior with a Pest test.

## Interface

- The workspace is a single Filament panel, `App\Providers\Filament\AppPanelProvider`, mounted at `/`. Its sidebar has seven destinations: Home, People & Households, Gifts, Campaigns & Funds, Views & Reports, AI Connections, and Settings. Quick Gift (`App\Livewire\QuickGift`) and search sit in the top bar of every page.
- **Thin pages.** A resource, page, or Livewire component takes input, calls an action, and presents the result. Wrap the call in `ReportsInvariantViolations::attempt()` so a refused rule is shown and the modal stays open.
- **Figures come from services.** A page reads its totals from a service, such as `HomeDashboardService`, `ConstituentProfileService`, `TimelineService`, `StewardshipQueueService`, or `OperationalViewService`. A Blade view formats what it is given. It does not query, sum, or apply a giving rule.
- **Shared forms.** A form used in more than one place is a schema class beside its resource, with a state class that maps it to the action's data, as `GiftForm` and `GiftFormState` do for Quick Gift, draft editing, and adjustment.
- **Pinned views.** A view under Views & Reports extends `OperationalView`, takes its query from `OperationalViewService`, and exports CSV through `CsvExportService`. Its table reads a page of rows and does not count the view: `ViewCount` does, above the table. Its Export button is a link to `ViewExportController`, at an address that carries the table's search and sort, and Data Health's to `DataHealthExportController`.
- **Gifts tabs.** Gifts has three tabs, Ledger, Batches, and Receipts, through `HasGiftsSubNavigation`. A page that belongs to Gifts joins the tabs and is not added to the sidebar.
- **Settings tabs.** Settings has four tabs, Organization, Team & Access, Imports, and Extensions, through `HasSettingsSubNavigation`. Giving pages are a tab of Campaigns & Funds.
- **Public pages.** Setup, an invitation, and the giving pages are plain Blade views in `resources/views/public`, served by controllers through the `x-public.layout` component and styled by `resources/css/public.css`, which carries the workspace's tokens and none of the panel. Each works without JavaScript. Routes sit in the `throttle:public-pages` group, and a form adds `throttle:public-forms`.
- **Nothing typed is lost.** A screen for sustained entry saves each row to the database as it is completed, keeps the row in progress in the browser's `localStorage`, shows a quiet saved state, and offers a retry that keeps what was typed when a save fails. Batch entry is the model.
- **PDFs.** Documents are rendered by dompdf from Blade views with their styles inline, as `resources/views/receipts` does, and set in DejaVu Sans, which dompdf embeds. No headless browser. A download is served by a controller registered with the panel's authenticated routes.
- **The look.** The website's, made for a day's work: white and Mist, sturdy headings, soft corners, and 1px hairline borders. Deep Forest marks what can be done, mint the open destination or tab and the tile behind an icon, Emerald what went well and how far along it is, and Sun what could use a person's attention. An icon beside an item stands in a `dos-tile`, and one that needs attention adds `dos-tile-sun`. Nothing at rest in the workspace casts a shadow: only a menu, a dialog, or a notice does. The wash of mint and sun belongs to the sign-in pages and the public pages. Do not set headings in a serif or a light weight.
- Surface and text tokens (`canvas`, `panel`, `rail`, `mint`, `mint-strong`, `sun`, `hairline`, `field`, `ink`, `ink-soft`, `ink-muted`) and the `dos-*` utilities are defined in `resources/css/filament/app/theme.css`. The color roles (`primary`, `gray`, `success`, `info`, `warning`, `danger`) are registered in the panel provider. Use the tokens and roles, not individual shades. Text keeps a contrast of at least 4.5 to 1 with its surface, and the edge of a field 3 to 1.
- **Icons.** Each of the sidebar's destinations has a two-tone icon of its own, a case of `App\Enums\DuotoneIcon` drawn from `resources/svg`, and a gift on a timeline shares the one for Gifts. Every other icon is a Heroicon. A two-tone icon takes the color of the text around it, and its part marked `dos-icon-tint` takes the theme's `--icon-tint`. Add one from Phosphor's duotone set, under the license kept beside the files, and never give two destinations the same picture.
- The workspace opens in light mode, whatever the device prefers. Dark mode is each person's choice from the user menu, kept in their browser. Check a screen in both. The public pages have no menu, and are light on every device.
- Inter is the interface font and sets every figure. Use `font-display` (Schibsted Grotesk) for headings only, in bold or semibold, and `font-mono` (JetBrains Mono) for receipt numbers, GL codes, and check numbers.
- A page's own columns start at `page-lg` and `page-xl`, defined in the theme, and not at `lg` and `xl`: they leave room for the assistant while it stands beside the page. Check a page with the assistant open, at 1280 pixels wide.
- A page's own tabs are `dos-tabs` and `dos-tab`: words in a row, the open one on mint, as Filament's are.
- Use tabular numerals (`tabular-nums`) wherever figures are compared.
- Serve fonts, avatars, and other assets from the application. Do not load them from third-party hosts.
- Test a page as a Livewire component: fill the form, call the action, and assert on the database and on what is shown. Call `Repeater::fake()` before filling a repeater.

## Branding and attribution

- The product is branded DonorOS only. Interface footers, documentation, email and PDF templates, and the setup wizard carry no other brand.
- The logo is a wordmark: "Donor" with a green OS chip. `public/brand` holds only what the application serves: `donoros-logo.svg` for light surfaces and `donoros-logo-dark-bg.svg` for dark ones. The favicons are in `public`, drawn for 16 and 32 pixels with a chip that carries no lettering.
- `docs/brand` holds the brand guide and everything the application does not serve: the one-color black and white logos for print and for photographs, PNG versions, the icon, and the social card that a shared link shows. The icon is the "D" of the wordmark with the chip level with its cap height, on an Obsidian tile.
- `docs/brand/build-icons.py` draws the icon, the favicons, the social card, and the icon AI apps show beside DonorOS (`resources/images/donoros-icon-128.png`) from the wordmark. Change the script and run it. Do not edit what it writes.
- Use the files as they are. Do not redraw or recolor the logo, set it in type, or add effects to it. Keep clear space the height of the chip on every side. Below 120 pixels wide, use the icon.
- The brand colors are Ink `#111111`, Emerald `#0E9A67` on light surfaces, Bright Emerald `#2BC48A` on dark ones, Obsidian `#0F1412`, and Mist `#F6F7F5`. The interface carries them as the `ink` and `rail` tokens, the `success` role, and the dark canvas, beside Deep Forest `#1B4D3E`, the primary role, and Sun `#F4B740`, the warning role. Emerald is too light for text on white: words take `success` 700.
- Copyright notices name `DonorOS Contributors`, as `LICENSE` does.
- 143 Labs LLC created and maintains the project. Mention it only as a brief stewardship credit, as at the end of the README, and never as a co-brand or copyright holder.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
