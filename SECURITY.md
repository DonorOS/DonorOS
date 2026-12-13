# Security

DonorOS holds personal and financial information about donors. This document summarizes the threats the project is designed against, its payment data policy, and how to report a vulnerability.

Safeguards marked *planned* are design commitments for features that are not built yet.

## Reporting a vulnerability

Email **security@donoros.org**. Please do not open a public issue for a suspected vulnerability.

Include:

- a description of the issue and its impact
- steps to reproduce it, or a proof of concept
- the affected version or commit

### What to expect

| Step | Target |
| --- | --- |
| Acknowledgment of your report | Within 3 business days |
| Triage and a severity assessment | Within 7 business days |
| A fix for a critical or high severity issue | Within 30 days of triage |
| A fix for a medium or low severity issue | Within 90 days of triage |

These are targets set by a small team of maintainers, not guarantees. We will keep you informed while we investigate, tell you if a target will be missed, and credit you when a fix is released, unless you prefer otherwise.

### Coordinated disclosure

Please keep the issue private until a fix is released, or until 90 days after we acknowledge your report, whichever comes first. If a fix needs longer, we will agree a date with you. We publish an advisory with each security fix.

## Supported versions

Security fixes are released for the latest minor version of DonorOS, and are applied to the `main` branch.

| Version | Supported |
| --- | --- |
| 1.x | Yes |
| Earlier than 1.0 | No |

## Threat model

### What we protect

- Donor personal data: names, contact details, relationships, and giving history
- Financial records: the gift ledger and its audit trail
- Staff accounts and sessions
- Secrets: the application key, database credentials, and API keys for gateways and other services

### Threats and safeguards

| Threat | Safeguard |
| --- | --- |
| Unauthenticated access to the workspace | Every page of the workspace requires sign-in. There is no public registration: an admin invites each user through a signed link that expires. First-run setup is open only while no account exists. Passwords are hashed, sign-in attempts are rate limited, and forms are protected against request forgery. A forgotten password is replaced through an emailed link that works once and expires. The link is sent only to an account that can sign in, and the page answers the same for every address. |
| Staff acting beyond their role | Each account has one of four roles. A role's access is checked when a page is opened, when an action is called, and by each record's policy, not only by what is shown. A deactivated account can neither sign in nor act, and the last admin cannot be demoted or deactivated. |
| Abuse of the public pages | Giving pages, an invitation, and first-run setup are the only pages open without sign-in. Each is rate limited by address, protected against request forgery, and validates what is submitted. A giving page records nothing until the gateway reports a payment, and what a donor types never replaces a name or an address on file. |
| Harmful files | An import reads a CSV file of up to 10 MB as data and does not store it. A value that a spreadsheet would run as a formula is marked as text when DonorOS exports it. |
| Exposure of payment data | DonorOS never receives card or bank account numbers. See the payment data policy below. |
| Forged or repeated payment notifications | A webhook is verified against the gateway's signing secret before its body is read, and a request that fails is refused. Each event is recorded under the gateway's identifier before it is applied, so one delivered twice changes nothing. |
| Tampering with financial records | Posted gifts form an immutable ledger. Corrections are recorded as new entries, not edits, and PostgreSQL refuses a change to a posted gift. |
| An extension that changes financial records | An extension is installed with DonorOS and does nothing until the operator enables it. It keeps its data in tables of its own, changes core records only through the core's actions, and is refused by the same PostgreSQL rules as any other writer. Official extensions are tested for writes outside their own tables. |
| Requests the server is tricked into making | Outbound Webhooks sends requests to addresses an admin enters. An address is checked when it is saved and again before each request: it must use HTTPS in production, and every address its host resolves to must be public. The request goes only to the addresses that were checked, and redirects are not followed. Each request is signed, its secret is stored encrypted and shown once, and no response body is kept. |
| Leakage to third parties | Fonts, avatars, and other assets are served by the application itself. An outbound webhook carries ids, amounts, and dates, and names a constituent only where an admin turns that on for the endpoint. *Planned:* AI features are optional, off by default, and use the organization's own API key. |
| A visitor who poses as the proxy | DonorOS believes the `X-Forwarded-*` headers that carry a visitor's address and scheme only from the proxies named in `TRUSTED_PROXIES`, and from none while it is unset. The image's web server trusts no proxy of its own. |
| Compromise of the deployment | The container runs as an unprivileged user that cannot change the application's code, and cannot gain privileges. Secrets are supplied through the environment and are never built into the image. The Compose stack listens only on the server itself until the operator chooses otherwise, and does not publish the database. |
| Loss of the database | `scripts/backup.sh` writes a complete copy of the database that only its owner can read, and `scripts/restore.sh` replaces the database only once a backup has been read to the end. |
| Vulnerable or malicious dependencies | Dependencies are locked. Every change is checked by static analysis, automated tests, and architecture rules that reject unsafe functions. |

### Operator responsibilities

Anyone who hosts DonorOS is responsible for TLS, network access to the server and its database, taking backups and keeping them somewhere else, encryption at rest, and applying updates. [The self-hosting guide](docs/self-hosting.md) covers each.

## Payment data policy

DonorOS is designed to stay out of PCI DSS scope. This policy binds all payment work.

- DonorOS never stores, processes, logs, or transmits card numbers, security codes, or bank account numbers.
- Payment details are entered into pages and fields hosted by the payment gateway, so they travel from the donor's browser directly to the gateway. Stripe is the first supported gateway.
- DonorOS stores only the tokens and identifiers that the gateway issues.
- The gateway's secret key and webhook signing secret are read from the environment and are never stored in the database.
- The body of a webhook is not stored. DonorOS keeps a hash of it and reads the event back from the gateway if it must be applied again.
- Contributions that would bring cardholder data into the application will not be accepted.
