# Working on DonorPerfect

This directory is a DonorOS extension. These rules apply to every change made here, by a person or by an AI assistant.

## Stay inside this directory

- Change files only under `extensions/donorperfect/`. Do not edit, move, or delete any other file of DonorOS: nothing in `app/`, `config/`, `database/`, `resources/`, `routes/`, or `tests/`, and not `composer.json` or `phpunit.xml`.
- If a change seems to need an edit outside this directory, stop and say what is missing. The answer is a new seam in DonorOS, which its maintainers decide. It is not a workaround here.

## The ledger is not yours to write

- Never insert, update, or delete a row in a table this extension did not create, through a model or through SQL. Never add a column, an index, a constraint, or a trigger to one.
- To change a core record, such as recording a gift, reversing one, or updating a constituent, call the action in `App\Actions` that the workspace calls. It applies every rule and raises the events.
- Core records may be read through the models in `App\Models`. Take a figure that follows a giving rule, such as revenue or a donor's giving, from the services in `App\Services\Giving`, so that it agrees with the workspace.

## Tables

- Name every table `ext_donorperfect_*`, in a migration under `database/migrations`.
- A foreign key to a core table uses `cascadeOnDelete()` or `nullOnDelete()`.
- Write to the extension's own tables only through actions in `src/Actions`. An action checks its rule first, runs in one transaction, and throws `App\Exceptions\InvariantViolationException` with a message that is safe to show.

## What may be used from DonorOS

Only the public seams: the contracts in `App\Contracts`, the events in `App\Events`, the enums in `App\Enums`, the models (to read), the actions (to write), the services in `App\Services\Giving`, `MoneyService`, `OrganizationSettingsService`, `LiteralSearchService`, `PaymentGatewayManager`, `ImportSourceManager`, `ExtensionRegistry`, the page concerns in `App\Filament\Concerns`, the money form parts, `App\Filament\Forms\ConstituentSelect`, and `App\Filament\Pages\Extensions`. `docs/building-extensions.md` has the full list. Anything else under `App\` is internal and may change without notice.

## Code

- Begin every PHP file with `declare(strict_types=1);`. Make classes `final`.
- Money is an integer number of cents beside its ISO 4217 currency code, never a float. Take an amount with `App\Filament\Forms\MoneyInput`. Show one with `MoneyColumn`, `MoneyEntry`, or `MoneyService::format()`.
- Never store, log, or send a card or bank account number. Read a secret from the environment through a config file of the extension's own, never from the database. Begin the name of each environment variable with `EXT_` and the slug in capitals.
- A domain event carries ids and plain values. Load what is needed by id.
- Pages stay thin: they take input, call an action, and show the result. A settings page has a slug under `settings/extensions/donorperfect`, uses `HasSettingsSubNavigation`, and checks an ability with `RequiresAbility`. A page that adds a destination to the sidebar sets its navigation group to `App\Filament\Pages\Extensions::NAVIGATION_GROUP`.
- Every screen works in light and in dark mode. Use the `ink`, `ink-soft`, `ink-muted`, `canvas`, and `hairline` tokens and the `dos-*` utilities, not individual shades.
- Bind, listen, schedule, and add routes in the provider's `registerExtension()` and `bootExtension()`, which run only while the extension is enabled.

## Tests

- Cover every change in behavior with a Pest test in `tests/`.
- Keep `tests/GuardrailsTest.php`. Add each new thing the extension does to its first test, inside `expectWritesOnlyTo()`.
- No test reaches the network.

## Before a change is complete

Run both, and fix every failure:

```sh
php artisan donoros:extension:check donorperfect
vendor/bin/pest extensions/donorperfect/tests
```
