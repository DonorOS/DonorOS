<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/brand/donoros-logo-dark-bg.svg">
    <img src="public/brand/donoros-logo.svg" alt="DonorOS" width="240">
  </picture>
</h1>

DonorOS is an open-source CRM for nonprofits. It gives small and mid-sized organizations, and the agencies that support them, a fast and focused place to manage the people who give and the gifts they make. It is MIT-licensed and can be self-hosted.

**Status:** early development. The workspace covers constituents and households, gift entry and the gift ledger, batch entry of checks, tax receipts and annual giving statements, online gifts through Stripe and public giving pages, campaigns and funds, pinned views with CSV export, CSV import of constituents and past gifts, four staff roles, and guided first-run setup. DonorOS has not yet had a stable release, and is not ready for production use.

## Principles

- **Built for nonprofits.** Individuals, households, gifts, and soft credits are first-class concepts.
- **Calm interface.** A quiet navigation rail, a white workspace, hairline borders, and tabular figures for financial data.
- **Self-hostable.** One Docker image runs on a single small server with PostgreSQL as its only dependency, and scales to managed cloud infrastructure through environment variables.
- **Careful with money and data.** Amounts are stored as integer cents with a currency code. Card and bank details never reach DonorOS; payment capture is delegated to the payment gateway.
- **Open about AI.** AI assists development and will power optional features that use an organization's own API key. All code meets the same standard, however it was written.

## Stack

- PHP 8.4 and Laravel 13
- Filament 5 (Livewire 4, Tailwind CSS 4)
- PostgreSQL 16 or newer in production; SQLite for local development and tests
- Pest, Larastan (PHPStan level 8), and Laravel Pint

## Local development

You need PHP 8.4 or newer with the `intl` and `pdo_sqlite` extensions, Composer, and Node.js 22 or newer.

```sh
git clone https://github.com/donoros/donoros.git
cd donoros
composer run setup
composer run dev
```

`composer run setup` installs dependencies, creates `.env` with an application key, migrates a local SQLite database, and builds the front-end assets. `composer run dev` starts the web server, queue worker, log viewer, and Vite. Open <http://localhost:8000>. A new installation opens on a short setup, where you create the first admin account and describe your organization.

To explore DonorOS with sample data instead, load a small fictional nonprofit with three years of giving before you open it:

```sh
php artisan db:seed --class=DemoNonprofitSeeder
```

The seeder creates an account for each role and prints how to sign in: `admin@example.org`, `development@example.org`, `finance@example.org`, and `viewer@example.org`. On a development machine the password is `password`.

## Docker quickstart

The Compose stack runs the application, a queue worker, and PostgreSQL 16. Sessions, cache, and queues use the database, so nothing else is required.

```sh
cp .env.example .env
```

Edit `.env` and set two values:

- `APP_KEY`: `base64:` followed by the output of `openssl rand -base64 32`
- `DB_PASSWORD`: a strong password, such as the output of `openssl rand -hex 24`

Then start the stack:

```sh
docker compose up -d --build
```

Open <http://localhost:8000> and follow the setup: your admin account, your organization, and your default fund. No command line is needed after this. On each start, the application container applies pending migrations and caches configuration, routes, and views. The image runs as an unprivileged user and reports its health at `/up`.

To serve DonorOS behind a reverse proxy or load balancer that terminates TLS, set `APP_URL` to the public address and `TRUSTED_PROXIES` to the proxy's addresses or CIDR ranges, separated by commas. `*` trusts whichever host connects, which is safe only when the application cannot be reached except through the proxy. Until `TRUSTED_PROXIES` is set, forwarded headers are ignored.

## Roles and access

Each person has one of four roles. An admin invites the others from Settings, under Team & Access, and each chooses a password from the link they are sent.

| Role | Access |
| --- | --- |
| Admin | Everything, including settings, the payment gateway, imports, extensions, and the team |
| Development | Constituents, gifts, batches, receipts, campaigns, funds, giving pages, and reports |
| Finance | Gifts, batches, receipts, and reports. Constituents, campaigns, and funds can be read and not changed |
| Viewer | The Home page, campaigns and funds, and reports with their exports. Nothing can be changed |

A user who has forgotten their password asks for a link from the sign-in page, which needs the mailer described below. DonorOS always keeps one admin who can sign in. If no admin can, create one from the server with `php artisan donoros:admin`, or `docker compose exec app php artisan donoros:admin` under Compose.

## Importing data

Settings, under Imports, brings in a CSV file of constituents or of past gifts. Import constituents first, so that each gift can find its donor by an ID from your previous records or by email address.

1. Upload the file. DonorOS suggests a field for each column from its header and shows sample values. Change any suggestion, or ignore a column.
2. DonorOS checks every row without changing a record, and shows how many are new, how many are already on file, and which rows have a problem and why.
3. Choose what to do with rows already on file, and start the import. Rows with a problem are left out, and can be downloaded as a CSV file with the reason beside each row, to correct and upload again.

Gifts can be marked as already acknowledged, so that past giving does not ask for receipts. Each import and what it did stays in the history.

## Email and payments

