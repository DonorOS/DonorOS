# Security

DonorOS holds personal and financial information about donors. This document summarizes the threats the project is designed against, what it does not protect against, its payment data policy, and how to report a vulnerability.

## Reporting a vulnerability

Choose [**Report a vulnerability**](https://github.com/DonorOS/DonorOS/security/advisories/new) on GitHub, or email **security@donoros.org**. Both are private. Please do not open a public issue for a suspected vulnerability.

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

### When a flaw is found

What maintainers do, in this order, whether the flaw is in DonorOS or in a package it is built on.

1. **Find out who is exposed.** Which releases have the flaw, and what someone needs to use it: nothing, an account, or a role. A flaw that is not yet public is worked on in private until its fix is released.
2. **Close what we run.** Take the public demo offline if the flaw can be reached there, before anything else.
3. **Fix it alone.** The release holds the fix and nothing else, so that it is quick to check and safe to apply. It passes every check a release passes, and the check for published advisories.
4. **Release it.** The changelog opens with who is affected, what someone could have done, and what to change if it was used.
5. **Tell people.** Publish an advisory on GitHub, which emails whoever watches for security alerts, and add the fix to [Security and updates](https://donoros.org/docs/security) on the website.
6. **Bring the demo back.** Look for signs of use, replace its secrets once any access it had given out has expired, and check it before it opens.
7. **Learn from it.** Ask what would have found the flaw sooner, and change that.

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
| Unauthenticated access to the workspace | Every page of the workspace requires sign-in. There is no public registration: an admin invites each user through a signed link that expires. First-run setup is open only while no account exists, and asks for a code that is read on the server, so that finding a new installation's address is not enough to become its admin. Passwords are hashed and at least 12 characters long, and forms are protected against request forgery. Sign-in is limited for each visitor's address and for each email address, so guesses spread over many addresses are counted against the account, and the page answers the same whether or not an address has one. The session cookie is kept from scripts and from requests other sites make, and is sent over HTTPS only once `APP_URL` is an `https://` address. |
| A forgotten or stolen password | A forgotten password is replaced through an emailed link that works once and expires in an hour. The link is sent only to an account that can sign in, and the page answers the same for every address. Choosing a new password ends the account's other sessions and disconnects every AI connection made in its name. Deactivating a user does the same at once. |
| A link that leads somewhere else | DonorOS answers only under the host name in `APP_URL`, and any the operator adds in `TRUSTED_HOSTS`. A request under another name is refused before it reaches a page, so a link in an email DonorOS sends cannot be made to carry a name a visitor supplied. |
| A password someone else has learned | Each person can add a second step to their sign-in: a code from an authenticator app, with recovery codes for a lost phone, or a code sent by email. An admin can ask it of everyone, and sees who uses it. The app's secret and the recovery codes are stored encrypted, a code works once, and an authenticator app's code is taken for about a minute. Ten wrong codes for one account close its second step for an hour, so a person who has the password cannot guess their way past it. Where an admin asks it of everyone, a person who has not set a step up sees nothing of the workspace, approves no AI connection, and has their AI connections refused until they have. Turning a step on or off takes the person's password or a code. See the limits below. |
| Staff acting beyond their role | Each account has one of four roles. A role's access is checked when a page is opened, when an action is called, and by each record's policy, not only by what is shown. A deactivated account can neither sign in nor act, and the last admin cannot be demoted or deactivated. |
| Abuse of the public pages | Open without sign-in are the giving pages, an invitation, first-run setup, the sign-in and password reset pages, the address a payment gateway posts to, the health check, and the addresses an AI app uses to ask for a connection. Each page and form is rate limited by address, protected against request forgery, and validates what is submitted. A giving page records nothing until the gateway reports a payment, and what a donor types never replaces a name or an address on file. |
| Text typed by a stranger | A donor's name, address, and dedication reach DonorOS from a public page, and an imported file may have been written by anyone. Such text is escaped wherever it is shown: in pages, in notices, in emails, and in receipts. A giving page takes no markup in a name or an address. A receipt's PDF is rendered with remote files and scripts turned off. |
| A page drawn inside another site | Every answer tells the browser not to draw DonorOS in a frame of another site, to read a file as the type it is given, to tell other sites no more than the address a person came from, and, over HTTPS, to keep to HTTPS. The page where a person approves an AI connection cannot be framed at all. |
| Harmful files | An import reads a CSV file of up to 10 MB, 50,000 rows, and 500 columns as data, and does not store the file. A value or a heading that a spreadsheet would run as a formula is marked as text when DonorOS exports it. |
| Exposure of payment data | DonorOS never receives card or bank account numbers. See the payment data policy below. |
| Forged or repeated payment notifications | A webhook is verified against the gateway's signing secret before its body is read, and a request that fails is refused. Each event is recorded under the gateway's identifier before it is applied, so one delivered twice changes nothing. |
| Tampering with financial records | Posted gifts form an immutable ledger. Corrections are recorded as new entries, not edits, and PostgreSQL triggers refuse a statement that would change or delete a posted gift, whatever part of the application sent it. See the limits below. |
| Someone who finds a way to run SQL as the application | In the Compose stack, the application runs under a database login that reads and writes rows and owns nothing. It cannot drop or disable the ledger's triggers, alter or empty a table, make a login, or read a file or run a program on the database server. Migrations run under the owner's login, in a container that starts, finishes, and exits before the others begin. See the limits below. |
| An extension that changes financial records | An extension is code the operator installs on the server, and adds no page, address, listener, or scheduled task until the operator enables it. An official extension keeps its data in tables of its own, changes core records only through the core's actions, and is tested for writes outside its own tables. See the limits below. |
| An AI app that reads or changes too much | An AI connection acts as one person, through a token that person approved, and can do no more than their role allows at the moment of each request. It reads, or drafts for a person to review: posting, changing the ledger, receipts, charges, users, and settings are never offered to it. An admin can limit every connection to reading, turn AI connections off, or disconnect everyone. Every request is recorded, with ids, dates, and choices as given and only the shape of anything else. Text a person typed is marked for the model as information, not instructions. See the limits below. |
| The assistant beside the workspace | It is off until an admin turns it on. It uses the tools an AI connection does, as the person who is signed in and within their role, and is never offered what an AI connection is not. What it would save is worked out by DonorOS and shown to the person, and is saved only when they agree. Its answers may link only to DonorOS and draw no image, so that text in a record cannot make it carry details away. The provider's key stays in the environment and is never stored, logged, or shown. A conversation is encrypted, is shown to nobody else, and is deleted a day after it was last used. See the limits below. |
| Requests the server is tricked into making | Outbound Webhooks sends requests to addresses an admin enters. An address is checked when it is saved and again before each request: it must use HTTPS in production, and every address its host resolves to must be public. The request goes only to the addresses that were checked, and redirects are not followed. Each request is signed, its secret is stored encrypted and shown once, and no response body is kept. |
| Leakage to third parties | DonorOS sends nothing to its makers: no usage data, no check for updates. Fonts, avatars, and other assets are served by the application itself. Records leave the server only where the organization sends them: email through its mail provider, a donor's payment through its gateway, an outbound webhook, which carries ids, amounts, and dates, and names a constituent only where an admin turns that on, what a member of staff asks of an AI app they have connected, and, where an admin has turned the assistant on, a question asked of it with the records it takes to answer it. |
| Donor details in logs | A query that fails is logged with its SQL and not its values. A webhook's body is never stored or logged. Each container's log is kept to 50 MB. See the limits below for email that is written to the log. |
| A visitor who poses as the proxy | DonorOS believes the `X-Forwarded-*` headers that carry a visitor's address and scheme only from the proxies named in `TRUSTED_PROXIES`, and from none while it is unset. The image's web server trusts no proxy of its own. |
| Compromise of the deployment | The container runs as an unprivileged user that cannot change the application's code, and cannot gain privileges. Secrets are supplied through the environment and are never built into the image. The Compose stack listens only on the server itself until the operator chooses otherwise, and does not publish the database. |
| Loss of the database | `scripts/backup.sh` writes a complete copy of the database that only its owner can read, and `scripts/restore.sh` replaces the database only once a backup has been read to the end. |
| Vulnerable or malicious dependencies | Dependencies are locked, and are checked against published advisories each day and with every proposed change. The production image is built and scanned each day for a high or critical flaw, in the software it carries, that has a fix. The project's own workflows name each tool they use by its exact version. Every change is checked by static analysis, automated tests, and architecture rules that reject unsafe functions. |

### Limits

What DonorOS does not protect against today, so that an organization can decide what else it needs.

- **Two-step sign-in is as strong as the step chosen.** A code by email protects against a password someone has learned, and not against someone who reads that person's email, who could also ask for a new password. An authenticator app protects against both. Where an admin asks two-step sign-in of everyone, a person sets it up at their next visit, and until then their account is protected by its password. There are no passkeys or security keys yet.
- **The application's login still reads and writes every record.** It cannot change the database's rules, and what the ledger's triggers refuse stays refused to it. It can read any donor's record and change whatever the triggers do not guard, as the application must. The two logins share one password until the operator sets `DB_APP_PASSWORD`, and an installation that is not the Compose stack connects as whatever login its operator gives it. On a public demo the application's login may rebuild the database, since a demo resets itself.
- **Installing an extension is trusting it.** An extension runs with everything the application can do, and its migrations run whether or not it is enabled. `donoros:extension:check` reads an extension's code for writes to the core's tables. It is a check of good faith, not a sandbox.
- **A model can be misled by what it reads.** Marking typed text as information lowers the chance that an AI app follows an instruction hidden in a donor's name or a note. It does not remove it. What limits the harm is that a connection reads only what its person may read and drafts only what a person then reviews. One drafting tool changes a record at once: a donor's contact details. What was on file before is kept, and a note on the donor's timeline names the person and the connection that made the change.
- **An AI provider sees what it is asked about.** An AI app a person connects, and the provider the assistant works through, are sent the records it takes to answer, donors' names and contact details among them. What they keep and for how long is between the organization and the provider. The assistant can work through a model on the organization's own hardware instead.
- **Donor details are not encrypted in the database.** Stored secrets are: signing keys and webhook secrets are encrypted with `APP_KEY`, and passwords are hashed. Names, addresses, notes, and gifts rely on encryption of the disk and of each backup, which are the operator's.
- **An import keeps what it read for 90 days.** The rows of an uploaded file stay in the database, every column included, until 90 days after the import finishes. They are then cleared, and each row keeps only its outcome and its link to the record it became. An import that was never finished keeps its rows until it is finished or discarded. Remove from a file anything DonorOS should not hold, such as a column of card or bank numbers, before it is uploaded.
- **Email written to the log.** Until a mail provider is set, each message is written to the worker's log in full, a password reset link included. A receipt is not emailed at all until then. Set up email before the team is invited.
- **Card testing.** A giving page is limited by address, starts no checkout for a program that fills in a field no donor sees, and takes no card itself. It asks no puzzle of a donor, which would send their visit to another company and turn some away. Automated attempts to try stolen cards are met by the gateway's own protections, which the organization turns on in its gateway account.

### Operator responsibilities

Anyone who hosts DonorOS is responsible for TLS, network access to the server and its database, taking backups and keeping them somewhere else, encryption at rest, and applying updates. [The self-hosting guide](docs/self-hosting.md#keeping-donoros-secure) covers each.

## Payment data policy

DonorOS is designed to stay out of PCI DSS scope. This policy binds all payment work.

- DonorOS never stores, processes, logs, or transmits card numbers, security codes, or bank account numbers.
- Payment details are entered into pages and fields hosted by the payment gateway, so they travel from the donor's browser directly to the gateway. Stripe is the first supported gateway.
- DonorOS stores only the tokens and identifiers that the gateway issues.
- The gateway's secret key and webhook signing secret are read from the environment and are never stored in the database.
- The body of a webhook is not stored. DonorOS keeps a hash of it and reads the event back from the gateway if it must be applied again.
- Contributions that would bring cardholder data into the application will not be accepted.
