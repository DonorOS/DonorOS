# Building an extension

An extension adds something to DonorOS that not every nonprofit needs: event tickets, a volunteer roster, an export for your accounting system, a link to a service you already use. It lives in a directory of its own, keeps its data in tables of its own, and changes no file that DonorOS ships. An upgrade of DonorOS therefore never conflicts with it.

This guide is for whoever builds one: a developer, a volunteer who writes code, or an AI assistant working for you. [RFC 002](rfcs/002-extensions.md) is the design behind it.

## Start with the example

**Read `extensions/volunteer_hours` before you write anything.** It is a working extension that DonorOS ships, kept as small as a complete one can be. Its [README](../extensions/volunteer_hours/README.md) lists a dozen short files in the order to read them, and each says what it shows and why it is done that way: a table, a record, a write, a section on a profile, a view, a tool for AI, a listener, and the tests. When you are unsure how something should look, do as it does.

Two others go further:

- `extensions/matching_gifts` works with the ledger: it records a gift through the core's action, adds to a gift's page, and has an ability of its own.
- `extensions/webhooks` sends something out: it has a full settings page, work on the queue, and a schedule.

## Quick start

You need a working copy of DonorOS. [CONTRIBUTING.md](../CONTRIBUTING.md) covers the setup.

```sh
php artisan make:extension event_tickets --name="Event Tickets"
```

This writes `extensions/event_tickets`: a small extension that already works, with a settings page, one table, and its tests. The slug, `event_tickets` here, names the directory and begins the name of every table. It is lowercase letters, digits, and underscores, and at most 24 characters.

Turn it on by adding the slug to `DONOROS_ENABLED_EXTENSIONS` in `.env`, create its table, and open Settings, then Extensions:

```sh
php artisan migrate
```

Check your work as you go, and before you call a change complete:

```sh
php artisan donoros:extension:check event_tickets
vendor/bin/pest extensions/event_tickets/tests
```

The first reads the extension's files and reports each rule it finds broken. The second runs its tests with the extension enabled.

## What is in the directory

| Path | What it is |
| --- | --- |
| `composer.json` | The package: its namespace, its service provider, and the DonorOS it was built for |
| `src/<Name>Extension.php` | The slug, name, version, and description that DonorOS lists |
| `src/<Name>ServiceProvider.php` | Where views, routes, listeners, commands, and schedules are added |
| `src/<Name>Plugin.php` | The pages and resources added to the workspace |
| `src/Filament/Pages` | The settings page |
| `src/Actions`, `src/Models` | A sample action and record, to replace with your own |
| `database/migrations` | The extension's tables |
| `resources/views` | Blade views |
| `tests` | Its tests |
| `AGENTS.md` | The rules in short, for whoever works here next |

An extension does nothing until it is enabled. Its provider's `registerExtension()` and `bootExtension()` run only then, so a disabled extension adds no route, listener, command, or schedule. Its migrations load either way, so that turning it on later is a change of configuration and nothing else.

## The rules

These protect the ledger and every organization's financial history. They are not negotiable.

