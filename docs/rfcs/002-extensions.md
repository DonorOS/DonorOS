# RFC 002: Extensions

| | |
| --- | --- |
| Status | Proposed. The seams and the official extensions, Outbound Webhooks and Authorize.net, implement it as written. Amended for DonorOS 1.2.0 and later: see [Amendments](#amendments). |
| Date | 2026-12-12 |
| Scope | How work that does not belong in the core is added to DonorOS: the extension contract, discovery and enablement, the rules that protect the ledger, and the public seams an extension builds on |

## Summary

The core of DonorOS covers what nearly every nonprofit needs to raise money: constituents, gifts, batches, receipts, campaigns, funds, and reports. Work that only some organizations need, such as event ticketing, an accounting export, a sync with an email service, or another payment gateway, is added as an **extension**.

The main choices:

- An extension is a **Composer package** with a Laravel service provider. It is installed with the application: by Composer, or by placing its directory under `extensions/`.
- An installed extension does nothing until it is **enabled** in the environment, with `DONOROS_ENABLED_EXTENSIONS`. Enabling one is a change of configuration, not of code.
- An extension **never writes to a core table**. It keeps its own data in tables named `ext_<slug>_*` and reaches core records only through the core's actions.
- An extension builds on a small set of **public seams**: domain events, the extension contract and registry, panel hooks, payment gateway drivers, import sources, the core abilities, the read services, and the public demo contracts. Everything else in the application is internal and may change. The seams are one list in the code, and a check holds every extension to it.
- An extension that fails to start **does not stop the core**. It is reported, set aside, and named in Settings.

There is no marketplace and no installation from the browser. Settings lists what is installed and whether it is active, and nothing more.

## Terms

- **Core.** The application in this repository outside `extensions/`.
- **Extension.** A Composer package that implements `App\Contracts\Extensions\DonorOSExtension`.
- **Official extension.** An extension kept in this repository under `extensions/<slug>` and released with DonorOS.
- **Seam.** A class, interface, or convention the core promises to keep stable for extensions. The seams are listed under [Public seams](#public-seams).

## 1. Contract, discovery, and enablement

### The contract

An extension describes itself with one class:

| Method | Returns | Notes |
| --- | --- | --- |
| `slug()` | `string` | Lowercase letters, digits, and underscores, starting with a letter. It names the extension in configuration and in its table prefix, and never changes |
| `name()` | `string` | As shown in Settings |
| `version()` | `string` | The extension's own version |
| `description()` | `string` | One sentence on what it adds |
| `settingsUrl()` | `?string` | Where it is configured, if anywhere. Asked only while the extension is enabled |
| `filamentPlugin()` | `?Filament\Contracts\Plugin` | What it adds to the panel, if anything. Asked only while the extension is enabled |

An extension that adds to the Home page or to a constituent's profile also implements the interface for that hook. See [Panel hooks](#panel-hooks).

### Its kind

An extension that is a payment gateway or a source for a migration says so, by also implementing `App\Contracts\Extensions\DeclaresKind`:

| Method | Returns | Notes |
| --- | --- | --- |
| `kind()` | `App\Enums\ExtensionKind` | `PaymentGateway` or `MigrationSource`. It never changes, and it is asked whether the extension is enabled or not |

The kind is how Settings tells the extensions that take part in the workspace from those that connect it to a payment provider or bring another system's records over once. Settings → Extensions lists each kind under a heading of its own, and Settings → Imports lists every migration source that is installed, turned on or not. An extension of any other kind implements nothing more: it is listed with the rest.

### Discovery

An extension's service provider extends `App\Providers\ExtensionServiceProvider` and is named in its `composer.json` under `extra.laravel.providers`. The base provider does two things:

1. It registers the extension with `App\Services\Extensions\ExtensionRegistry` whether or not it is enabled, so Settings can list it.
2. It calls the extension's own `registerExtension()` and `bootExtension()` only when the extension is enabled. Routes, listeners, commands, and schedules are added there, so a disabled extension adds none.

An extension is found in one of two ways, and behaves the same either way.

- **By Composer.** A package installed with Composer is found by Laravel's package discovery. Outbound Webhooks is a path package: the root `composer.json` names `extensions/*` as a path repository and requires it.
- **By its directory.** A directory under `extensions/` that holds a `composer.json`, and that Composer has not installed, is found when the application starts. The core registers the namespaces under `autoload.psr-4` and the providers under `extra.laravel.providers`. No core file is edited: not the root `composer.json`, not `composer.lock`, not `phpunit.xml`. The directory is named for the extension's slug.

A directory is the way to add an extension an organization writes for itself. Only a provider that extends `ExtensionServiceProvider` is registered from one, so nothing found this way runs before it is enabled. Composer does not install what such an extension requires, so one that needs a library of its own is installed with Composer instead.

`php artisan make:extension <slug>` writes a new extension into `extensions/<slug>`: the package file, the extension class and its provider, a settings page, a first migration, and the tests below.

An extension keeps its tests in `extensions/<slug>/tests`. They run with the application's suite, on both databases, with the extension enabled. A test of the disabled state boots the application with `DONOROS_ENABLED_EXTENSIONS` empty.

### Compatibility

An extension may say which DonorOS it was built for, in its `composer.json`:

```json
"extra": { "donoros": { "requires": "1.2" } }
```

It is compatible with that version and every later one of the same major version, which is as far as the seams are promised to hold. One that asks for a newer DonorOS, or for another major version, is listed in Settings with the reason and is not enabled. Nothing of it is run, and its migrations are not loaded. One that says nothing is taken to be compatible.

### A failing extension

An extension is code that the core did not write. If one throws while it is registered or booted, or while the workspace asks for its plugin, widgets, sections, or actions, the exception is reported, the extension is set aside for that run of the application, and the core carries on. An extension that has been set aside is not enabled: nothing more is asked of it. Its migrations are still loaded, so a table it was waiting for is there the next time it starts. Settings → Extensions names it and says why. A directory that cannot be loaded at all, because its package file is unreadable or its provider is not an extension's, is named there too.

An extension that cannot start fails again on every request, so its failure is reported at most once a minute.

What an extension adds to a page of the core is drawn apart from that page. A widget on Home or a section on a constituent's profile that throws while it is mounted or drawn is reported, at most once a minute as above, and a short notice stands in its place. The extension is not set aside for it: what failed is one part of one page, and may be down to a single record. Each part is drawn on its own, so the rest of the page is shown, the extension's other parts and every other extension's included. This holds when the page is first shown and when the part loads or refreshes by itself afterward. The notice names the extension, and gives the reason only where the application is being debugged.

What a person does inside a part is not drawing: an action that throws there fails as it would in any component. So does a page of the extension's own.

This protects the workspace from an extension that cannot start, or cannot draw what it adds. It is not a sandbox: an enabled extension runs with the application's own access. See [What the guardrails are](#what-the-guardrails-are).

### Enablement

`DONOROS_ENABLED_EXTENSIONS` holds the slugs to enable, separated by commas, and is read through `config/donoros.php`. Unset, nothing is enabled.

```
DONOROS_ENABLED_EXTENSIONS=webhooks
```

- The registry decides from configuration alone. An extension cannot enable itself.
- A slug that names no installed extension is ignored, and Settings says so.
- A container image carries every official extension. A self-hosted installation turns one on by setting the variable and restarting, without building an image of its own.
- An organization's own extension sits in `extensions/<slug>` and is built into the image with the rest of the code. Its settings are passed to the containers in an optional `.env.extensions` file. Neither changes a file DonorOS ships.

### Migrations

An extension's migrations are loaded with the application's whenever the package is installed, enabled or not. Enabling an extension later therefore needs no further step, and disabling one keeps its data. Its tables stay empty until it is enabled. The one exception is an extension built for another DonorOS, whose migrations wait until it is compatible.

## 2. Ledger guardrails

These rules are not negotiable. An extension that breaks one is not accepted as official, and should not be installed.

1. **No writes to core tables.** An extension does not insert, update, or delete a row in a table the core owns, through a model or through SQL. It does not add a column, an index, a constraint, or a trigger to one.
2. **Core records change through core actions.** An extension that needs a gift recorded, reversed, or receipted calls the action in `App\Actions` that the workspace calls. The action applies every rule and raises the same events.
3. **Extension tables are prefixed.** Every table an extension creates is named `ext_<slug>_*`. A migration in an extension touches only tables with its own prefix.
4. **References do not bind the core.** An extension's table may refer to a core row by its id. A foreign key to a core table uses `cascade` or `set null`, so it never stops the core from removing a row.
5. **Reading is allowed.** An extension may read core records through the models in `App\Models`. The columns it reads are the schema in [RFC 001](001-domain-schema.md), which changes only by amendment. A figure that follows a giving rule, such as revenue, a donor's giving, or retention, is read from the [read services](#read-services), so that an extension's totals agree with the workspace's.
6. **Money stays in integer cents**, with its currency, as in the core.
7. **No card or bank account numbers**, and no gateway secrets, are stored, logged, or sent anywhere by an extension.

PostgreSQL remains the last line of defense. The ledger triggers and check constraints of RFC 001 refuse a change to a posted gift or an unbalanced designation whoever attempts it, an extension included.

### What the guardrails are

Three things hold an extension to these rules.

- **The check.** `php artisan donoros:extension:check <slug>` reads an extension's files and reports each rule it can see broken: a class from the core that is not a seam, a table without the extension's prefix, a foreign key that would bind a core table, a statement that writes to a core table, a file without strict types, a missing test. Without a slug it checks every directory under `extensions/`, and the application's own suite does the same, so an official extension and an organization's own are held to one standard. `--json` prints the findings for a tool to read.
- **The tests.** Every extension keeps a test that records each statement it runs and fails on a write to a table without its prefix. `Tests\Fixtures\Extensions\RecordsWrites` is the recorder, and `make:extension` writes the test.
- **The database.** On PostgreSQL the ledger's triggers and check constraints refuse a change to a posted gift or an unbalanced designation, whoever attempts it.

None of these is a sandbox. The check reads source code and cannot see a name that is built while the application runs. An extension is code the operator has chosen to run, with the application's access to the database. The guardrails make the right way the easy one and make a mistake visible. They do not make an untrusted extension safe to install.

## 3. Public seams

A seam is stable within a major version of DonorOS. A minor version may add to one: a new event, a new key in a payload, a new optional hook. It does not remove or rename. Classes not listed here are internal.

`App\Services\Extensions\PublicSeams` is this list in code. The check compares an extension's imports with it, and a test pins the public methods of every class on it, so that a seam cannot be renamed or removed by accident.

### Domain events

A core action raises an event when it has changed something an extension may care about. Events live in `App\Events`, implement `App\Contracts\Events\DomainEvent`, and are listed by the `App\Enums\DomainEventType` enum.

| Event | Name | Raised when |
| --- | --- | --- |
| `GiftPosted` | `gift.posted` | A gift enters the ledger, alone or with its batch |
| `GiftReversed` | `gift.reversed` | A reversal enters the ledger: a refund, a returned payment, or a correction |
| `GiftAdjusted` | `gift.adjusted` | A posted gift is corrected by a reversal and a replacement |
| `BatchClosed` | `batch.closed` | A batch is closed for posting |
| `BatchPosted` | `batch.posted` | A batch and its gifts are posted |
| `ReceiptIssued` | `receipt.issued` | A receipt or statement is issued |
| `ReceiptVoided` | `receipt.voided` | A receipt is voided |
| `ConstituentCreated` | `constituent.created` | A person or organization is added |
| `ConstituentUpdated` | `constituent.updated` | A constituent's own details are saved |
| `ConstituentMerged` | `constituent.merged` | A duplicate is merged into the record that is kept |
| `RecurringPlanCreated` | `recurring_plan.created` | A recurring plan begins with its first payment |
| `RecurringPlanPaymentFailed` | `recurring_plan.payment_failed` | A payment on a plan fails |
| `RecurringPlanCanceled` | `recurring_plan.canceled` | A plan is canceled |
| `McpInvocationRecorded` | `mcp.invocation_recorded` | An AI connection reads or drafts something, and the audit log records it ([RFC 003](003-mcp-byoai.md)) |

The rules:

- **After commit.** An event is dispatched only once the transaction that made the change has committed. A change that is rolled back raises nothing. Actions raise events through `App\Services\Events\DomainEventDispatcher`, and each event also implements `ShouldDispatchAfterCommit`.
- **One event for each ledger entry.** Every entry that reaches the ledger raises exactly one of `GiftPosted` or `GiftReversed`, however it was recorded: by hand, in a batch, by a gateway, or by an import. Listening to those two gives a complete feed of the ledger. An adjustment raises both, then `GiftAdjusted`, which ties the original to its reversal and its replacement.
- **Identifiers and scalars.** An event is immutable. It carries the ids of the records involved and a few stable values: amounts in cents, currency, dates, and status. It carries no model, no name or contact detail, and no secret. `payload()` gives the same values as an array with snake_case keys, ready to store or send. A listener that needs more reads it from the record.
- **Order.** The events of one transaction are dispatched together when it commits. An event raised by an action follows the events of the actions it called, so a summary such as `BatchPosted` or `GiftAdjusted` comes after its parts. No other order is promised.
- **Listeners cannot stop the core.** An exception thrown by a listener is reported and goes no further. The action's work stands, and its caller is not told. A listener that does more than a quick write runs on the queue.
- **Volume.** An import raises the same events as entry by hand, one for each record. Every request an AI connection makes raises `McpInvocationRecorded`, reads included, so an extension that follows it should expect one event for each.

`ConstituentUpdated` covers the details kept by `UpdateConstituentAction`: names, contact details, and preferences. A change of address or of household membership does not raise it yet. See [Deferred](#deferred).

### Extension contract and registry

`DonorOSExtension`, `DeclaresKind`, `ExtensionKind`, `ExtensionServiceProvider`, and `ExtensionRegistry`, as described in section 1. The registry answers what is installed (`all()`), which installed extensions are of a kind (`ofKind()`), what is enabled (`enabled()`, `isEnabled()`), which enabled extensions take part in a hook (`implementing()`), and what each of them answers when asked (`gather()`). The core asks through `gather()`: an extension that throws there is set aside, and the rest are still asked. An extension that was set aside, or was built for another DonorOS, is not enabled, whatever the environment says.

### Panel hooks

The workspace is one Filament panel. An enabled extension adds to it in six ways.

| Hook | How | Notes |
| --- | --- | --- |
| Pages, resources, and routes | `filamentPlugin()` returns a Filament plugin, which the panel registers | A page or resource that adds a destination sets its navigation group to `App\Filament\Pages\Extensions::NAVIGATION_GROUP`, so it is listed under Extensions, below the core destinations |
| Settings pages | A page with a slug under `settings/extensions/<slug>` that uses `HasSettingsSubNavigation` | It keeps the Settings tabs above it, with Extensions selected. It is reached from Settings → Extensions through `settingsUrl()` and is not added to the sidebar |
| Home | The extension implements `ContributesToHome` and names its widgets | Widgets are shown below the core's figures. Each decides who sees it with `canView()` |
| Constituent profile | The extension implements `ContributesToConstituentProfile` and gives `ProfileSection`s and actions | A section is a Livewire component shown as a card in the profile's side column. An action joins the profile's More menu |
| Gift | The extension implements `ContributesToGift` and gives `GiftSection`s and actions | A section is a Livewire component, mounted with `giftId` and shown as a card below the gift's own details. An action joins a More menu in the page's header, which is absent when no extension adds one. A section shows what the extension keeps about the gift. The gift changes only through the core's actions |
| Views & Reports | The extension implements `ContributesToReports` and gives `ReportCard`s | A card is a title, a sentence, and the address of a page of the extension's, listed after the core's views. It carries no count. The page takes a slug under `reports/` and uses `BelongsToViewsAndReports`, which keeps it out of the sidebar |

A section or a card names who sees it by an ability of the core, by one the extension declares, or by both, and is shown only to a person who holds each one given. What an extension adds to a page is drawn by `ExtensionParts`: a section that throws is replaced by a notice, a card or an action that throws sets its extension aside, and the page is drawn either way.

The giving pages take nothing from an extension. They are where a donor pays, and what appears there is the core's alone. An extension that needs a page for the public serves one of its own, as described below.

An extension builds its screens from Filament's components, which need no build step. The workspace's surface tokens and `dos-*` utilities are available to its views. An official extension's views are compiled with the workspace theme. Any other extension that needs styles of its own registers a compiled stylesheet as a Filament asset.

The page concerns in `App\Filament\Concerns` are part of this seam: `RequiresAbility`, `RequiresExtensionAbility`, `ReportsInvariantViolations`, `HasSettingsSubNavigation`, and `BelongsToViewsAndReports`. `App\Services\Extensions\RecordLinks` gives the address of a gift's page or a constituent's profile, and answers null to a person whose role may not open it. So is `App\Filament\Pages\Extensions`, for the address of Settings → Extensions (`getUrl()`), the breadcrumbs that lead to a page beneath it (`breadcrumbsTo()`), and the name of the sidebar group (`NAVIGATION_GROUP`). An extension reports a broken rule as the core does, by throwing `App\Exceptions\InvariantViolationException` from an action of its own.

Money on an extension's screens is taken and shown with the core's own parts, which are seams: `App\Filament\Forms\MoneyInput`, `App\Filament\Tables\MoneyColumn`, and `App\Filament\Infolists\MoneyEntry`.

A constituent is chosen with `App\Filament\Forms\ConstituentSelect`, the workspace's own picker, which is a seam. It searches by name or email as a person types and offers only constituents in use, so it never loads the whole list. `only()` keeps it to individuals or to organizations, and `excluding()` leaves the named constituents out.

An extension that serves a page to the public, such as a registration form, renders it in the `x-public.layout` component, puts its routes in the `throttle:public-pages` group, and adds `throttle:public-forms` to a form. The page works without JavaScript, as the core's public pages do.

### Read services

An extension reads these, and never writes through them. Each is a seam.

| Service | What it answers |
| --- | --- |
| `App\Services\Giving\GivingSummaryService` | A constituent's or a household's giving: hard credit, soft credit, tax-deductible total, first and last gift |
| `App\Services\Giving\RevenueService` | Revenue for a period, in total, by fund, and by campaign |
| `App\Services\Giving\DonorRetentionService` | Donors kept, gained, and lost between two periods |
| `App\Services\Giving\LybuntService` | Donors who gave in one period and not the next |
| `App\Services\Giving\RecurringGivingService` | Monthly sustainers and what they give |
| `App\Services\Giving\PledgeBalanceService` | What remains of a pledge |
| `App\Services\Giving\Data\*` | The values those services return, and `Period` |
| `App\Services\Organization\OrganizationSettingsService` | The organization's name, currency, and fiscal year |
| `App\Services\Money\MoneyService` | Parsing and formatting an amount in integer cents |
| `App\Services\Search\LiteralSearchService` | A `LIKE` condition that matches text as it was typed |
| `App\Casts\DateOnly` | A model's cast for a day with no time |

They follow the giving rules of [RFC 001](001-domain-schema.md): revenue is posted hard credit, reversals net out, and soft credit is recognition that is never added to revenue.

### Writing through actions

`App\Actions` is how an extension changes a core record, as guardrail 2 requires. An action's class and its data classes may be imported. They are the workspace's own write path and change as the workspace does: a minor version may add an argument with a default, and does not remove an action an extension could be calling without a note in the changelog.

### Payment gateway drivers

A gateway is a class that implements `App\Contracts\Payments\PaymentGateway`. An extension registers one by name:

```php
$this->app->make(PaymentGatewayManager::class)->extend(
    'example',
    fn (Container $app): PaymentGateway => $app->make(ExampleGateway::class),
);
```

The core registers Stripe the same way. The name is the gateway's `provider()`: it is stored with each gift and is the last segment of the gateway's webhook address, `/webhooks/{provider}`. `DONOROS_PAYMENT_GATEWAY` chooses which registered gateway the giving pages hand a donor to, and defaults to `stripe`.

A name holds up to 32 lowercase letters, digits, and underscores, and starts with a letter. `legacy_import` is refused: a record's external references keep an imported record's earlier identifier under it, and a gateway's identifiers under the gateway's name.

More than one gateway can be connected at once. Choosing another for the giving pages does not disconnect the one before it: its webhooks are still received, so recurring gifts that began there and refunds of its gifts are still recorded. Settings shows the gateway in use and every other that is connected.

Everything after the driver is the core's: the webhook is verified, recorded once, and applied through `RecordGiftAction` and `ReverseGiftAction`. A driver holds what is specific to its provider and nothing else.

The extension that holds a driver declares the kind `PaymentGateway`.

A driver answers a request it cannot verify with `App\Exceptions\InvalidWebhookException`, and a gateway that cannot be asked with `App\Exceptions\GatewayUnavailableException`, whose message is safe to show. Both are part of this seam.

That includes the names of its settings. A driver returns the environment variables that connect it from `connectionSettings()`, and Settings and Getting Started show the gateway's own label and variables. A driver that names none is described in general terms. The core names no provider outside its driver.

### Import sources

A source is another system that DonorOS can read records from. It is a class that implements `App\Contracts\Imports\ImportSource`, and an extension registers one by key:

```php
$this->app->make(ImportSourceManager::class)->extend(
    'example',
    fn (Container $app): ImportSource => $app->make(ExampleSource::class),
);
```

A key holds up to 32 lowercase letters, digits, and underscores, and starts with a letter. `csv` is refused: it is how an uploaded file is recorded. The key is the source's `key()`, and it names where the identifiers of its records are kept: under `legacy_import:` and the key, in the external references of [RFC 001](001-domain-schema.md).

**A source only reads.** It hands over records and writes nothing: no model, no action, no table of the core. Everything after it is the core's. The rows are staged, checked without touching a record, shown to a person, and imported through the actions the workspace uses, as section 9 of RFC 001 describes. A source therefore cannot reach the ledger.

| Method | What it answers |
| --- | --- |
| `key()`, `label()` | The key it is registered under, and the name a person knows the system by |
| `recordTypes()` | The kinds of record it holds, as `ImportType` cases. A migration imports them in the core's order, whatever order they are given in |
| `fields($type)` | The fields its rows carry for a kind of record, by key |
| `isConnected()` | Whether its settings are present. It asks nothing of the other system |
| `testConnection()` | Whether its credentials work, as a `ConnectionCheck`. It never throws |
| `connectionSettings()` | The environment variables that connect it, by name, as a `ConnectionSettings`. Both classes are the ones a payment gateway uses |
| `page($type, $cursor)` | The next records of one kind, as a `SourcePage` |

A `SourcePage` holds rows, each an array of text by field key, the cursor to ask for the next page with, how many records there are in all when the system says, and what the source read and left out. A null cursor asks for the first page, and a page with no cursor is the last. The cursor is an array of plain values that the source makes and only the source reads. DonorOS stores it with the run, so a source keeps no secret in it.

- **Fields.** A row is named by the keys of the fields an import reads, which [Migrating to DonorOS](../migrating.md#the-fields) lists. A key is part of this seam: within a major version it is not renamed or removed. An amount is text such as `1250.00`, never a float. A date is written `2024-03-15`. A value the source does not have is left out or blank.
- **Exact numbers.** A system that answers in JSON writes its amounts as numbers, which PHP's own decoder turns into floats. A source reads such an answer with `App\Services\Json\ExactJsonReader`, which gives every number as the exact decimal text it was written as, with an exponent applied: `1.5E3` is `1500`, and `-2.5e-1` is `-0.25`. No amount passes through a float.
- **What it leaves out.** A record the source reads and does not hand over, such as a kind DonorOS does not keep, is counted in the page's `leftOut`, by a short description of what it is, such as `private notes`. The run adds the counts up, and its page and its migration's show them. A count is all that is kept: never the text of such a record.
- **Order.** A record that names another comes after it: a campaign after the campaign it is part of, and a refund after its gift. A source's records keep the order it gives them in.
- **Identifiers.** Each record carries its identifier in the other system. A row whose identifier is on file is never imported twice, so a migration is safe to run again.
- **When it cannot be read.** A source that cannot be reached, or is asked too often, throws `App\Exceptions\ImportSourceUnavailableException` with a message that is safe to show and, when the other system gave one, how long to wait. The run stays where it stands and is carried on from its cursor. Any other exception stops the run with a general message and is reported.
- **When its records change.** A source that finds that the records it was reading changed while it read them, so that what it handed over may be incomplete, throws `App\Exceptions\ImportSourceChangedException` with a message that is safe to show. The rows staged for the run are let go, and the run waits for a person to read it again from the start. Nothing of it was imported, because a run is checked only once it has been read to the end.
- **Settings.** A source reads its credentials from the environment through a configuration file of its own, and returns only their names. Settings shows them. A source found by its directory takes its settings from `.env.extensions`, official or not.
- **A file of its own.** A source that also implements `App\Contracts\Imports\ProvidesHeaderPresets` names the columns of the files its system exports, so that a file exported by hand is matched to fields without a person choosing each one.
- **Its kind.** The extension that holds a source declares the kind `MigrationSource`. Settings → Imports then lists it while it is turned off too, with how to turn it on: a source is registered only while its extension is enabled, so the kind is how the page knows of it. A source is for moving to DonorOS, not for keeping two systems in step, and the page says to turn it off once the migration is done.
- **On a public demo** no source is offered: a visitor could point one at any address. Settings → Imports lists none, turned on or not.

No test reaches a source's system. `Tests\TestCase` refuses any request a test did not fake.

The contract is settled as of 1.2.0. Like every seam, it is not renamed or removed within a major version.

### Abilities

An extension gates what it adds with the abilities in `App\Enums\Ability`, in the same three places the core does: a policy, `RequiresAbility` on a page, and `->authorize()` on an action. `Ability::ManageExtensions` covers seeing what is installed and configuring it, and belongs to the Admin role.

An extension does not add roles or permissions for single users. One that needs a distinction the core does not make declares an ability of its own: it implements `DeclaresAbilities` and returns an `ExtensionAbility` for each, with a name, the words Settings shows for it, and the roles that hold it.

- **Its name** is the extension's slug, a dot, and lowercase letters, digits, and hyphens, such as `matching_gifts.track`. An extension that declares one under any other name is reported and set aside.
- **Who holds it** is a fixed list of roles, as a role of the core is a fixed list of abilities. Admin always holds it. Nobody does while the extension is off or has been set aside, and a user who cannot sign in holds nothing. It is stored nowhere, and no screen edits it: Settings → Extensions lists each extension's abilities with their roles.
- **How it is checked.** `ExtensionAbilities` answers the gate for any name that begins with an installed extension's slug and a dot, so the ability is checked by name wherever a core ability is: `RequiresExtensionAbility` on a page, `authorize()` on an action, `can()` on a user, the `extensionAbility` of a section or a card, and `abilities()` of a tool. A name of that form that no enabled extension declares is refused. A gate an extension defined for itself under any other name is left as it was.

### AI tools

An extension adds tools to the MCP server of [RFC 003](003-mcp-byoai.md) by implementing `ContributesToAi` and returning classes that extend `App\Mcp\Tools\ExtensionTool`.

- **Read only.** `ExtensionTool` fixes the tier at reading. It runs the tool's `read()` inside a transaction and rolls it back, so a tool that writes, by mistake or by design, leaves nothing behind. An extension adds no drafting tool, and nothing that `DonorOsServer::ALWAYS_WITH_PEOPLE` lists.
- **Named for the extension.** A tool's name is the slug, an underscore, and lowercase letters, digits, and underscores. One that is not, one that takes a core tool's name, or a class that does not extend `ExtensionTool`, sets the extension aside.
- **Guarded and recorded as the core's are.** `McpAccess` decides before the tool is listed and again when it is called, by the organization's switches, the token's scope, the person's role, and the abilities the tool names, which may be the core's or the extension's own. `RecordMcpInvocationAction` writes every call to the activity log, and keeps an argument as given only when the tool lists it.
- **Listed with its owner.** The AI Connections page names the extension beside each of its tools.

An extension adds no prompt and no resource.

### Public demo

`DONOROS_DEMO_MODE` makes an installation a public demo: sample data that anyone may sign in to. A demo is open to strangers, so nothing typed there may reach another server. Two contracts in `App\Contracts\Extensions` let an extension take part.

| Contract | What it is for |
| --- | --- |
| `PublicDemo` | `isEnabled()` answers whether this installation is a demo. An extension that sends anything out asks first and, on a demo, records what it would have sent without sending it |
| `ProvidesDemoData` | An extension that has sample records of its own implements `seedDemoData()`. The demo nonprofit's seeder calls it on each enabled extension, once the core's sample data is committed and its events have been raised |

An extension seeds through its own actions and into its own tables, as it writes anywhere else. Whether an installation is a demo is decided by the environment alone, and an extension cannot change it.

## 4. Settings → Extensions

An admin sees every installed extension with its name, version, description, and whether it is active, and a link to its settings when it is active and has any. Payment gateways and migration sources are listed under headings of their own, each with a sentence on what that kind is for, and the rest under one more when either is present. The heading over migration sources says that one reads another system so that its records can be brought over, changes nothing there, and keeps nothing in step, and it leads to Settings → Imports. The page changes nothing. It says how an extension is turned on, and names any slug in the configuration that matches nothing installed. It also names an extension that could not start, one built for another DonorOS, and a directory under `extensions/` that could not be loaded, each with the reason, and it states the version of DonorOS that is running.

## 5. Outbound Webhooks

The first official extension, in `extensions/webhooks`, is built on the seams above and nothing else. It sends a signed HTTP request to an address the organization chooses whenever a domain event it subscribed to is raised, so that automation tools, chat, email services, and anything else that accepts a webhook can follow what happens in DonorOS.

### Tables

`ext_webhooks_endpoints`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `name` | `varchar(100)` | no | | What the endpoint is for |
| `url` | `varchar(2048)` | no | | Where events are sent |
| `secret` | `text` | no | | The signing secret, encrypted with the application key |
| `events` | `jsonb` | no | | The names of the events it receives |
| `includes_contact` | `boolean` | no | `false` | Whether an event carries the constituent's name and email address |
| `is_active` | `boolean` | no | `true` | A paused endpoint receives nothing |

`ext_webhooks_deliveries`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `uuid` | `uuid` | no | | Sent as `X-DonorOS-Delivery`. Unique |
| `endpoint_id` | `bigint` | no | | FK `ext_webhooks_endpoints`, cascade |
| `event` | `varchar(64)` | no | | The event's name |
| `payload` | `jsonb` | no | | The event's own values: ids, amounts, dates |
| `is_test` | `boolean` | no | `false` | Sent from Send test event |
| `status` | `enum` | no | `pending` | `pending`, `delivered`, `failed` |
| `attempts` | `smallint` | no | `0` | |
| `response_status` | `smallint` | yes | | The HTTP status of the last attempt |
| `duration_ms` | `integer` | yes | | How long the last attempt took |
| `error` | `varchar(255)` | yes | | Why the last attempt failed, in brief |
| `last_attempt_at` | `timestamptz` | yes | | |
| `next_attempt_at` | `timestamptz` | yes | | When it is tried again |
| `delivered_at` | `timestamptz` | yes | | |

- Indexes: unique `(uuid)`; `(endpoint_id, id)`; `(created_at)`.
- A response body is never stored. A delivery older than 30 days is pruned.
- The log holds no name, address, or contact detail. Where an endpoint asks for the constituent's name and email address, they are read when the request is sent.

### The request

```
POST <endpoint url>
Content-Type: application/json
User-Agent: DonorOS-Webhooks/<version>
X-DonorOS-Event: gift.posted
X-DonorOS-Delivery: <uuid>
X-DonorOS-Timestamp: <unix seconds>
X-DonorOS-Signature: v1=<hex>
```

The signature is the HMAC-SHA256 of `<timestamp>.<body>` under the endpoint's secret. A receiver computes the same value, compares it in constant time, and refuses a timestamp more than a few minutes old. The secret is shown once, when the endpoint is created or the secret is rotated.

The body names the delivery, the event, and when it was sent, with the event's payload under `data`.

### Where a request may go

A webhook is a request the server makes to an address someone typed, so the address is checked when it is saved and again each time a request is sent.

- The scheme is `https`. Plain `http` is accepted only outside production.
- The address carries no user name or password, and no space, control character, or backslash.
- The host is an IP address or a plain name of letters, digits, hyphens, and dots. A name that some clients would read as an IP address, such as `127.1` or `0x7f.0.0.1`, is refused.
- The host is resolved, and every address it resolves to must be public. Loopback, link-local, private (RFC 1918), carrier-grade NAT, unique local IPv6, and other reserved ranges are refused, as is an IPv6 address that wraps one of them.
- The request is sent to the address that was checked, so a host cannot answer one way for the check and another for the request. Redirects are not followed.

The resolver sits behind `DonorOS\Webhooks\Contracts\HostResolver`, so a test answers for the network.

An operator whose receiver runs on their own network sets `DONOROS_WEBHOOKS_ALLOW_PRIVATE_NETWORK=true`, which admits loopback and private addresses. Link-local addresses stay refused. `DONOROS_WEBHOOKS_REQUIRE_HTTPS=false` accepts plain `http` in production, for a receiver on that network. Both are read from the environment and cannot be changed from the workspace.

### Delivery

A queued listener records one delivery for each active endpoint subscribed to the event and queues a job for each. A job makes one attempt, with a ten-second limit. Any response outside 200–299, and any failure to connect, is a failed attempt.

A failed attempt is tried again after one minute, then after five times as long each time, up to six hours: six attempts over about nine hours. After the sixth, the delivery is marked failed and can be sent again by hand, under the identifier it had. A delivery refused by the address check is marked failed at once, and so is one whose endpoint was paused before it was sent.

Each attempt is claimed by its number before the request is made, so an attempt is made once however many jobs ask for it. Delivery is still at least once: a receiver may answer after the time limit, and be sent the event again. A receiver that must not act twice keeps the `X-DonorOS-Delivery` values it has seen.

The log is pruned every day by the scheduler, through the `webhooks:prune` command that the extension adds and schedules while it is enabled. It is also pruned as deliveries are recorded, at most once a day, so an installation that runs no scheduler keeps a bounded log.

### On a public demo

A demo sends no request and looks up no host. An address is still checked as it is written, so one that names a private or reserved IP address is refused. Each attempt is recorded as delivered with no response status, and the log shows it as simulated. The demo nonprofit is given one sample endpoint with a simulated test event.

### Disabled

With `webhooks` absent from `DONOROS_ENABLED_EXTENSIONS`, the extension registers no page, no route, no listener, and no schedule. It is listed in Settings as inactive.

## 6. Authorize.net

The second official extension, in `extensions/authorize_net`, is a payment gateway driver built on the seams above and nothing else. It takes a gift by card on the payment page Authorize.net hosts (Accept Hosted), and a recurring gift through Authorize.net's Automated Recurring Billing. Its slug is `authorize_net`. Gifts and plans are stored under that name, and its webhooks arrive at `/webhooks/authorize_net`.

The driver is written from Authorize.net's published API reference and schema, and its tests run against a stand-in for the API. Until it has been run against an Authorize.net sandbox account, the guides say that it is pending verification.

### Cards only

Authorize.net sends no webhook when a bank debit is returned. A gift paid from a bank account could therefore stand in the ledger after the bank had taken the money back, and nothing would say so. The driver takes cards only:

- The hosted payment page is opened with its bank account fields off.
- A payment that DonorOS started and that was paid from a bank account all the same, such as a subscription edited by hand at Authorize.net, is not recorded. Its event is marked failed with the reason, for a person to deal with.

### Table

`ext_authorize_net_checkouts`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `reference` | `varchar(20)` | no | | Twenty random lowercase letters and digits. Sent to Authorize.net as the invoice number, which is how a payment is known to be one DonorOS started. Unique |
| `amount_cents` | `bigint` | no | | The whole charge, with any fee the donor chose to cover |
| `currency` | `char(3)` | no | | |
| `frequency` | `varchar(16)` | yes | | Null for a one-time gift |
| `fund_id` | `bigint` | yes | | FK `funds`, set null |
| `campaign_id` | `bigint` | yes | | FK `campaigns`, set null |
| `description` | `varchar(255)` | no | | What the donor is paying for, as the payment page shows it |
| `cancel_url` | `varchar(2048)` | no | | Where a donor who turns back is sent |
| `donor` | `text` | yes | | The donor's email address and what they said on the giving page, encrypted with the application key. Cleared when the payment is recorded |
| `form_token` | `text` | yes | | The token that opens the hosted payment page, encrypted. Cleared when the payment is recorded |
| `token_expires_at` | `timestamptz` | yes | | Authorize.net honors a token for fifteen minutes |
| `transaction_id` | `varchar(32)` | yes | | The payment, once Authorize.net reports it |
| `customer_profile_id` | `varchar(32)` | yes | | For a recurring gift: the customer profile the subscription charges |
| `payment_profile_id` | `varchar(32)` | yes | | |
| `subscription_id` | `varchar(32)` | yes | | For a recurring gift: the subscription. Unique |
| `subscription_starts_on` | `date` | yes | | The day of the subscription's first charge, which every later charge is counted from |
| `completed_at` | `timestamptz` | yes | | When the payment was reported |

- Indexes: unique `(reference)`; unique `(subscription_id)`; `(completed_at, created_at)`.
- A checkout is written only through the extension's actions, which refuse an amount that is not positive.
- Authorize.net carries no metadata with a payment, so what the donor said on the giving page waits here, encrypted, until the payment is reported. It is cleared in the transaction that records the gift.
- A checkout that was never paid is pruned after 45 days, which is longer than Authorize.net holds a payment for review. A checkout that was paid is kept: it holds no personal detail, and is how a later charge, refund, or change is known to belong to DonorOS.
- No card number, expiry date, or security code is stored, and none ever reaches DonorOS.

### A checkout

1. `startCheckout()` asks Authorize.net for a form token (`getHostedPaymentPageRequest`), with the amount as a decimal string made from integer cents, the reference as the invoice number, the donor's name and address to fill the form, and bank account fields off. A refusal is a `GatewayUnavailableException`, and nothing is stored.
2. The checkout is stored, and the donor is sent to a page of the extension's own, `/authorize-net/checkout/{reference}`. Authorize.net's page is opened by a form post, not by a link, so this page holds the form: one button that posts the token to Authorize.net. It is drawn in the public layout and works without JavaScript. With JavaScript the form is posted once without the button being pressed, so a donor who comes back to the page is not sent on again. The page is never cached and sends no referrer, and it answers 404 once the checkout is paid or its token has run out.
3. The donor pays on Authorize.net's page and is offered a link back to the giving page's thanks.
4. Nothing is recorded until Authorize.net's webhook reports the payment.

### Events

A webhook carries `X-ANET-Signature`, the HMAC-SHA512 of the body under the account's Signature Key. The signature is compared in constant time before the body is read. A notification names a transaction or a subscription and little else, and gives an amount as a JSON number. The driver therefore reads the transaction or the subscription back from the API as XML, where every amount is text, and passes it to `MoneyService`. No amount passes through a float.

An event is stored under the notification's identifier and the identifier of what it is about, joined by a colon. Authorize.net's own record of a notification it has delivered leaves out what the notification was about, so when staff work a failed event again the driver reads the kind of event back from Authorize.net and takes the transaction or subscription from the identifier it stored.

A payment is recorded only once Authorize.net has approved it and is capturing or has settled it. One that is held for review is left until Authorize.net approves it, and one that was declined, or that failed, is never recorded.

| Event | What it becomes |
| --- | --- |
| `net.authorize.payment.authcapture.created` | An approved card payment whose invoice number is a checkout's: `PaymentSucceeded` for a one-time gift, `InstallmentPaid` for the first or a later charge of a recurring gift. A declined charge of a subscription: `InstallmentFailed`. Anything else: nothing |
| `net.authorize.payment.fraud.approved` | The same, for a payment that was held for review and then approved |
| `net.authorize.payment.refund.created` | `PaymentReturned` for the amount of that refund |
| `net.authorize.payment.void.created` | `PaymentReturned` for the whole payment, recorded as a refund |
| `net.authorize.customer.subscription.suspended` | `SubscriptionChanged`, stored as `failed` |
| `net.authorize.customer.subscription.terminated`, `.cancelled` | `SubscriptionChanged`, canceled |
| `net.authorize.customer.subscription.updated` | The subscription is read back: `SubscriptionChanged` with its amount and schedule, and canceled if it has ended |

A payment, refund, or subscription that DonorOS did not start is left alone: an Authorize.net account often serves more than DonorOS. A payment is DonorOS's own when its invoice number is a checkout's reference, or when it is a charge of a subscription a checkout started.

A suspension, a termination, and a cancellation are each taken at the event's word, and nothing is read back for them: a reading taken later could not say what had happened then. An update never changes whether a plan is charging, unless the subscription has ended. A plan that failed is active again when its next charge is paid.

A refund that was recorded and then voided at Authorize.net cannot be undone in a ledger that only grows. Its event is marked failed with the reason, for a person to record the gift again.

### Recurring gifts

Authorize.net's hosted page takes one payment. A recurring gift is that payment and then a subscription, which the driver creates when the payment is reported:

1. The customer profile kept under the checkout's reference is looked for (`getCustomerProfileRequest`), and made from the transaction when there is none (`createCustomerProfileFromTransactionRequest`).
2. A subscription is created on that profile (`ARBCreateSubscriptionRequest`) for the checkout's amount, with no end, whose first charge is one interval after the payment. A subscription the profile already has is used instead.
3. The payment is reported as `InstallmentPaid` under the subscription's identifier, so the core creates the plan as it does for any gateway.

The driver's own writes are undone with the event when the gift cannot be recorded, and what Authorize.net was asked to keep is not. The steps are therefore safe to repeat without anything the checkout remembers: each is looked for at Authorize.net before it is made, and a refusal as a duplicate is answered by looking again. An event that is worked again creates neither a profile nor a subscription twice. The checkout is read under a lock while this is done, so two notifications of one payment cannot both start a subscription.

A profile that was only just made may not be known to recurring billing yet. A subscription that is refused for that reason fails the event with an error, nothing is recorded, and it is started when Authorize.net delivers the payment again, which it does three minutes after an error.

A frequency is kept as the interval Authorize.net counts in: seven days, or one, three, or twelve months. The day of the next charge is counted from the day of the subscription's first, and falls on a month's last day when the month has no such day, as Authorize.net counts.

Later charges arrive as payments that name the subscription. Authorize.net does not try a charge again once it has failed:

- A charge that fails is `InstallmentFailed` with one attempt and no next attempt, so the plan is marked failed and the donor reaches the stewardship queue. The reason is a phrase of the driver's own for Authorize.net's response reason code, and Authorize.net's sentence is never kept. The next scheduled charge, if it is paid, makes the plan active again.
- A card that is declined on the payment page is not a charge of the subscription, and changes no plan.
- Authorize.net suspends a subscription whose first charge is declined, and one whose first charge after an edit is declined. It terminates a suspended subscription that is not corrected by its next charge date.
- A charge of a subscription whose first payment was never recorded is recorded all the same: the checkout takes the subscription the charge names, and the plan begins with that charge.

### What it leaves out

- **The month a card expires.** Authorize.net masks the expiry date wherever it reports a payment. The driver reports none, and does not ask Authorize.net to unmask the date of a card it keeps, so a plan paid through Authorize.net is never listed under Expiring Cards.
- **Changing or canceling a recurring gift.** Both are done at Authorize.net, and followed from its events.
- **Disputes.** Authorize.net sends no webhook for a chargeback. One is recorded by hand, as a reversal.
- **Giving links.** Authorize.net hosts no page of its own that DonorOS could link to. A giving page is used instead.
- **Refunds from DonorOS.** A refund is made at Authorize.net, and recorded when its webhook arrives.

### On a public demo

A demo reaches no other server. The extension registers no gateway and no route there, and its entry in Settings says so. The demo gateway takes the giving pages, as it does for any installation.

### Disabled

With `authorize_net` absent from `DONOROS_ENABLED_EXTENSIONS`, the extension registers no gateway, no route, no command, and no schedule, and `/webhooks/authorize_net` answers as an unknown gateway does. It is listed in Settings as inactive.

## 7. Matching Gifts

`extensions/matching_gifts` follows an employer's match of a donor's gift, from the day it is expected to the day it arrives. It is the model for an extension that adds a feature to the workspace.

### Table

`ext_matching_gifts_matches` holds one row for each match.

| Column | Type | Notes |
| --- | --- | --- |
| `gift_id` | foreign key | The donor's gift. Cascades |
| `employer_id` | bigint, nullable | The organization expected to match it. No foreign key: when two records of an employer are merged, the duplicate may be deleted before `ConstituentMerged` is raised, and the listener moves the match to the record that was kept. An id no longer on file reads as no employer |
| `amount_cents`, `currency` | bigint, char(3) | What is expected, in the gift's currency |
| `status` | string | `expected`, `submitted`, `received`, or `not_coming` |
| `submitted_on`, `received_on` | date, nullable | |
| `received_gift_id` | foreign key, nullable | The employer's own gift, once it is in the ledger. Set to null if that row is ever removed |
| `closed_reason` | string(200), nullable | Why a match is not coming, on one line |
| `created_by` | foreign key, nullable | Set to null on delete |

### The life of a match

- **Expected.** A match is expected of a posted gift that still stands, from an organization in use that is not the gift's donor, for all that stands of the gift unless an amount is given. One match from an employer is awaited for a gift at a time. Nothing is added to the ledger.
- **Submitted.** The day the request went to the employer is noted. It is not a day that has yet to come.
- **Received.** `RecordMatchReceivedAction` calls the core's `RecordGiftAction` with the employer as the donor, the amount that arrived, and a soft credit of the kind `employer_match` to the person whose gift was matched. The match then points to that gift. Both are saved in one transaction, or neither is. The employer's gift is a gift like any other from then on: it is corrected by a reversal or an adjustment, and receipted to the employer.
- **Not coming.** The match is kept with the reason. A match still awaited is marked this way when its gift is reversed in full, on `GiftReversed`. A gift reversed in part keeps its match for a person to look at.

Awaited matches are never revenue, and are added to no total of the core's. What is awaited is totaled in each currency on its own.

### In the workspace

It declares one ability, `matching_gifts.track`, held by Development and Finance. A gift's page gains a card listing the gift's matches and an action to expect one. Views & Reports gains a card that leads to every match, with what is awaited first. Recording the employer's gift also asks for `Ability::ManageGifts`, as recording any gift does. An AI connection gains one tool, `matching_gifts_list`, which reads the matches for a person who holds the ability.

### Disabled

With `matching_gifts` absent from `DONOROS_ENABLED_EXTENSIONS`, the extension adds no page, card, section, action, or tool, listens for nothing, and its ability is held by nobody. Its table stays.

### On a demo

It implements `ProvidesDemoData`. A public demo starts with four matches, one at each stage, made through the actions above from the sample nonprofit's latest gifts. Nothing is added anywhere else.

## 8. Volunteer Hours

`extensions/volunteer_hours` keeps the time people give beside what they give. It is the example to read first: the smallest extension that is complete, written so that each file shows one thing and says why it is done that way. Its `README.md` lists the files in the order to read them. Matching Gifts and Outbound Webhooks remain the models for an extension that works with the ledger and for one that sends something out.

### Table

`ext_volunteer_hours_shifts` holds one row for each shift.

| Column | Type | Notes |
| --- | --- | --- |
| `constituent_id` | bigint | The person who worked it. No foreign key, for the reason `ext_matching_gifts_matches.employer_id` has none. `ConstituentMerged` moves the shift to the record that was kept |
| `worked_on` | date | Not a day that has yet to come |
| `minutes` | integer | From 1 to 1,440. Whole minutes and never a fraction of an hour, for the reason money is kept in cents |
| `activity` | string(120) | What was done, in a few words |
| `created_by` | foreign key, nullable | Set to null on delete |

### In the workspace

A person's profile gains a card with their hours and an action, **Log volunteer hours**. Views & Reports gains a card that leads to every shift. The core's abilities draw the line it needs: `ViewConstituents` to see hours, and `ManageConstituents` to log or remove them. An AI connection and the assistant gain one tool, `volunteer_hours_list`. It raises no revenue, writes to no core table, and sends nothing out.

### Disabled, and on a demo

With `volunteer_hours` absent from `DONOROS_ENABLED_EXTENSIONS`, it adds nothing and listens for nothing. Its table stays. A public demo starts with a few shifts.

## Deferred

- A catalog of extensions, and installing one from the workspace.
- A settings store for extensions. For now an extension keeps its settings in a table of its own.
- Events for a change of address, household membership, pledge, or interaction.
- Assigning an extension's ability to roles from the workspace. The roles that hold one are the extension's to name.
- Drafting tools, prompts, and resources an extension adds to the MCP server of [RFC 003](003-mcp-byoai.md). An extension's tools read.
- Anything an extension adds to a giving page.
- A public API for reading and writing records from outside the application. [RFC 003](003-mcp-byoai.md) answers it for AI clients only, through the Model Context Protocol.

## Amendments

Changes made to the design after it was implemented. The sections above describe it as amended.

| Date | Change | Reason |
| --- | --- | --- |
| 2026-12-15 | An extension is also found by its directory under `extensions/`, without an entry in the root `composer.json`. `make:extension` writes one. | An organization, or an AI assistant working for it, builds a feature of its own without editing a file DonorOS ships, so an upgrade never conflicts with it. |
| 2026-12-15 | The seams are one list in code, `PublicSeams`, enforced by `donoros:extension:check` and by the suite for every extension. The statement recorder is shared. | The boundary was a convention and one extension's own test. A rule that is checked for every extension is one a new extension cannot miss. |
| 2026-12-15 | Added the read services, the money form parts, and the public page layout to the seams, and said how `App\Actions` may be used. | An extension that worked out giving totals from the models could disagree with the workspace. The actions were required by guardrail 2 and listed nowhere. |
| 2026-12-15 | An extension that throws while starting is reported and set aside, and the core carries on. | One extension's mistake took every page of the workspace down with it. |
| 2026-12-15 | An extension may declare the DonorOS it was built for. This leaves the deferred list. | An extension written against one version's seams should be refused in plain words by a version that does not have them. |
| 2026-12-15 | A widget or a profile section that throws while it is drawn is replaced by a notice, and the rest of the page is drawn. | A page of the core should not fail for what an extension added to it. The first design left the page to fail. |
| 2026-12-15 | Added `ConstituentSelect` to the seams. | Nearly every extension asks which donor a record is about. A picker of an extension's own would load every constituent, or search differently from the workspace. |
| 2026-12-16 | `InstallmentPaid` and `SubscriptionChanged` may carry the month the card on file expires, and `InstallmentFailed` why the charge failed. Each is an optional argument at the end of its notification, and `PaymentGateway` gains no method. | A card that is about to expire is a reason to get in touch before a gift fails, and a second gateway reports an expired card as a failure with a reason of its own. A driver written before the change reports neither and is unaffected. |
| 2026-12-16 | A gateway cannot be registered as `legacy_import`. Settings shows every connected gateway, and the manager names no driver. | Imported records keep their earlier identifiers under that name, in the table that holds a gateway's. An organization that moves to another gateway still receives recurring gifts from the one it left. |
| 2026-12-16 | Authorize.net is the second official extension: a payment gateway driver with one table of its own. | A second driver holds the gateway contract to its word, and an organization that already has an Authorize.net merchant account can take gifts through it. |
| 2026-12-16 | Added import sources to the seams: `ImportSource`, `SourcePage`, `ProvidesHeaderPresets`, `ImportSourceManager::extend()`, `ImportSourceUnavailableException`, `ImportType`, and the keys of the fields an import reads. | An organization moving from another system should not have to export, reshape, and upload every table by hand. A source only reads, so the checks and the actions between it and the records stay the core's. |
| 2026-12-17 | Added `ExactJsonReader` and `ImportSourceChangedException` to the seams. `SourcePage` gains `leftOut`, an optional argument at its end. A gift row may name its currency, as the field `currency`. | The first sources built on the contract read JSON, where an amount is a number, and read pages by their position, where a record deleted during the read moves the rest. A source that leaves records out has to be able to say how many, and a gift in another currency has to be set aside rather than taken for the organization's. |
| 2026-12-17 | Added `DeclaresKind`, `ExtensionKind`, and `ExtensionRegistry::ofKind()` to the seams, for 1.3.0. Settings → Extensions lists payment gateways and migration sources apart from the rest, and Settings → Imports lists a migration source that is installed and turned off. | Listed beside the extensions that take part in the workspace, the two migration sources read as lasting connections to other systems. An organization looking for a way to move its records found nothing under Imports until it had turned a source on. The core could not tell a source from any other extension until it was enabled, and `DonorOSExtension` gains no method within a major version, so the kind is a contract of its own. |
| 2026-12-29 | Added abilities an extension declares, for 1.8.0: `DeclaresAbilities`, `ExtensionAbility`, and `RequiresExtensionAbility`. `ProfileSection` gains `extensionAbility`, an optional argument at its end. The roles that hold one are fixed by the extension. This leaves the deferred list, and assigning one from the workspace stays on it. | The core's ten abilities could not say who may use what an extension adds, so an extension borrowed the nearest one. A grid an admin edits would be the per-user permissions the core set aside, by another name. |
| 2026-12-29 | Added tools an extension offers an AI connection, for 1.8.0: `ContributesToAi` and `ExtensionTool`. They only read, and what one writes is rolled back. | An organization that follows something in an extension could ask an AI app about every record but those. Reading is safe to open, and writing through a connection stays the core's, where each tool was designed with its review. |
| 2026-12-29 | Added the gift's page and Views & Reports to the panel hooks, for 1.8.0: `ContributesToGift`, `GiftSection`, `ContributesToReports`, `ReportCard`, `BelongsToViewsAndReports`, and `RecordLinks`. The giving pages stay closed. | An extension could add to a constituent's profile and to Home, and to nowhere else a day's work happens. What follows a gift belongs on the gift's page, and a list of it beside the other views. |
| 2026-12-29 | Matching Gifts is an official extension, built on those seams. | The seams above were designed against a real feature, and a feature that is not a connector is the model the next one needs. |
| 2026-12-29 | Volunteer Hours is an official extension, and the example to read first, for 1.9.0. | The extensions that existed were built to be used, and each is larger than a first example should be. One that is small, explained, tested, and kept working by the same checks as the rest shows a new author, or an AI assistant writing for one, what good looks like. |
| 2026-12-29 | Added `App\Casts\DateOnly` to the seams, for 1.9.0. | Laravel's own `date` cast stores a time as well, so a period that ends on a day leaves that day out on SQLite. An extension with a date and a total by period needs the core's cast, or a mistake of its own. |
| 2026-12-29 | An extension's tools are also offered by the assistant inside the workspace, on the pages the extension adds to. Nothing changes for the extension. | [RFC 004](004-assistant.md). |
