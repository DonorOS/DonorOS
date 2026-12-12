<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/brand/donoros-logo-dark-bg.svg">
    <img src="public/brand/donoros-logo.svg" alt="DonorOS" width="240">
  </picture>
</h1>

DonorOS is an open-source CRM for nonprofits. It gives small and mid-sized organizations, and the agencies that support them, a fast and focused place to manage the people who give and the gifts they make. It is MIT-licensed and can be self-hosted.

**Status:** early development. The workspace covers constituents and households, gift entry and the gift ledger, batch entry of checks, tax receipts and annual giving statements, online gifts through Stripe, campaigns and funds, and pinned views with CSV export. Data import, roles and permissions, and guided setup are not yet built, and DonorOS is not ready for production use.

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
php artisan make:filament-user
composer run dev
```

`composer run setup` installs dependencies, creates `.env` with an application key, migrates a local SQLite database, and builds the front-end assets. `composer run dev` starts the web server, queue worker, log viewer, and Vite. Open <http://localhost:8000> and sign in with the user you created.

To explore DonorOS with sample data, load a small fictional nonprofit with three years of giving:

```sh
php artisan db:seed --class=DemoNonprofitSeeder
```

## Docker quickstart

The Compose stack runs the application, a queue worker, and PostgreSQL 16. Sessions, cache, and queues use the database, so nothing else is required.

```sh
cp .env.example .env
```

Edit `.env` and set two values:

- `APP_KEY`: `base64:` followed by the output of `openssl rand -base64 32`
- `DB_PASSWORD`: a strong password, such as the output of `openssl rand -hex 24`

Then start the stack and create your first user:

```sh
docker compose up -d --build
docker compose exec app php artisan make:filament-user
```

Open <http://localhost:8000>. On each start, the application container applies pending migrations and caches configuration, routes, and views. The image runs as an unprivileged user and reports its health at `/up`.

To serve DonorOS behind a reverse proxy or load balancer that terminates TLS, set `APP_URL` to the public address and `TRUSTED_PROXIES` to the proxy's addresses or CIDR ranges, separated by commas. `*` trusts whichever host connects, which is safe only when the application cannot be reached except through the proxy. Until `TRUSTED_PROXIES` is set, forwarded headers are ignored.

## Email and payments

Receipts and statements are sent with the mailer set in `.env`. The default, `log`, writes each message to the log instead of sending it. Set the `MAIL_*` values to send. Bulk receipts are issued by the queue worker, which `composer run dev` and the Compose stack both run.

To record online gifts, set `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET` in `.env`, and add `/webhooks/stripe` at your public address as a webhook endpoint in Stripe. Settings shows the endpoint, the events to send, whether the connection works, and what each event came to. One-time gifts, recurring gifts, failed payments, and refunds are recorded as they are reported. DonorOS runs without Stripe until these are set.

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
