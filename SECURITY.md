# Security

DonorOS holds personal and financial information about donors. This document summarizes the threats the project is designed against, its payment data policy, and how to report a vulnerability.

DonorOS is in early development. Safeguards marked *planned* are design commitments for features that are not built yet.

## Reporting a vulnerability

Email **security@donoros.org**. Please do not open a public issue for a suspected vulnerability.

Include:

- a description of the issue and its impact
- steps to reproduce it, or a proof of concept
- the affected version or commit

We will acknowledge your report, keep you informed while we investigate, and credit you when a fix is released, unless you prefer otherwise. Please give us reasonable time to release a fix before disclosing the issue publicly.

## Supported versions

DonorOS has not yet had a stable release. Security fixes are applied to the `main` branch.

## Threat model

### What we protect

- Donor personal data: names, contact details, relationships, and giving history
- Financial records: the gift ledger and its audit trail
- Staff accounts and sessions
- Secrets: the application key, database credentials, and API keys for gateways and other services

### Threats and safeguards

| Threat | Safeguard |
| --- | --- |
| Unauthenticated access to the workspace | Every page requires sign-in. There is no public registration. Passwords are hashed, sign-in attempts are rate limited, and forms are protected against request forgery. |
| Staff acting beyond their role | *Planned.* Role-based permissions. Until they ship, every account has full access, so create accounts only for trusted staff. |
| Exposure of payment data | DonorOS never receives card or bank account numbers. See the payment data policy below. |
| Tampering with financial records | *Planned.* Posted gifts form an immutable ledger. Corrections are recorded as new entries, not edits. |
| Leakage to third parties | Fonts, avatars, and other assets are served by the application itself. *Planned:* AI features are optional, off by default, and use the organization's own API key. |
| Compromise of the deployment | The container runs as an unprivileged user. Secrets are supplied through the environment and are never built into the image. |
| Vulnerable or malicious dependencies | Dependencies are locked. Every change is checked by static analysis, automated tests, and architecture rules that reject unsafe functions. |

### Operator responsibilities

Anyone who hosts DonorOS is responsible for TLS, network access to the database, backups, encryption at rest, and applying updates.

## Payment data policy

DonorOS is designed to stay out of PCI DSS scope. Payment features are not built yet; this policy binds all future work.

- DonorOS never stores, processes, logs, or transmits card numbers, security codes, or bank account numbers.
- Payment details are entered into fields hosted by the payment gateway, so they travel from the donor's browser directly to the gateway. Stripe is the first supported gateway.
- DonorOS stores only the tokens and identifiers that the gateway issues.
- Contributions that would bring cardholder data into the application will not be accepted.