Receipts and statements are sent with the mailer set in `.env`. The default, `log`, writes each message to the log instead of sending it. Set the `MAIL_*` values to send. Bulk receipts are issued by the queue worker, which `composer run dev` and the Compose stack both run.

To record online gifts, set `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET` in `.env`, and add `/webhooks/stripe` at your public address as a webhook endpoint in Stripe. Settings shows the endpoint, the events to send, whether the connection works, and what each event came to. One-time gifts, recurring gifts, failed payments, and refunds are recorded as they are reported. DonorOS runs without Stripe until these are set.

Giving pages take gifts from the public at `/give` and `/give/{address}`. Create them under Campaigns & Funds, where each page has a link and a button to copy to your website. A donor chooses an amount, gives once or monthly, and pays on Stripe's hosted checkout, so no card or bank detail reaches DonorOS. If donors may add the processing fee to their gift, set `STRIPE_FEE_BASIS_POINTS` and `STRIPE_FEE_FIXED_CENTS` to your Stripe rate.

## Extensions

The core covers what nearly every nonprofit needs. Work that only some need is added as an extension: a Composer package that keeps its data in tables of its own and builds on a small set of public seams. [RFC 002](docs/rfcs/002-extensions.md) describes the model and the rules that protect the ledger.

An extension is installed with DonorOS and does nothing until its slug is listed in `DONOROS_ENABLED_EXTENSIONS`, separated from the others by commas. Settings, under Extensions, shows what is installed and what is turned on. The Docker image carries every official extension, so turning one on is a change to `.env` and a restart.

An extension builds on:

- **Domain events**, raised once the core's work is committed. Each carries ids and plain values, and no names or contact details.
- **The workspace**: pages under Settings, widgets on Home, and sections and actions on a constituent's profile, each open only to the roles it names.
- **Payment gateways**: a driver registered by name and chosen with `DONOROS_PAYMENT_GATEWAY`.

| Event | Raised when |
| --- | --- |
| `gift.posted` | A gift enters the ledger, alone or with its batch |
| `gift.reversed` | A refund, a returned payment, or a correction is recorded |
| `gift.adjusted` | A posted gift is corrected by a reversal and a replacement |
| `batch.closed` | A batch is closed for posting |
| `batch.posted` | A batch and its gifts are posted |
| `receipt.issued` | A receipt or statement is issued |
| `receipt.voided` | A receipt is voided |
| `constituent.created` | A person or organization is added |
| `constituent.updated` | A constituent's own details are saved |
| `constituent.merged` | A duplicate is merged into the record that is kept |
| `recurring_plan.created` | A recurring plan begins with its first payment |
| `recurring_plan.payment_failed` | A payment on a recurring plan fails |
| `recurring_plan.canceled` | A recurring plan is canceled |

### Outbound Webhooks

The first official extension sends a signed HTTP request to an address you choose when one of these events is raised, so that automation tools, chat, email services, and anything else that accepts a webhook can follow what happens in DonorOS. Turn it on with `DONOROS_ENABLED_EXTENSIONS=webhooks`. An admin then adds an endpoint under Settings, Extensions, Outbound Webhooks: its address, the events it receives, and whether an event names the constituent.

Each request carries the event's name in `X-DonorOS-Event`, an identifier in `X-DonorOS-Delivery`, the time in `X-DonorOS-Timestamp`, and a signature in `X-DonorOS-Signature`. The signature is `v1=` followed by the HMAC-SHA256 of the timestamp, a full stop, and the body, under the endpoint's secret. The secret is shown once, when the endpoint is added or the secret is rotated. A receiver computes the same value, compares the two in constant time, and refuses a timestamp more than a few minutes old.

A request that is not answered with a status from 200 to 299 within ten seconds is tried again, six times in all over about nine hours. The delivery log shows the status, the time taken, and the attempts for each request, and a failed one can be sent again by hand. Deliveries are made by the queue worker.

Requests go only to public addresses, and in production only over HTTPS. To reach a receiver on your own network, set `DONOROS_WEBHOOKS_ALLOW_PRIVATE_NETWORK=true`, and `DONOROS_WEBHOOKS_REQUIRE_HTTPS=false` if it does not serve HTTPS.

## Quality checks

Every change must pass formatting, static analysis, and tests:

```sh
vendor/bin/pint --test
vendor/bin/phpstan analyse
vendor/bin/pest
```

`composer check` runs all three. The same checks run in CI on every push and pull request, where the tests run on both SQLite and PostgreSQL 16.

## How DonorOS is built

DonorOS is architected by people and built with the help of AI coding agents. Maintainers decide the data model, security boundaries, and product direction. Agents help write and review code under the guidelines in [CLAUDE.md](CLAUDE.md), which apply equally to human contributors. Every change passes the same checks before it is merged.

[Laravel Boost](https://laravel.com/docs/boost) is included for development. Run `php artisan boost:install` to give your editor or agent framework-aware guidelines and tools.

## Security

See [SECURITY.md](SECURITY.md) for the threat model, payment data policy, and how to report a vulnerability.

## License

DonorOS is released under the [MIT License](LICENSE).

## Trademark

The MIT License applies to the code, not to the DonorOS name or branding. Forks distributed as separate products, and hosted services run by third parties, must use their own name and branding.

---

Created and sponsored by 143 Labs LLC.