1. **Write to no core table.** Never insert, update, or delete a row in a table your extension did not create, through a model or through SQL. Never add a column, an index, a constraint, or a trigger to one.
2. **Change a core record through its action.** To record a gift, reverse one, or update a constituent, call the action in `App\Actions` that the workspace calls.
3. **Prefix your tables.** Every table is named `ext_<slug>_*`.
4. **Do not bind the core.** A foreign key to a core table cascades or sets null.
5. **Keep money in integer cents**, beside its ISO 4217 currency code. Never a float.
6. **Hold no card or bank account number, and no secret in the database.**
7. **Build on the public seams only.** They are listed at [the end of this guide](#everything-an-extension-may-use). Anything else under `App\` is internal and may change in any release.

## Reading

Read core records through the models in `App\Models`. Their columns are the schema in [RFC 001](rfcs/001-domain-schema.md).

A figure that follows a giving rule comes from a read service, so that your totals agree with the workspace's. Revenue is posted hard credit, reversals net out, and soft credit is recognition that is never added to revenue. The services already know this:

| Service | What it answers |
| --- | --- |
| `App\Services\Giving\GivingSummaryService` | A constituent's or a household's giving: hard credit, soft credit, tax-deductible total, first and last gift |
| `App\Services\Giving\RevenueService` | Revenue for a period, in total, by fund, and by campaign |
| `App\Services\Giving\DonorRetentionService` | Donors kept, gained, and lost between two periods |
| `App\Services\Giving\LybuntService` | Donors who gave in one period and not the next |
| `App\Services\Giving\RecurringGivingService` | Monthly sustainers and what they give |
| `App\Services\Giving\PledgeBalanceService` | What remains of a pledge |
| `App\Services\Organization\OrganizationSettingsService` | The organization's name, currency, and fiscal year |
| `App\Services\Money\MoneyService` | Parsing and formatting an amount in integer cents |
| `App\Services\Search\LiteralSearchService` | A `LIKE` condition that matches text as it was typed |

```php
$year = app(OrganizationSettingsService::class)->fiscalYear();

// Keyed by currency, in integer cents.
$revenue = app(RevenueService::class)->total($year);
```

"This year" in DonorOS means the fiscal year. Take it from `OrganizationSettingsService`, not from the calendar.

## Changing a core record

Call the action the workspace calls. It applies every rule, writes in one transaction, and raises the events other extensions hear.

```php
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Enums\PaymentMethod;

$gift = app(RecordGiftAction::class)->handle(new GiftData(
    donor: $constituent,
    giftDate: '2026-12-15',
    amountCents: 5_000,
    paymentMethod: PaymentMethod::Check,
    designations: [new DesignationData($fund)],
));
```

An action that is refused throws `App\Exceptions\InvariantViolationException`, with a message that is safe to show. A posted gift is never edited or deleted: a correction is a reversal or an adjustment, each through its own action.

The actions are the workspace's own write path, and change as the workspace does. A minor version may add an argument with a default. It does not remove an action without a note in the changelog.

## Reacting to what happens

A core action raises a domain event once its work is committed. Listen in `bootExtension()`:

```php
Event::listen(GiftPosted::class, ThankTicketBuyer::class);
```

| Event | Name | Raised when |
| --- | --- | --- |
| `GiftPosted` | `gift.posted` | A gift enters the ledger, alone or with its batch |
| `GiftReversed` | `gift.reversed` | A refund, a returned payment, or a correction is recorded |
| `GiftAdjusted` | `gift.adjusted` | A posted gift is corrected by a reversal and a replacement |
| `BatchClosed` | `batch.closed` | A batch is closed for posting |
| `BatchPosted` | `batch.posted` | A batch and its gifts are posted |
| `ReceiptIssued` | `receipt.issued` | A receipt or statement is issued |
| `ReceiptVoided` | `receipt.voided` | A receipt is voided |
| `ConstituentCreated` | `constituent.created` | A person or organization is added |
| `ConstituentUpdated` | `constituent.updated` | A constituent's own details are saved |
| `ConstituentMerged` | `constituent.merged` | A duplicate is merged into the record that is kept |
| `RecurringPlanCreated` | `recurring_plan.created` | A recurring plan begins with its first payment |
| `RecurringPlanPaymentFailed` | `recurring_plan.payment_failed` | A payment on a recurring plan fails |
| `RecurringPlanCanceled` | `recurring_plan.canceled` | A recurring plan is canceled |
| `McpInvocationRecorded` | `mcp.invocation_recorded` | An AI connection reads or drafts something |

What to expect of them:

- **Nothing is raised for work that was rolled back.** An event means the change is in the database.
- **Every ledger entry raises exactly one of `GiftPosted` or `GiftReversed`**, however it arrived: by hand, in a batch, from a gateway, or from an import. Those two are a complete feed of the ledger.
- **An event carries ids and plain values**: amounts in cents, a currency, dates, a status. It carries no model, name, or contact detail. Load what you need by id.
- **A listener cannot stop the core.** An exception it throws is reported and goes no further. Do anything slower than a quick write on the queue.
- **An import raises one event for each record.** A listener that sends something out should expect thousands at once.
- **Follow `ConstituentMerged`** if you keep rows by constituent, and move them to the record that is kept.

## Adding to the workspace

The workspace is one Filament panel. An extension builds its screens from Filament's components, which need no build step.

| To add | Do this |
| --- | --- |
| A settings page | Give a page a slug under `settings/extensions/<slug>`, and use `HasSettingsSubNavigation` and `RequiresAbility`. Return its address from `settingsUrl()`. `make:extension` writes one |
| A destination in the sidebar | Register a page or resource in your plugin, and set its navigation group to `App\Filament\Pages\Extensions::NAVIGATION_GROUP`. It is listed under Extensions, below the core's seven destinations |
| A widget on Home | Implement `App\Contracts\Extensions\ContributesToHome` on your extension class and return the widgets' class names. Each decides who sees it with `canView()` |
| A card on a constituent's profile | Implement `App\Contracts\Extensions\ContributesToConstituentProfile` and return a `ProfileSection` for each. The section's Livewire component is mounted with `constituentId` |
| An action on a constituent's profile | Return it from `profileActions()`. Name it `ext_<slug>_<action>`, and say who may use it with `authorize()` |
| A card on a gift's page | Implement `App\Contracts\Extensions\ContributesToGift` and return a `GiftSection` for each. The section's Livewire component is mounted with `giftId`, and is drawn below the gift's own details |
| An action on a gift's page | Return it from `giftActions()`. It joins the page's More menu. Name it `ext_<slug>_<action>`, and say who may use it with `authorize()` |
| A view under Views & Reports | Implement `App\Contracts\Extensions\ContributesToReports` and return a `ReportCard` with the address of your page. Give the page a slug under `reports/` and use `App\Filament\Concerns\BelongsToViewsAndReports`, which keeps it out of the sidebar and leads its breadcrumbs back |

Keep pages thin: a page takes input, calls an action, and shows the result. Wrap the call in `ReportsInvariantViolations::attempt()`, so that a refused rule is shown and the form stays open.

**Who may see it.** Gate what you add with the abilities in `App\Enums\Ability`, or with [an ability of your own](#an-ability-of-your-own), wherever it can be reached: `RequiresAbility` or `RequiresExtensionAbility` on a page, `authorize()` on an action, and a policy for a resource. A section or a card names who sees it with its `ability` and `extensionAbility` arguments, and a person sees it only when they hold each one given. A button that is hidden must also be refused when it is called. An extension does not add roles.

**What an extension cannot add to.** A giving page is where a donor pays, and nothing is added to it. An extension that needs something of the public serves a page of its own. A section added to a gift's page shows what the extension keeps about the gift: the gift itself changes only through the core's actions.

**Linking to a record.** `App\Services\Extensions\RecordLinks` gives the address of a gift's page or a constituent's profile. `gift()` and `constituent()` answer for the person signed in, and return null when their role may not open the record, so that no dead link is drawn.

**How it looks.** Use the workspace's tokens (`ink`, `ink-soft`, `ink-muted`, `canvas`, `panel`, `hairline`) and its `dos-*` utilities, not individual shades, and check each screen in light and in dark mode. Use `tabular-nums` wherever figures are compared.

**Money on a screen.** Take an amount with `App\Filament\Forms\MoneyInput`, which hands your action integer cents. Show one with `App\Filament\Tables\MoneyColumn`, `App\Filament\Infolists\MoneyEntry`, or `MoneyService::format()`.

**Choosing a constituent.** Use `App\Filament\Forms\ConstituentSelect` wherever a form asks which donor a record is about. It searches by name or email as a person types and offers only constituents in use, so it works as well beside a hundred thousand records as beside a hundred. `only()` keeps it to individuals or to organizations, and `excluding()` leaves the named constituents out.

**A page for the public**, such as a registration form, is a plain Blade view in the `x-public.layout` component. Put its routes in the `throttle:public-pages` group, add `throttle:public-forms` to a form, and make it work without JavaScript.

## An ability of your own

When the core's abilities do not draw the line you need, declare one. Implement `App\Contracts\Extensions\DeclaresAbilities` on your extension class:

```php
public const string TRACK = 'event_tickets.sell';

public function abilities(): array
{
    return [
        new ExtensionAbility(self::TRACK, 'Sell tickets', [UserRole::Development, UserRole::Finance]),
    ];
}
```

- The name is your slug, a dot, and lowercase letters, digits, and hyphens. An extension that declares one under any other name is set aside.
- The roles are a fixed list, as the core's are. Admin always holds the ability, and nobody holds it while the extension is off. There are no permissions for single users, and an admin does not edit the list: Settings, under Extensions, shows it.
- Check it as you would one of the core's, by its name: `RequiresExtensionAbility` on a page, `authorize(self::TRACK)` on an action, `$user->can(self::TRACK)` anywhere else, and `extensionAbility:` on a section or a card.

## Adding to an AI connection

An organization that has turned on [AI connections](ai-connections.md) lets an AI app read its records. An extension adds tools of its own by implementing `App\Contracts\Extensions\ContributesToAi` and returning the classes from `aiTools()`. Each extends `App\Mcp\Tools\ExtensionTool`. Where an organization has turned on [the assistant](assistant.md), it is offered the same tools on your extension's own pages and on the pages it adds to, with nothing more for you to do.

```php
#[Name('event_tickets_list')]
#[Description('Tickets sold for each event, the next event first.')]
#[IsReadOnly]
final class ListTicketsTool extends ExtensionTool
{
    public function abilities(): array
    {
        return [Ability::ViewConstituents, EventTicketsExtension::SELL];
    }

    protected function read(Request $request): ResponseFactory
    {
        return Response::structured(['tickets' => /* ... */]);
    }
}
```

- **It reads.** A tool of an extension answers a question and changes nothing. DonorOS runs `read()` inside a transaction that it undoes, so a write made there, by mistake or by design, is not kept. Drafting and posting stay with the core's tools and with people.
- **It is named for the extension**: the slug, an underscore, and lowercase letters, digits, and underscores. A tool under another name, or the name of a core tool, sets the extension aside.
- **It is checked as the core's tools are.** Name the abilities a person needs in `abilities()`, the core's and your own. The organization's switches, the token's scope, and the person's role are checked before the tool is listed and again when it is called, and every call is written to the activity log.
- **It answers as the core's tools do.** At most 50 rows a page. Give an amount with `money()`, which answers `*_cents` and `*_formatted`, a date with `date()`, and totals in each currency with `totals()`. Wrap anything a person typed with `untrusted()`. Never return a card or bank detail, or a secret.
- **What it is sent is not kept.** The log keeps an argument as given only when `keptArguments()` lists it. List the ones that say what was asked, such as a status or a page, and never one that holds a name or contact detail.

The tool is listed on the AI Connections page with the extension's name beside it.

## Your own tables

Create them in migrations under `database/migrations`, each named `ext_<slug>_*`:

```php
Schema::create('ext_event_tickets_orders', function (Blueprint $table) {
    $table->id()->generatedAs();
    $table->foreignId('constituent_id')->constrained('constituents')->cascadeOnDelete();
    $table->integer('amount_cents');
    $table->char('currency', 3);
    $table->timestampsTz();
});
```

Write to them only through actions of your own in `src/Actions`. An action checks its rule first, runs in one transaction, and throws `InvariantViolationException` when the rule is broken.

## Settings and secrets

Read a setting from the environment through a config file of your own, merged in `registerExtension()`:

```php
$this->mergeConfigFrom(__DIR__.'/../config/event-tickets.php', 'event-tickets');
```

Begin the name of each variable with `EXT_` and the slug in capitals, as in `EXT_EVENT_TICKETS_API_KEY`. A name of that form cannot be taken for a setting of DonorOS, or collide with another extension's:

```php
// extensions/event_tickets/config/event-tickets.php
return [
    'api_key' => env('EXT_EVENT_TICKETS_API_KEY'),
];
```

With Docker Compose, put the variables in a file named `.env.extensions` beside `.env`. The stack passes it to every container when it is there, so no file that DonorOS ships is changed. Never store a key or a password in the database, and never log one.

## Payment gateways

A gateway is an extension that implements `App\Contracts\Payments\PaymentGateway` and registers itself by name:

```php
app(PaymentGatewayManager::class)->extend('my_gateway', fn (): PaymentGateway => new MyGateway(/* ... */));
```

The name holds up to 32 lowercase letters, digits, and underscores. It is stored with every gift and ends the gateway's webhook address, `/webhooks/my_gateway`, so choose it once. `legacy_import` is taken.

Have the extension's class say what it is, so that Settings → Extensions lists it with the other payment gateways:

```php
final class MyGatewayExtension implements DeclaresKind, DonorOSExtension
{
    public function kind(): ExtensionKind
    {
        return ExtensionKind::PaymentGateway;
    }

    // slug(), name(), and the rest of DonorOSExtension
}
```

`DeclaresKind` is in `App\Contracts\Extensions`, and `ExtensionKind` in `App\Enums`.

`extensions/authorize_net` is a driver to read beside this section. It opens a payment page its provider hosts, verifies a webhook by its signature, reads each payment back from the provider before it reports one, and keeps a table of its own for what the provider does not carry with a payment.

The driver holds everything specific to its provider, and turns the provider's events into the notifications in `App\Contracts\Payments\Data`. It never stores a card or bank account number, and never records a gift itself: the core does that when the driver reports a payment. A webhook whose signature fails throws `App\Exceptions\InvalidWebhookException`, and a gateway that cannot be reached throws `App\Exceptions\GatewayUnavailableException`.

Two things a driver may report, and may leave out:

- **The month a card expires.** `InstallmentPaid` and `SubscriptionChanged` take `paymentMethodExpiresOn`, any day of that month, for a recurring gift paid by card. The core keeps the last day of the month, and lists the gift under Expiring Cards when that day is within 60 days. Leave it null when your gateway does not show the month: the plan keeps what it has. Never work it out from anything but the gateway's answer.
- **Why a charge failed.** `InstallmentFailed` takes `reason`: a few words of your own for the gateway's code, such as "Insufficient funds". Staff read it beside the gift. Map the codes you know to phrases you wrote, and give one general phrase for the rest. Never pass the gateway's own message, which can name the card, or any part of its payload. The core keeps one line of at most 120 characters, and keeps none that holds eight or more digits.

If either means another request to the gateway, let that request fail quietly: a gift is recorded whether or not the month could be read.

### The conformance suite

Every gateway passes one suite, `Tests\Fixtures\Payments\GatewayConformance`. It holds a driver to what the core relies on and cannot check for itself:

- A webhook is verified before its body is read, and one that was not signed, or was changed after it was signed, is refused and leaves no record.
- An amount is an integer number of cents, including the amounts a float gets wrong.
- An event that is delivered twice is recorded once, under the gateway's name and the hash of its body.
- A gateway that cannot be asked answers a connection test without throwing, and refuses a checkout with `GatewayUnavailableException`, in words that are safe to show.
- Its settings are named and never valued, and Settings shows no secret.

Give the suite a harness: a class that extends `Tests\Fixtures\Payments\GatewayHarness`, connects your driver as an operator would, and builds the events your provider sends.

```php
GatewayConformance::describe('My Gateway', fn (): GatewayHarness => new MyGatewayHarness);
```

A harness reaches no network. It prepares a stand-in for the provider, as `Tests\Fixtures\Payments\NorthwindHarness` does for the gateway DonorOS's own tests register from outside the core.

The suite covers the driver. What the core then does with each notification, such as creating a plan from a first charge or reversing only what still stands, is tested once in `tests/Feature/Actions/Payments/NotificationHandlingTest.php` and holds for every gateway. Test what is particular to your provider in your own tests: which of its events become which notification.

The suite and its harness are test fixtures and not a public seam. A release may add a test to them, and a test that is added states something the core already relied on.

## Import sources

A source is another system that DonorOS reads records from: the funds, campaigns, constituents, gifts, and notes an organization brings with it. It is an extension that implements `App\Contracts\Imports\ImportSource` and registers itself by key:

```php
app(ImportSourceManager::class)->extend('my_system', fn (): ImportSource => new MySystemSource(/* ... */));
```

The key holds up to 32 lowercase letters, digits, and underscores. The identifiers of the system's records are kept under `legacy_import:my_system`, so choose it once. `csv` is taken.

**A source only reads.** It hands records over a page at a time and writes nothing. DonorOS stages the rows, checks them without touching a record, shows a person what they would do, and imports them through the actions the workspace uses. A source needs no table, no action, and no model, and it cannot reach the ledger.

| Method | What it answers |
| --- | --- |
| `key()`, `label()` | The key it is registered under, and the name a person knows the system by |
| `recordTypes()` | The kinds of record it holds, as `App\Enums\ImportType` cases |
| `fields($type)` | The fields its rows carry for a kind of record, by key |
| `isConnected()` | Whether its settings are present. It asks nothing of the other system |
| `testConnection()` | Whether its credentials work, in words a person can act on. It never throws |
| `connectionSettings()` | The environment variables that connect it, by name |
| `page($type, $cursor)` | The next records of one kind, as a `SourcePage` |

- **A page.** A `SourcePage` holds the rows, the cursor to ask for the next page with, how many records there are in all when the system says, and how many it read and left out. A null cursor asks for the first page, and a page with no cursor of its own is the last. The cursor is an array of plain values that you make and only you read. It is stored with the run, so keep no secret in it. Answer within 30 seconds: a page of a few hundred records is enough.
- **Rows.** A row is an array of text by the key of the field each value belongs to. [Migrating to DonorOS](migrating.md#the-fields) lists the keys for each kind of record. An amount is text such as `1250.00`, never a float, and a date is written `2024-03-15`. A whole number is taken as its digits, and a value the system does not have is left out. A value of any other kind stops the run, and so does a field an import does not read.
- **Numbers in JSON.** PHP's own decoder turns a JSON number into a float. Read a system's JSON answers with `App\Services\Json\ExactJsonReader`, which gives every number as the exact text it was written as, so that `1250.10` stays `1250.10` and `1.5E3` is `1500`.
- **What you leave out.** A record the system holds and you do not hand over, such as a kind DonorOS does not keep, is counted in the page's `leftOut`, by a few words that say what it is: `['private notes' => 3]`. The run's page and the migration's show the counts, and say that your guide explains them. Never hand over the text of such a record.
- **Order.** A record that names another comes after it: a campaign after the campaign it is part of, and a refund after its gift. Records keep the order you give them in.
- **Gifts.** A gift that went to several funds is a row for each, all with the gift's identifier. A refund is a row with a negative amount, an identifier of its own, and the identifier of the gift it refunds.
- **Identifiers.** Give each record the identifier it has in the other system. A row whose identifier is on file is never imported twice, so reading a source again is safe.
- **When the system cannot be read.** Throw `App\Exceptions\ImportSourceUnavailableException` with a message that is safe to show, and the seconds to wait when the system gave them. The run stays where it stands. DonorOS asks again on its own when the wait is 15 minutes or less, up to five times in a row, and otherwise a person carries on from the run's page. Any other exception stops the run with a general message and is reported.
- **When its records change as you read.** A system read by position, skipping so many records and taking the next, moves its records along when one is deleted, and one can be missed. When you can tell, such as when you read fewer records than the system said it holds, throw `App\Exceptions\ImportSourceChangedException` with a message that is safe to show. DonorOS lets go of what was read for the run, and a person carries on to read it again from the start. Nothing was imported, because a run is checked only once it has been read to the end.
- **Settings.** Read credentials from the environment through a configuration file of your own, as any extension does, and name the variables in `connectionSettings()`.
- **A file of its own.** A source that also implements `App\Contracts\Imports\ProvidesHeaderPresets` names the columns of the files its system exports. A file exported by hand, and uploaded as coming from that system, then has its columns matched to fields without a person choosing each.
- **Its kind.** Have the extension's class implement `App\Contracts\Extensions\DeclaresKind` and return `App\Enums\ExtensionKind::MigrationSource` from `kind()`, as a payment gateway's does with its own kind. Settings → Extensions then lists it with the other migration sources, under a heading that says a source reads another system so that its records can be brought over, and keeps nothing in step. Settings → Imports lists it even while it is turned off, with how to turn it on, because a source is registered only while its extension is enabled. Write its `description()` for someone deciding whether to turn it on: what it brings over, from where, and that it changes nothing there.
- **On a public demo** no source is offered.

Fake the other system in your tests with `Http::fake()`. DonorOS's own test case refuses any request that was not faked, so a test that would reach the network fails. `Tests\Fixtures\FakeImportSource` is the source DonorOS's tests register from outside the core.

The contract is settled as of DonorOS 1.2.0. Like every seam, it is not renamed or removed within a major version.

## On a public demo

A public demo is open to strangers, so nothing typed there may reach another server. An extension that sends anything out asks `App\Contracts\Extensions\PublicDemo` first, and on a demo records what it would have sent without sending it. One with sample records of its own implements `App\Contracts\Extensions\ProvidesDemoData`.

## Testing

Tests live in `extensions/<slug>/tests` and are written with Pest. They run with DonorOS's own suite, on SQLite and on PostgreSQL 16, with the extension enabled. No file outside the directory is changed to make that so.

- **Keep `tests/GuardrailsTest.php`.** Its first test records every statement the extension runs and fails on a write to a table without its prefix. Add each new thing the extension does inside `expectWritesOnlyTo()`.
- **Test the disabled state** with `Tests\Fixtures\Extensions\BootsWithExtensionsDisabled`, as `tests/DisabledTest.php` does.
- **Reach no network.** Fake every outbound request with `Http::fake()`.
- **Check classes by reflection, not with `arch()`.** Pest's architecture tests find classes through Composer's class map. An extension found by its directory is not in it, so an `arch()` test of its namespace passes without checking anything. Read the files under `src/` and test each class with `ReflectionClass`, as the official migration sources do in their `GuardrailsTest.php`. For the same reason, a dataset cannot name one of the extension's classes or constants, and Pest reports `DatasetMissing`: wrap the value in a closure, which Pest calls when the test runs.
- **Cover every change in behavior**, and each role that may and may not use what you add.

A factory user is an admin. Use the `role()`, `finance()`, and `viewer()` states for anyone else.

## The check

```sh
php artisan donoros:extension:check <slug>
```

It reads the files and runs none of them. It reports:

- a class from DonorOS that is not a public seam, in PHP or in a Blade view
- a table that is created, altered, or dropped without the extension's prefix
- a foreign key that would stop the core from removing a row
- a statement that writes to a core table
- a PHP file without `declare(strict_types=1)`
- a package file that cannot be loaded, or an extension the application could not start
- a missing test, or no test that uses `expectWritesOnlyTo()`

Without a slug it checks every extension. `--json` prints the findings for a tool to read. DonorOS's own suite runs the same check over every directory under `extensions/`, so an official extension and yours are held to one standard.

## Installing it

An extension is found in one of two ways, and behaves the same either way.

- **By its directory.** A directory under `extensions/` is found when DonorOS starts. This is the way for an extension you write for yourself.
- **By Composer.** An extension that needs a library of its own is installed with Composer, which installs what it requires.

With Docker Compose, an extension is part of the image, and a container does not see a file that changed on the server afterward. Build the image again when you add an extension and after every change to one:

```sh
docker compose up -d --build
```

Say which DonorOS it was built for in its `composer.json`. It then runs on that version and every later one of the same major version, which is as far as the seams are promised to hold:

```json
"extra": { "donoros": { "requires": "1.2" } }
```

An extension that throws while it starts, or while the workspace asks it for a page, a widget, a section, or an action, is reported and set aside, and the rest of DonorOS carries on. Settings, under Extensions, names it with the reason.

A widget on Home or a section on a profile that throws while it is drawn is reported too, and the extension stays on. A short notice stands in that part's place, and the rest of the page is drawn. The notice gives the reason only where `APP_DEBUG` is on, so read the application's log. An action that throws inside a widget or a section fails as it would anywhere, and so does a page of your own.

## What the guardrails are

Three things hold an extension to the rules: the check, its tests, and on PostgreSQL the ledger's own triggers and constraints, which refuse a change to a posted gift whoever attempts it.

None of these is a sandbox. An extension is code that an organization has chosen to run, with DonorOS's own access to its data. The guardrails make the right way the easy one and make a mistake visible. They do not make an extension from a stranger safe to install. Read one before you turn it on.

## Working with an AI assistant

`make:extension` writes an `AGENTS.md` into the extension's directory. It tells an assistant to stay inside that directory, states the rules above in short, and names the two commands to run before a change is complete. Start the assistant in the extension's directory, or point it at that file, and ask for the feature in your own words.

If the assistant says a change needs an edit outside the directory, it has found a missing seam. Open an issue so that the seam can be added for everyone. Do not edit the core to get past it: the next upgrade would undo the edit or conflict with it.

## Everything an extension may use

These are the public seams. A seam is not renamed or removed within a major version of DonorOS. The same list is kept in code, and the check enforces it.

| From DonorOS | What it is for |
| --- | --- |
| `App\Contracts` | The contracts an extension implements: `DonorOSExtension`, `DeclaresKind`, `DeclaresAbilities`, the panel hooks, `ContributesToAi`, the payment gateway and its data, the import source and its data, the demo contracts, and `DomainEvent` |
| `App\Events` | The domain events |
| `App\Services\Giving` | The read services for giving, and the values they return |
| `App\Models` | The core's records, to read |
| `App\Actions` | The core's actions and their data, to change a core record |
| `App\Enums` | The core's fixed sets of values |
| `App\Enums\Ability` | What a role may do |
| `App\Enums\DomainEventType` | The events by name |
| `App\Enums\ExtensionKind` | What an extension is, when it is a payment gateway or a migration source |
| `App\Enums\ImportType` | The kinds of record an import brings in |
| `App\Exceptions\InvariantViolationException` | A rule that was broken, with a message safe to show |
| `App\Exceptions\InvalidWebhookException` | A gateway's webhook that failed its signature |
| `App\Exceptions\GatewayUnavailableException` | A gateway that could not be asked |
| `App\Exceptions\ImportSourceUnavailableException` | An import source that could not be read just now |
| `App\Exceptions\ImportSourceChangedException` | An import source whose records changed while it read them |
| `App\Providers\ExtensionServiceProvider` | The provider an extension extends |
| `App\Services\Extensions\ExtensionRegistry` | What is installed, of what kind, and what is enabled |
| `App\Services\Payments\PaymentGatewayManager` | Where a gateway driver is registered |
| `App\Services\Imports\ImportSourceManager` | Where an import source is registered |
| `App\Services\Organization\OrganizationSettingsService` | The organization's name, currency, and fiscal year |
| `App\Services\Json\ExactJsonReader` | Reading JSON with every number as exact text, never a float |
| `App\Services\Money\MoneyService` | Parsing and formatting money |
| `App\Services\Search\LiteralSearchService` | Searching for text as it was typed |
| `App\Casts\DateOnly` | A model's cast for a day with no time, which compares the same on SQLite and PostgreSQL |
| `App\Filament\Concerns\RequiresAbility` | Opens a page only to those with an ability |
| `App\Filament\Concerns\ReportsInvariantViolations` | Shows a refused rule and keeps the form open |
| `App\Filament\Concerns\HasSettingsSubNavigation` | Keeps the Settings tabs above a settings page |
| `App\Filament\Concerns\RequiresExtensionAbility` | Opens a page only to those with an ability the extension declares |
| `App\Filament\Concerns\BelongsToViewsAndReports` | Keeps a view an extension adds out of the sidebar, beneath Views & Reports |
| `App\Mcp\Tools\ExtensionTool` | The tool an extension adds to an AI connection, which only reads |
| `App\Services\Extensions\RecordLinks` | The address of a gift's page or a constituent's profile |
| `App\Filament\Pages\Extensions` | The address of Settings → Extensions, its breadcrumbs, and the sidebar group |
| `App\Filament\Forms\MoneyInput` | Takes an amount as integer cents |
| `App\Filament\Forms\ConstituentSelect` | Picks a constituent, searching by name or email as a person types |
| `App\Filament\Tables\MoneyColumn` | Shows an amount in a table |
| `App\Filament\Infolists\MoneyEntry` | Shows an amount in a record's details |

A change to a seam starts with an amendment to RFC 002. If you need something that is not here, open an issue and say what you are building.
