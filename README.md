<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/brand/donoros-logo-dark-bg.svg">
    <img src="public/brand/donoros-logo.svg" alt="DonorOS" width="240">
  </picture>
</p>

# DonorOS — Open-Source Donor CRM for Nonprofits

[![CI](https://github.com/DonorOS/DonorOS/actions/workflows/ci.yml/badge.svg)](https://github.com/DonorOS/DonorOS/actions/workflows/ci.yml)

DonorOS gives small and mid-sized nonprofits, and the agencies that support them, a fast and focused place to manage the people who give and the gifts they make. It is MIT-licensed, and runs on a single small server that you control.

Try it at [demo.donoros.org](https://demo.donoros.org). The demo holds sample data, asks for no account, and resets every six hours.

## What it does

- **Constituents and households.** People, organizations, and the households they belong to, each with addresses, contact details, a timeline, and giving at a glance. A profile also says who works or serves where, and who is family, a friend, or an introduction.
- **An immutable gift ledger.** A posted gift is never edited or deleted. A correction is a new entry, and PostgreSQL refuses anything else. Every amount is stored in integer cents.
- **Batch entry that loses nothing.** Key a day's checks in one screen. Each row is saved as it is completed, and the batch is posted against the totals you expected.
- **Tax receipts and year-end statements.** IRS-ready PDF receipts for single gifts and annual statements, issued in bulk, emailed or printed as each donor prefers, and kept exactly as they were issued.
- **Online giving.** Public giving pages for one-time and monthly gifts, paid on Stripe's hosted checkout. Card and bank details never reach your server.
- **Forgiving import and migration.** Bring funds, campaigns, constituents, past gifts, and notes in from spreadsheets, or from the system you are leaving in one migration. Every row is checked before anything is changed, and rows with a problem come back with the reason.
- **Campaigns, funds, and reports.** Designations, soft credits, pinned views for everyday questions, and CSV export. A BI tool such as Metabase or Power BI reads the same figures through [reporting views](docs/reporting.md), with a read-only role of its own.
- **Bring your own AI.** Connect Claude, ChatGPT, or another AI app you already use through the built-in MCP server. It reads and drafts as each person, within their role, and never posts, receipts, or charges. DonorOS adds no charge for AI.
- **An assistant beside your work.** Turn it on with an API key of your organization's own, or a model on your own hardware, and ask about the donor, gift, or batch on your screen. It shows what it would save, and saves nothing until a person agrees. [The assistant](docs/assistant.md) says what it is sent and how to limit its cost.
- **Roles for a nonprofit team.** Admin, Development, Finance, and Viewer, each checked on every page and every action.
- **Extensions.** Work that only some organizations need is added beside the core, never inside it. Outbound Webhooks, Matching Gifts, and Volunteer Hours are included.

## Quickstart

With [Docker](https://docs.docker.com/engine/install/) installed:

```sh
git clone https://github.com/DonorOS/DonorOS.git donoros
cd donoros
cp .env.example .env
```

Set `APP_KEY` and `DB_PASSWORD` in `.env`, as the comments beside them describe, then:

```sh
docker compose up -d --build
```

Open <http://localhost:8000> and follow the setup: your admin account, your organization, and your default fund. Setup asks first for a code that shows the server is yours:

```sh
docker compose exec app php artisan donoros:setup-code
```

**[The self-hosting guide](docs/self-hosting.md)** covers the rest in plain steps: HTTPS, email, Stripe, extensions, AI connections, backups and restores, upgrades, and recovery.

## Roles and access

Each person has one of four roles. An admin invites the others from Settings, under Team & Access, and each chooses a password from the link they are sent.

| Role | Access |
| --- | --- |
| Admin | Everything, including settings, the payment gateway, imports, extensions, and the team |
| Development | Constituents, gifts, batches, receipts, campaigns, funds, giving pages, and reports |
| Finance | Gifts, batches, receipts, and reports. A new donor can be added while a batch is entered. Otherwise constituents, campaigns, and funds can be read and not changed |
| Viewer | The Home page, campaigns and funds, and reports with their exports. Nothing can be changed |

A user who has forgotten their password asks for a link from the sign-in page. DonorOS always keeps one admin who can sign in.

Each person can add a second step to their sign-in under Sign-in security, in the menu beside their name: a code from an authenticator app, or a code by email. An admin can ask it of everyone under Team & Access.

## Importing data

Settings, under Imports, brings in CSV files of funds, campaigns, constituents, past gifts, and notes. Import them in that order, so that each gift can find its fund, its campaign, and its donor by an ID from your previous records.

1. Upload the file. DonorOS suggests a field for each column from its header and shows sample values. Change any suggestion, or ignore a column.
2. DonorOS checks every row without changing a record, and shows how many are new, how many are already on file, and which rows have a problem and why.
3. Choose what to do with rows already on file, and start the import. Rows with a problem are left out, and can be downloaded as a CSV file with the reason beside each row, to correct and upload again.

Gifts can be marked as already acknowledged, so that past giving does not ask for receipts. A gift split between funds comes in as one gift, and a refund as a reversal of its gift, so what is imported adds up to what the file held. Each import and what it did stays in the history.

An extension can connect DonorOS to the system you are leaving. A migration then reads every kind of record from it, checks them together as one dry run, and imports them in order once you have seen what it would do.

[Migrating to DonorOS](docs/migrating.md) covers both ways in, what is and is not brought over, and the fields an import reads.

## AI connections

Each person connects their own AI from **AI Connections** in the sidebar. The page gives the server address and a short guide for Claude, ChatGPT, Claude Code, Grok Build, and Visual Studio Code, a playbook of ready-made requests for that person's role, and the connections they have, with what each did.

An AI connection signs in as the person who approved it, through OAuth, and can do only what their role allows:

- **Read.** Donors, gifts, batches, funds, and reports. Changes nothing.
- **Draft for review.** A new donor, updated contact details, a logged note, or draft gifts in an unposted batch, each with a link for a person to review.
- **Always with people.** Posting batches, changing posted gifts, receipts, charges, refunds, the team, and settings are never offered to an AI.

Each request is recorded, with anything a person typed kept only as its kind and length. An admin can limit every connection to reading, turn AI connections off, and disconnect everyone. [The AI connections guide](docs/ai-connections.md) covers the tools, the prompts, and how each app connects.

## Extensions

The core covers what nearly every nonprofit needs. Work that only some need is added as an extension: a package in a directory of its own that keeps its data in tables of its own and builds on a small set of public seams. It changes no file that DonorOS ships, so an upgrade never conflicts with it. [Building an extension](docs/building-extensions.md) is the guide, and [RFC 002](docs/rfcs/002-extensions.md) describes the model and the rules that protect the ledger.

```sh
php artisan make:extension event_tickets
```

That starts a working extension in `extensions/event_tickets`, with its tests and the rules for whoever builds on it, an AI assistant included. `php artisan donoros:extension:check` holds it to those rules.

An extension does nothing until its slug is listed in `DONOROS_ENABLED_EXTENSIONS`. Settings, under Extensions, shows what is installed and what is turned on. One that fails is set aside, and the rest of DonorOS carries on. The Docker image carries every official extension, so turning one on is a change to `.env` and a restart.

An extension builds on:

- **Domain events**, raised once the core's work is committed. Each carries ids and plain values, and no names or contact details.
- **The workspace**: pages under Settings, widgets on Home, sections and actions on a constituent's profile and on a gift's page, and views under Views & Reports, each open only to the roles it names.
- **Abilities of its own**, each held by the roles the extension names, when the core's do not draw the line it needs.
- **AI connections**: tools that read what the extension keeps, under the same guard and activity log as the core's. They never write.
- **Payment gateways**: a driver registered by name and chosen with `DONOROS_PAYMENT_GATEWAY`.
- **Import sources**: a reader of another system, registered by key, that a migration reads a page at a time.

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
| `mcp.invocation_recorded` | An AI connection reads or drafts something, and the activity log records it |

### Outbound Webhooks

The first official extension sends a signed HTTP request to an address you choose when one of these events is raised, so that automation tools, chat, email services, and anything else that accepts a webhook can follow what happens in DonorOS. Turn it on with `DONOROS_ENABLED_EXTENSIONS=webhooks`. An admin then adds an endpoint under Settings, Extensions, Outbound Webhooks: its address, the events it receives, and whether an event names the constituent.

Each request carries the event's name in `X-DonorOS-Event`, an identifier in `X-DonorOS-Delivery`, the time in `X-DonorOS-Timestamp`, and a signature in `X-DonorOS-Signature`. The signature is `v1=` followed by the HMAC-SHA256 of the timestamp, a full stop, and the body, under the endpoint's secret. The secret is shown once, when the endpoint is added or the secret is rotated. A receiver computes the same value, compares the two in constant time, and refuses a timestamp more than a few minutes old.

A request that is not answered with a status from 200 to 299 within ten seconds is tried again, six times in all over about nine hours. The delivery log shows the status, the time taken, and the attempts for each request, and a failed one can be sent again by hand. The log keeps thirty days.

### Matching Gifts

Many employers match what their staff give. This extension follows each match from the day it is expected to the day it arrives, so that none is forgotten. On a gift's page, choose **Expect an employer match** and name the employer. Note the day the request was sent, and when the employer's check arrives, record it from the same place: DonorOS adds the employer's gift to the ledger with a soft credit to the donor whose gift it matches. **Matching Gifts**, under Views & Reports, lists every match with what is still awaited first. Turn it on with `DONOROS_ENABLED_EXTENSIONS=matching_gifts`. Development and Finance staff follow matches, and an AI connection can list them.

### Volunteer Hours

Keeps the time people give beside what they give. Log a shift from a person's profile, see their total there, and see everyone's under Views & Reports. Turn it on with `DONOROS_ENABLED_EXTENSIONS=volunteer_hours`. It is also the example to read before building an extension: [its README](extensions/volunteer_hours/README.md) goes through it file by file.

### Authorize.net

This official extension is a payment gateway. It takes one-time and monthly gifts by card on the payment page Authorize.net hosts, and records a refund or a void when Authorize.net reports it. Turn it on with `DONOROS_ENABLED_EXTENSIONS=authorize_net`. It is pending verification against an Authorize.net sandbox account: [the self-hosting guide](docs/self-hosting.md#5-extensions) says how to connect it, how to try it, and what it leaves out.

### Sources for a migration

Official extensions also read other systems' records, over their APIs or from a folder of the files they export, for [a migration](docs/migrating.md#migrating-from-another-system), and change nothing in those systems. Each has a guide in its own directory under `extensions/` that says what it reads, what each record becomes, what it leaves out, and the settings that connect it. Each is pending verification against a live account until a maintainer has run it against one.

## Principles

- **Built for nonprofits.** Individuals, households, gifts, and soft credits are first-class concepts.
- **Calm interface.** A quiet navigation rail, a white workspace, hairline borders, and tabular figures for financial data.
- **Self-hostable.** One Docker image and PostgreSQL are all it needs. [Performance](docs/performance.md) records how it runs with a million constituents and ten million gifts.
- **Careful with money and data.** Amounts are integer cents with a currency code. Payment capture is delegated to the gateway.
- **Open about AI.** Each organization chooses the AI it uses, by an open protocol or with a key of its own, and the ledger stays in people's hands. AI also assists development, and all code meets the same standard, however it was written.

## Contributing

Contributions are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) covers local setup, the checks every change must pass, the rules that protect financial records, and how to build an extension.

```sh
composer run setup
composer run dev
```

DonorOS is built on PHP 8.4, Laravel 13, and Filament 5, with PostgreSQL 16 in production and SQLite for local development and tests. Maintainers decide the data model, security boundaries, and product direction. AI coding agents help write and review code under the guidelines in [CLAUDE.md](CLAUDE.md), which apply equally to human contributors.

## Security

[SECURITY.md](SECURITY.md) holds the threat model, the payment data policy, and how to report a vulnerability. Please report one privately, not in a public issue.

## Changes

[CHANGELOG.md](CHANGELOG.md) lists what each release adds and changes.

## License

DonorOS is released under the [MIT License](LICENSE).

The license applies to the code, not to the DonorOS name or branding. Forks distributed as separate products, and hosted services run by third parties, must use their own name and branding.

---

Created and maintained by 143 Labs LLC.
