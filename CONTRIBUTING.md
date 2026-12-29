# Contributing to DonorOS

Thank you for helping. DonorOS holds donor records and financial history for organizations that depend on them, so changes are held to a high standard, and the same standard whoever writes them. This guide covers how to set up, what every change must pass, the rules that protect financial records, and how to build an extension.

[CLAUDE.md](CLAUDE.md) holds the project's full conventions, for people and for coding agents alike. Read it before a first change.

## Before you start

- **A bug fix or a small improvement** needs no discussion. Open a pull request.
- **A new feature** is worth an issue first, so that we can agree it belongs in the core. The core holds what nearly every nonprofit needs. Work that only some need belongs in an extension.
- **A change to the core schema** starts from an approved design. [RFC 001](docs/rfcs/001-domain-schema.md) is the schema's design. Propose an amendment to it before writing a migration.
- **A security problem** is reported privately. See [SECURITY.md](SECURITY.md).

## Local setup

You need PHP 8.4 or newer with the `intl` and `pdo_sqlite` extensions, Composer, and Node.js 22 or newer.

```sh
git clone https://github.com/DonorOS/DonorOS.git donoros
cd donoros
composer run setup
composer run dev
```

`composer run setup` installs dependencies, creates `.env` for development with an application key, migrates a local SQLite database, and builds the front-end assets. `composer run dev` starts the web server, the queue worker, the log viewer, and Vite. Open <http://localhost:8000>, where a new installation begins with a short setup. `php artisan donoros:setup-code` shows the code it asks for.

To work with sample data instead, load a small fictional nonprofit with three years of giving before you open it:

```sh
php artisan db:seed --class=DemoNonprofitSeeder
```

The seeder creates an account for each role and prints how to sign in.

## The checks every change passes

Run all three before you open a pull request, and fix every failure:

```sh
vendor/bin/pint --test
vendor/bin/phpstan analyse
vendor/bin/pest
```

`composer check` runs them together. `vendor/bin/pint` applies formatting fixes.

- **Pint** formats the code.
- **Larastan** analyses it at PHPStan level 8. There is no baseline and there are no ignored errors. Fix what it finds.
- **Pest** runs the tests, on SQLite by default. Cover every change in behavior with a test.

Do not silence a check to make it pass. A baseline, an ignored error, or a skipped test needs a maintainer's agreement.

### PostgreSQL

Production runs on PostgreSQL 16, which enforces the financial rules again with check constraints and ledger triggers. A change to a migration, a query, or the ledger must also pass there, where no test may be skipped:

```sh
docker run -d --name donoros-test-pg -p 127.0.0.1:54329:5432 \
    -e POSTGRES_DB=donoros_test -e POSTGRES_USER=donoros -e POSTGRES_PASSWORD=donoros \
    -e POSTGRES_INITDB_ARGS='--set autovacuum=off --set fsync=off --set synchronous_commit=off' \
    postgres:16

DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=54329 DB_DATABASE=donoros_test \
    DB_USERNAME=donoros DB_PASSWORD=donoros vendor/bin/pest --fail-on-skipped

docker rm -f donoros-test-pg
```

CI runs all of this on every push and pull request, on PHP 8.4. It also builds the Docker image, starts the Compose stack, and makes and restores a backup.

## Rules that protect financial records

These are not style. A change that breaks one will not be merged.

- **Money is integer cents** with an ISO 4217 currency code. Never a float, in PHP or in the database. Take an amount from a form with `MoneyInput`, and parse and format it with `MoneyService`.
- **The ledger is immutable.** A posted gift is never edited or deleted. A correction is a new entry, through `ReverseGiftAction` or `AdjustGiftAction`.
- **Records are written through actions.** Constituents, gifts, batches, receipts, and the rest are changed only by the classes in `App\Actions`. Each runs in one transaction and throws `InvariantViolationException` when a rule is broken. Pages and components take input, call an action, and present the result.
- **A gift's designations total its amount exactly.**
- **Hard credit is revenue. Soft credit is recognition.** Soft credit is never added to revenue or to a tax-deductible total.
- **A receipt is kept as it was issued.** It is rendered once, from its own snapshot, and corrected only by voiding or reissuing.
- **No card or bank account number** is stored, logged, or sent, anywhere. Payment is taken on the gateway's hosted pages, and DonorOS keeps only the identifiers the gateway issues.
- **Records are archived, not deleted.** A record leaves use by setting `archived_at` through `ArchiveRecordAction`. Reports and totals keep it.
- **Both databases enforce the rules.** The actions enforce every rule everywhere. PostgreSQL enforces the financial rules a second time. Tests of its constraints and triggers live in `tests/Feature/Database/Postgres`.

## Building an extension

Anything that is not for nearly every nonprofit is an extension: a package in a directory of its own, beside the core. [Building an extension](docs/building-extensions.md) is the guide, [RFC 002](docs/rfcs/002-extensions.md) is the design, and [`extensions/volunteer_hours`](extensions/volunteer_hours/README.md) is the example to read first.

Start one with `php artisan make:extension <slug>`, which writes a working extension and its tests into `extensions/<slug>`. Check it with `php artisan donoros:extension:check <slug>`.

An extension:

- implements `App\Contracts\Extensions\DonorOSExtension`, and has a provider that extends `App\Providers\ExtensionServiceProvider`
- does nothing until its slug is listed in `DONOROS_ENABLED_EXTENSIONS`
- keeps its data in tables named `ext_<slug>_*`, and never writes to or alters a core table
- changes a core record only by calling the action in `App\Actions` that the workspace calls
- builds on the public seams and nothing else. The guide lists them, and the check enforces the list
- tests both that it works when enabled and that it does nothing when it is not

An extension keeps its tests in `extensions/<slug>/tests`. They run with the suite on both databases, with the extension enabled. Keep the test that records every statement the extension runs and fails on a write outside its own tables.

An official extension is required in the root `composer.json` or found by its directory, and is held to the same check as any other. An extension written for one organization stays out of this repository: it is found by its directory, and needs no change here.

A change to a seam itself starts with an amendment to RFC 002. A seam is not renamed or removed within a major version.

## Pull requests

- Branch from `main`, and keep a pull request to one subject.
- Write commit messages that say what changed and why, in the imperative, with a prefix such as `feat:`, `fix:`, `docs:`, or `build:`.
- Say in the pull request what you changed, how you tested it, and anything a reviewer should look at closely.
- Update the documentation the change touches: `README.md`, `docs/self-hosting.md`, `CLAUDE.md`, or an RFC. Add a line to `CHANGELOG.md` for anything a person running DonorOS would notice.
- Write interface text and documentation plainly. The product is branded DonorOS only.

Code written with the help of an AI tool is welcome, and is reviewed as any other code is. You are responsible for what you submit.

## License

DonorOS is released under the [MIT License](LICENSE). By contributing, you agree that your contribution is released under it. Copyright notices name `DonorOS Contributors`.
