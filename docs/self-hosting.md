# Self-hosting DonorOS

This guide takes you from an empty server to a working DonorOS, and covers what you need to keep it running: HTTPS, email, payments, extensions, AI, backups, upgrades, and recovery.

You need a Linux server with [Docker Engine and the Compose plugin](https://docs.docker.com/engine/install/), and `git`. To serve DonorOS to your team you also need a domain name. To send receipts and invitations you need an account with an email provider that offers SMTP.

## 1. Quickstart

Get the code and create your settings file:

```sh
git clone https://github.com/DonorOS/DonorOS.git donoros
cd donoros
cp .env.example .env
```

Open `.env` and set the two values that are required:

| Setting | How to make one |
| --- | --- |
| `APP_KEY` | `echo "base64:$(openssl rand -base64 32)"` |
| `DB_PASSWORD` | `openssl rand -hex 24` |

Start DonorOS:

```sh
docker compose up -d --build
```

The first start builds the image, which takes a few minutes. When it has finished, check that everything is running:

```sh
docker compose ps -a
```

`postgres`, `app`, `worker`, and `scheduler` should each be `healthy`, and `migrate` should have exited with code 0.

Open <http://localhost:8000>. A new installation opens on a short setup, where you create the first admin account, name your organization, and choose its default fund. Setup asks first for a code, so that nobody who finds a new installation's address before you can make themselves its admin. Read it on the server:

```sh
docker compose exec app php artisan donoros:setup-code
```

After that, no command line is needed for daily use.

DonorOS listens only on the server itself until you put HTTPS in front of it, which section 3 covers. To finish setup on a remote server before then, open a tunnel from your own computer and use the same address:

```sh
ssh -L 8000:localhost:8000 you@your-server
```

### What is running

| Service | What it does |
| --- | --- |
| `postgres` | PostgreSQL 16. Everything DonorOS keeps is in this database, in the `database` volume. |
| `migrate` | Brings the database up to the version of the code, as the owner of the database, and makes the login the other three connect as. Then it exits. The others wait for it. |
| `app` | Serves the workspace and the public pages on port 8000. |
| `worker` | Does queued work: bulk receipts, imports, email, and outbound webhooks. |
| `scheduler` | Runs the daily housekeeping, such as clearing expired password reset links. |

`app` is healthy while `/up` answers, which it does only while the application can reach the database.

Only the other containers can reach `postgres`. To let a reporting tool such as Metabase, Power BI, or Excel read DonorOS's figures, follow [Reporting](reporting.md), which adds a read-only role and a way in without changing `docker-compose.yml`.

## 2. Settings

Settings live in `.env`. After changing one, apply it with `docker compose up -d`, which restarts what the change affects.

| Setting | Required | What it is |
| --- | --- | --- |
| `APP_KEY` | Yes | The encryption key. Set it once and keep a copy. |
| `DB_PASSWORD` | Yes | The password of the database the stack creates. Set it before the first start. |
| `DB_APP_PASSWORD` | No | The password of the login `app`, `worker`, and `scheduler` connect as. Empty, it is `DB_PASSWORD`. See [Keeping DonorOS secure](#keeping-donoros-secure). |
| `DB_APP_USERNAME` | No | The name of that login, `donoros_app`. Set it to `donoros` to connect as the owner of the database throughout. Outside the Compose stack, an owner that is not a superuser needs the right to create roles to make it. |
| `APP_URL` | For a server | The address people use, such as `https://donors.example.org`. Links in email start with it. |
| `TRUSTED_PROXIES` | Behind a proxy | The proxies whose forwarded headers are believed. See section 3. |
| `TRUSTED_HOSTS` | No | More host names DonorOS answers under, beside the one in `APP_URL`. See section 3. |
| `SESSION_LIFETIME` | No | How long a person stays signed in without using DonorOS, in minutes. `120` unless set. |
| `SESSION_SECURE_COOKIE` | No | Whether the sign-in cookie is sent over HTTPS only. It is once `APP_URL` starts with `https://`. |
| `APP_BIND`, `APP_PORT` | No | The address and port the server listens on. `127.0.0.1` and `8000` unless set. |
| `MAIL_*` | To send email | Your email provider's SMTP details. See below. |
| `STRIPE_*` | To take gifts online | Your Stripe keys. See section 4. |
| `AUTHORIZE_NET_*` | To take gifts through Authorize.net | Your Authorize.net keys. See section 5. |
| `DONOROS_ENABLED_EXTENSIONS` | No | The extensions to turn on. See section 5. |
| `DONOROS_MCP_REDIRECT_DOMAINS` | No | The addresses an AI app may send a person back to after they approve it. See section 6. |
| `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY` | No | A key pair of your own to sign AI connections' tokens. See section 6. |

The stack sets the rest itself: the database connection, and the database as the store for sessions, cache, and queues.

### Email

DonorOS emails receipts, year-end statements, invitations to your team, and password reset links. Until a mailer is set, no receipt or statement is emailed: each goes to print instead, and a donor with no mailing address is held back. An invitation or a password reset link is written to the log instead of being sent, and Team & Access says that nothing was emailed and offers the invitation's link to copy. Set these to send:

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=your-username
MAIL_PASSWORD=your-password
MAIL_FROM_ADDRESS=giving@example.org
MAIL_FROM_NAME="Riverbend Community Fund"
```

Use the port your provider gives, usually 587 or 465. `MAIL_FROM_ADDRESS` must be an address your provider lets you send from. To test it, invite a colleague from Settings, under Team & Access.

A receipt is shown as emailed once your provider has accepted its message. Until then it is shown as waiting to be emailed. If the provider refuses the message, the receipt says that it could not be emailed, and the Receipts tab lists it: the reason is in the log of `worker`, as [Finding out what is wrong](#finding-out-what-is-wrong) shows. A message your provider accepts and cannot deliver is reported by the provider, or to `MAIL_FROM_ADDRESS`, and DonorOS does not see it.

## 3. HTTPS

**Create the first admin account before you go on,** while only the server itself can reach DonorOS. Use `http://localhost:8000` there, or the tunnel in section 1.

Serve DonorOS over HTTPS before your team uses it. A reverse proxy on the same server receives the public traffic, holds the certificate, and passes requests to DonorOS. Two examples are ready to copy:

- [`self-hosting/Caddyfile`](self-hosting/Caddyfile) for Caddy, which obtains and renews the certificate itself
- [`self-hosting/nginx.conf`](self-hosting/nginx.conf) for Nginx, with a certificate from Let's Encrypt

With either, set these in `.env` and run `docker compose up -d`:

```ini
APP_URL=https://donors.example.org
TRUSTED_PROXIES=*
```

The proxy tells DonorOS the visitor's address and that the request arrived over HTTPS, in `X-Forwarded-*` headers. DonorOS believes those headers only from the proxies in `TRUSTED_PROXIES`, and from no one while it is unset. `*` trusts whichever host connects, which is right here because of the next point.

DonorOS answers only under the host name in `APP_URL`, and under `localhost` on the server itself. A request under any other name is refused with a short message that says so, so that a link DonorOS emails, such as a password reset, can never carry a name a visitor sent. If your team reaches DonorOS under more than one name, list the others in `TRUSTED_HOSTS`, separated by commas. The health check at `/up` is the one address answered under any name, since a platform that runs containers asks it by the container's own address. Once `APP_URL` starts with `https://`, the sign-in cookie is sent over HTTPS only.

By default the stack listens on `127.0.0.1`, so only the server itself can connect and every visitor comes through the proxy. Docker publishes ports past most host firewalls, so do not rely on a firewall to keep port 8000 private. Set `APP_BIND=0.0.0.0` only to reach DonorOS directly on a network you trust. If you do, name your proxy's address in `TRUSTED_PROXIES` in place of `*`.

## 4. Stripe

DonorOS takes online gifts through Stripe's hosted checkout, so no card or bank detail reaches your server. Stripe must be able to reach DonorOS over HTTPS. Try it with Stripe's test mode keys first.

1. In Stripe, copy your secret key into `.env` as `STRIPE_SECRET`.
2. In Stripe, add a webhook endpoint at `https://donors.example.org/webhooks/stripe`, with your own address, and choose these events:

   - `checkout.session.completed`
   - `checkout.session.async_payment_succeeded`
   - `payment_intent.succeeded`
   - `invoice.paid`
   - `invoice.payment_failed`
   - `customer.subscription.updated`
   - `customer.subscription.deleted`
   - `customer.subscription.paused`
   - `customer.subscription.resumed`
   - `charge.refunded`
   - `charge.dispute.funds_withdrawn`
   - `charge.dispute.funds_reinstated`

3. Copy the endpoint's signing secret into `.env` as `STRIPE_WEBHOOK_SECRET`.
4. Run `docker compose up -d`.

Settings then shows whether Stripe is connected in test or live mode, the endpoint and its events to copy, a button to test the connection, and each event that arrives with its outcome. An event that could not be applied is listed there to retry.

If donors may add the processing fee to a gift, set `STRIPE_FEE_BASIS_POINTS` and `STRIPE_FEE_FIXED_CENTS` to your Stripe rate. The defaults, 290 and 30, are 2.9% and 30 cents.

For a recurring gift, DonorOS also asks Stripe which month the donor's card expires, and why a charge failed. It keeps the month and a short reason, and nothing else of the card. A recurring gift that was already running when you upgraded gains its month with its next charge, and can be listed under Expiring Cards from then.

### More than one gateway

An extension can add another gateway, as the Authorize.net extension in section 5 does. `DONOROS_PAYMENT_GATEWAY` names the one the giving pages hand a donor to, and is `stripe` unless you set it.

A gateway you have moved away from keeps working for as long as its keys stay set and its webhook endpoint stays in place. Recurring gifts that began there are still recorded as they are charged, and so are refunds of its gifts. Settings lists the gateway in use first and every other connected gateway under it, each with its own endpoint, and the activity names the gateway each event came from. Remove a gateway's keys only once nothing recurring is left on it.

## 5. Extensions

The image carries every official extension. One does nothing until its slug is listed in `DONOROS_ENABLED_EXTENSIONS`, separated from the others by commas. To turn on Outbound Webhooks:

```ini
DONOROS_ENABLED_EXTENSIONS=webhooks
```

Run `docker compose up -d`. Settings, under Extensions, shows what is installed and what is turned on, with a link to each active extension's own settings.

Outbound Webhooks sends requests only to public addresses, and only over HTTPS. To send to a receiver on your own network, such as an automation tool beside DonorOS, loosen it deliberately:

```ini
DONOROS_WEBHOOKS_ALLOW_PRIVATE_NETWORK=true
DONOROS_WEBHOOKS_REQUIRE_HTTPS=false
```

The first admits private and loopback addresses. The second admits `http://` addresses, and is needed only if the receiver does not serve HTTPS. From inside a container, `localhost` is the container itself, so give a receiver on the same server by the server's network address.

### Matching Gifts

Matching Gifts follows an employer's match of a donor's gift, from the day it is expected to the day it arrives. Add `matching_gifts` to `DONOROS_ENABLED_EXTENSIONS` and run `docker compose up -d`. It needs no other setting, and sends nothing out. Development and Finance staff then find **Expect an employer match** under More on a gift's page, and **Matching Gifts** under Views & Reports.

### Volunteer Hours

Volunteer Hours keeps the time people give. Add `volunteer_hours` to `DONOROS_ENABLED_EXTENSIONS` and run `docker compose up -d`. It needs no other setting, and sends nothing out. **Log volunteer hours** is then under More on a person's profile, and **Volunteer Hours** under Views & Reports.

### Authorize.net

> **Pending sandbox verification.** This gateway is written from Authorize.net's published API reference and is tested against a stand-in for its API. It has not yet been run against an Authorize.net sandbox account. Until this notice is removed, try it with a sandbox account of your own before you take a gift through it.

Authorize.net is an official extension. It takes a gift by card on the payment page Authorize.net hosts, so no card detail reaches your server, and records the gift when Authorize.net reports the payment. A monthly gift is a first payment on that page and then a subscription in Authorize.net's Automated Recurring Billing. Authorize.net must be able to reach DonorOS over HTTPS.

1. Add `authorize_net` to `DONOROS_ENABLED_EXTENSIONS`.
2. In the Authorize.net Merchant Interface, open Account, then Settings, then API Credentials & Keys. Copy the API Login ID into `.env` as `AUTHORIZE_NET_LOGIN_ID`. Create a Transaction Key and copy it as `AUTHORIZE_NET_TRANSACTION_KEY`. Create a Signature Key and copy it as `AUTHORIZE_NET_SIGNATURE_KEY`.
3. For a sandbox account, set `AUTHORIZE_NET_ENVIRONMENT=sandbox`. A production account needs nothing here.
4. Under Account, then Settings, then Webhooks, add an endpoint at `https://donors.example.org/webhooks/authorize_net`, with your own address. Make it active, and choose these events:

   - `net.authorize.payment.authcapture.created`
   - `net.authorize.payment.fraud.approved`
   - `net.authorize.payment.refund.created`
   - `net.authorize.payment.void.created`
   - `net.authorize.customer.subscription.suspended`
   - `net.authorize.customer.subscription.terminated`
   - `net.authorize.customer.subscription.cancelled`
   - `net.authorize.customer.subscription.updated`

5. To have the giving pages hand donors to Authorize.net, set `DONOROS_PAYMENT_GATEWAY=authorize_net`.
6. Run `docker compose up -d`.

Settings then shows Authorize.net with the kind of account it is connected to, the endpoint and its events to copy, a button to test the connection, and each event that arrives with its outcome.

If donors may add the processing fee to a gift, set `AUTHORIZE_NET_FEE_BASIS_POINTS` and `AUTHORIZE_NET_FEE_FIXED_CENTS` to your account's card rate. The defaults, 290 and 30, are 2.9% and 30 cents.

**Try it in the sandbox.** Authorize.net gives a developer a sandbox account that moves no money, with credentials and a Merchant Interface of its own.

1. Set the three keys from the sandbox account, and `AUTHORIZE_NET_ENVIRONMENT=sandbox`.
2. Add the webhook endpoint in the sandbox Merchant Interface, as above.
3. Under Settings, test the connection. It should say that it is connected to a sandbox account.
4. Give through a giving page with one of the test card numbers Authorize.net publishes. The gift should appear under Gifts, and its event under Settings as processed.
5. Void the transaction in the sandbox Merchant Interface before it settles. The gift should be reversed in full.
6. Give again, let the sandbox settle the transaction, which it does once a day, and refund part of it. A reversal for that amount should follow.
7. Give monthly. The gift should appear with a recurring plan, and a subscription for the same amount under Recurring Billing in the sandbox Merchant Interface, with its first charge a month from today.
8. Cancel that subscription in the sandbox Merchant Interface. The plan should be canceled in DonorOS.

**What to know before you rely on it.**

- **Cards only.** DonorOS opens Authorize.net's payment page with its bank account fields off, and does not record a payment made from a bank account. Authorize.net sends no notification when a bank debit is returned, so such a gift could stand in the ledger after the bank had taken the money back.
- **What the account must allow.** DonorOS reads each payment back from Authorize.net before it records one, and for a monthly gift it has Authorize.net keep the card as a customer profile and charge it through Automated Recurring Billing. If the account may not do one of these, the payment's event is listed under Settings as failed, with what Authorize.net said. Put it right in the Merchant Interface and retry the event.
- **How a monthly gift begins.** The donor makes the first payment on Authorize.net's page, and is told on the page before it that the gift repeats. When that payment is reported, DonorOS has Authorize.net keep the card and start a subscription that charges from a month later. If Authorize.net is not ready to start the subscription yet, the payment's event is listed under Settings as failed, with that reason, and is processed when Authorize.net sends the payment again, three minutes later.
- **A failed charge is not tried again.** Authorize.net does not retry a charge that is declined. The plan is marked failed, with the reason, and the donor is listed in the stewardship queue. The subscription's next charge still runs on its day, and the plan is active again if it is paid. Authorize.net suspends a subscription whose first charge is declined, and ends it if it is still suspended when the next charge falls due. DonorOS follows both.
- **No expiring cards.** Authorize.net masks a card's expiry date wherever it reports a payment, so DonorOS keeps none for these plans, and they are never listed under Expiring Cards.
- **A monthly gift is changed or canceled at Authorize.net,** under Recurring Billing. DonorOS follows a cancellation, and a change of amount or of schedule.
- **Disputes are recorded by hand.** Authorize.net sends no notification of a chargeback. When one is lost, reverse the gift in DonorOS with the reason Chargeback.
- **Refunds and voids are made at Authorize.net.** DonorOS records the reversal when the notification arrives. A refund that is voided after DonorOS has recorded it cannot be undone in the ledger: the event is listed under Settings as failed, with the reason, and the gift is recorded again by hand.
- **A payment held for review** is recorded when Authorize.net approves it, not before.
- **No giving links.** Authorize.net opens its payment page for one payment at a time. Share a giving page instead.
- **An account that serves more than DonorOS.** A payment that DonorOS did not start, such as one keyed in the Merchant Interface or taken by another system, is left alone and listed under Settings as skipped.
- **Keep the webhook active.** Authorize.net sends a notification again until DonorOS answers it: ten times over about nine days. It then turns the webhook off, and sends nothing more. An event that DonorOS can only answer with an error counts as well, such as one it cannot read back because the keys are wrong. Read the reason under Settings and put it right, and after DonorOS has been unreachable for long, check under Webhooks that the endpoint is still active.

### Sources for a migration

Official extensions also read other systems' records over their APIs, for a migration to DonorOS, and change nothing in those systems. A source is for moving to DonorOS, not for keeping two systems in step: turn it on for a migration, and off once the migration is done. Settings lists the sources apart from the other extensions, and Settings → Imports lists each one installed, with how to turn it on. Each has a guide in its own directory under `extensions/`: what it reads, what each record becomes, what it leaves out, and the settings that connect it. Put those settings in a file named `.env.extensions` beside `.env`, one `NAME=value` to a line, add the extension's slug to `DONOROS_ENABLED_EXTENSIONS`, and restart. [Migrating to DonorOS](migrating.md) explains the migration itself.

### An extension of your own

An extension that is not part of DonorOS, such as one written for your organization, is a directory under `extensions/` named for its slug. [Building an extension](building-extensions.md) explains how one is written. Put it there, add the slug to `DONOROS_ENABLED_EXTENSIONS`, and build again:

```sh
docker compose up -d --build
```

No file that DonorOS ships is changed, so `git pull` never conflicts with it.

If the extension reads settings of its own, put them in a file named `.env.extensions` beside `.env`, one `NAME=value` to a line. The stack passes that file to every container when it is there. A setting that DonorOS itself reads is still taken from `.env`.

An extension runs with the access DonorOS has to your data, so install only one you trust. Check what it touches before you turn it on:

```sh
docker compose exec app php artisan donoros:extension:check <slug>
```

Settings, under Extensions, names an extension that could not be loaded, could not start, or was built for another version of DonorOS, each with the reason. An extension that fails is set aside and the rest of DonorOS carries on. The full error is in `docker compose logs app`.

## 6. AI connections

Each person can connect the AI they already use, such as Claude or ChatGPT, to DonorOS. It reads and drafts as them, within their role, and never posts, receipts, or charges. [The AI connections guide](ai-connections.md) covers what it can do and how each person connects. This section covers what the server needs.

AI connections are on for a new installation and need no setting. An admin turns them off, or limits them to reading, from AI Connections, under Safety & Activity.

- **HTTPS from the internet.** Claude and ChatGPT reach DonorOS from their own servers, at your address followed by `/mcp`. Serve DonorOS over HTTPS as section 3 describes, and set `APP_URL` to the public address: the addresses DonorOS gives an AI app are built from it.
- **Signing keys.** DonorOS makes the key pair that signs AI connections' tokens the first time one is needed, and keeps it in the database, encrypted with `APP_KEY`. A backup holds it with everything else, so a restored installation keeps its connections. To supply your own pair, set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` to PEM keys, with each line break written as `\n`.
- **Trusted apps.** After a person approves an app, DonorOS sends them back only to an address it trusts: Claude's, ChatGPT's, Grok Build's, Visual Studio Code's, and loopback addresses for desktop and command-line apps. A registration that names any other address is refused. To trust another app, set the full list, separated by commas:

  ```ini
  DONOROS_MCP_REDIRECT_DOMAINS=https://claude.ai,https://claude.com,https://chatgpt.com,https://www.cursor.com,https://vscode.dev,https://ai.example.org
  ```

To see which key is in use, or to replace it, which signs out every AI connection:

```sh
docker compose exec app php artisan donoros:oauth-keys
docker compose exec app php artisan donoros:oauth-keys --rotate
```

An AI client on the server itself can reach DonorOS over stdio, acting as the person whose personal access token it holds. Each person makes a token on the AI Connections page:

```sh
DONOROS_MCP_TOKEN=your-token docker compose exec -T -e DONOROS_MCP_TOKEN app php artisan mcp:start donoros
```

### The assistant

DonorOS can also have an assistant beside your work, which answers about the screen a person is on. It is off until an admin turns it on, and works through an API account of your organization's own with an AI provider, or a model on your own hardware. [The assistant guide](assistant.md) explains what it does, what a provider is sent, and how to limit what it costs. On the server, it needs a provider's key in `.env`:

```ini
ANTHROPIC_API_KEY=
```

Run `docker compose up -d`, then open AI Connections, Assistant. A provider's address has to be reachable from the server. Nothing else reaches DonorOS for it, so it works on an installation with no public address.

The scheduler removes AI apps that registered and were never used, tokens a week after they lapse, AI activity older than a year, and an assistant's conversation a day after it was last used. It also clears what a finished import read, 90 days after the import finished.

## 7. Backups, restores, and upgrades

### Back up

Everything DonorOS keeps is in the database, so a backup is one file:

```sh
scripts/backup.sh
```

It writes `backups/donoros-<date>-<time>.dump`, readable only by you, and checks that the file can be read back before it reports success. Pass a directory to write somewhere else.

A backup on the server it protects is lost with the server. Copy each one elsewhere. A restored installation also needs the same `APP_KEY` to read the secrets it has stored, such as webhook signing secrets, so keep a copy of `.env` too, but not beside the backups: a backup and the key together are all an intruder needs. A password manager is a good place for it.

A backup holds every donor's details and is not encrypted. Encrypt each one before it leaves the server, for example with GnuPG, which asks for a passphrase:

```sh
gpg --symmetric --cipher-algo AES256 backups/donoros-20270115-020000.dump
```

Copy the `.gpg` file elsewhere, and keep the passphrase where you keep `APP_KEY`. `gpg --decrypt` gives the backup back.

To back up every night and keep thirty days, run the script once by hand, which creates `backups/`, then add this to the crontab of the user who runs DonorOS, with your own path:

```cron
0 2 * * * cd /opt/donoros && scripts/backup.sh >> backups/backup.log 2>&1 && find backups -name 'donoros-*.dump' -mtime +30 -delete
```

### Restore

```sh
scripts/restore.sh backups/donoros-20270115-020000.dump
```

It asks you to confirm, stops DonorOS, saves the database as it is to `backups/`, and replaces it with the backup. The backup is restored into a database of its own first and takes the place of the current one only once it has been read to the end, so a damaged file changes nothing. DonorOS is then started again, and the database is brought up to the version of the code.

Restore a backup with the release that made it, or a newer one.

A reporting tool's role is not in a backup. If one reads DonorOS, run `docker compose run --rm migrate php artisan donoros:reporting-role` again after a restore, as [Reporting](reporting.md#the-reporting-role) says.

### Test a restore

A backup is proven only by restoring it. On another machine with Docker, do this once now and again from time to time:

```sh
git clone https://github.com/DonorOS/DonorOS.git donoros && cd donoros
# Copy your .env and a backup file here.
scripts/restore.sh donoros-20270115-020000.dump --yes
```

Then sign in at <http://localhost:8000> and check that your recent gifts are there. `docker compose down -v` removes the test when you are done.

### Upgrade

```sh
git pull
docker compose build --pull
docker compose pull postgres
docker compose stop app worker scheduler
scripts/backup.sh
docker compose up -d
```

The new release is built while the old one is still running. DonorOS is then stopped, so that nothing is written while the database changes, and backed up. The last command migrates the database and starts the new release. Expect under a minute of downtime.

`--pull` and `pull` fetch the latest build of what DonorOS runs on: Linux, PHP, the web server, and PostgreSQL 16. Without them Docker reuses the copy it already has, and a security fix to any of those never arrives. **Run the same steps once a month,** whether or not there is a new release of DonorOS.

After an upgrade from 1.1 or earlier, DonorOS compares the constituents already on file for duplicates, once. The worker does it in short jobs, starting when someone first opens Home or Data Health, and nothing has to be run by hand. Until it finishes, Data Health says that it is still comparing, and everything else works as usual.

The upgrade to 1.2 adds PostgreSQL's `pg_trgm` extension, which search uses, and the indexes that rely on it. The Compose stack's PostgreSQL has the extension, so nothing has to be done. The indexes are built while `migrate` runs, which adds about half a minute to the downtime for every ten million gifts on file. If `migrate` stops with a message about `pg_trgm`, nothing has changed: see [Running the image another way](#running-the-image-another-way).

From 1.7, `app`, `worker`, and `scheduler` connect to the database as `donoros_app`, a login that reads and writes records and owns nothing. `migrate` makes it during the upgrade, and nothing has to be done. [Keeping DonorOS secure](#keeping-donoros-secure) says how to give it a password of its own.

The upgrade to 1.2 also adds the views a reporting tool reads. No tool can read them until a role is made for it, as [Reporting](reporting.md) explains.

If `docker compose ps -a` shows that `migrate` did not exit with code 0, the new release has not started. Read why with `docker compose logs migrate`. To go back, check out the release you were running, run `docker compose build`, and restore the backup you just made.

To run a particular release in place of the latest code, check out its tag before building, such as `git checkout v1.0.0`.

### Before a large import

An import of a few thousand rows needs no preparation. [Migrating to DonorOS](migrating.md) covers what an import brings over and how it is checked. Before one of tens of thousands of rows, or a migration from another system:

1. **Make a backup.** Run `scripts/backup.sh`. An import adds records and removes none, and a posted gift is never deleted. The way back from an import that should not have been run is the backup made before it.
2. **Decide what your extensions should hear.** An imported constituent or gift is recorded as any other is, so each one raises its event. Outbound Webhooks would send a request for every one of them. The import's page names the extensions that are listening before anything is imported. To keep one quiet, pause what it sends in its own settings, or take its slug out of `DONOROS_ENABLED_EXTENSIONS`, run `docker compose up -d`, and put it back when the import has finished.
3. **Leave the worker running.** The check and the import are done by `worker` in short jobs, each of which queues the next. Closing the browser changes nothing. If the worker is restarted part of the way through, the run shows as stopped within a few minutes, and carrying it on picks up at the row it had reached. No row is imported twice.
4. **Give it time.** Each row is saved under the same rules as a record entered by hand, in a transaction of its own. A row late in a long import takes as long as the first, so the time an import takes grows in step with its rows. With one worker, as the Compose stack runs it, a file of 50,000 gifts takes about a quarter of an hour to check and import, and 10,000 constituents about six minutes. [Performance](performance.md#importing) gives the figures.
5. **Look at Data Health afterwards.** An import creates the records it is given. Two that look like one person are listed under likely duplicates, for a person to merge or to set aside.

An uploaded file holds up to 10 MB and 50,000 rows. Split a larger export into several files. Keep the rows of one gift in one file, and a refund in the same file as its gift or in a later one.

## 8. Recovery and troubleshooting

### No admin can sign in

A user who has forgotten their password asks for a reset link from the sign-in page. If no admin can sign in at all, create one from the server:

```sh
docker compose exec app php artisan donoros:admin
```

It asks for a name, an email address, and a password, and changes no other account.

### Finding out what is wrong

| Question | Command |
| --- | --- |
| Is everything running? | `docker compose ps -a` |
| What did the application report? | `docker compose logs app` |
| Why was an email or a bulk receipt run not done? | `docker compose logs worker` |
| Did the database migrate? | `docker compose logs migrate` |
| Can the application reach the database? | `curl -i http://localhost:8000/up` |
| Can an AI app reach DonorOS? | `curl -i https://donors.example.org/.well-known/oauth-protected-resource`, with your own address |

While `MAIL_MAILER` is `log`, messages are written to these logs and not sent. An invitation or a password reset link appears in the log of `worker`. Receipts are not emailed at all, and go to print.

A page that shows `http://` links or signs you out at once behind a proxy means the forwarded headers are not believed: check `APP_URL` and `TRUSTED_PROXIES` in section 3.

## Keeping DonorOS secure

DonorOS is built to be safe as it is installed: the stack listens only on the server itself, the database is not published, nothing runs as root, and no page of the workspace opens without sign-in. [SECURITY.md](../SECURITY.md) lists what it protects against and what it does not. The rest is yours, and this is the short list.

**Apply updates.** A security fix arrives as a new release, with an advisory that says what it fixes. DonorOS does not check for updates, because it sends nothing to anyone. On [the project's page on GitHub](https://github.com/DonorOS/DonorOS), choose **Watch**, then **Custom**, and tick **Releases** and **Security alerts**, so that you are emailed. Then follow [Upgrade](#upgrade). The same steps, run once a month, keep up to date what DonorOS runs on. Keep the server's own packages and Docker up to date as well.

**Serve it over HTTPS, under one name.** Section 3 sets `APP_URL` and a proxy. DonorOS then answers only under that name, sends its sign-in cookie over HTTPS only, and tells browsers to keep to HTTPS.

**Decide who can reach it.** Only your giving pages and your payment gateway's webhooks need to be open to the internet. If your team works from an office or over a VPN, have your proxy or firewall refuse everything else to other addresses. The public needs `/give`, `/webhooks`, and the files under `/build`, `/css`, `/js`, `/fonts`, and `/brand`. An AI app on the internet also needs `/mcp`, `/oauth`, and `/.well-known`.

**Give the running application a password of its own.** DonorOS reaches its database under two logins. `migrate` applies each release's changes as the owner. `app`, `worker`, and `scheduler` connect as `donoros_app`, which reads and writes records and can do nothing else: it cannot remove the rules that keep a posted gift from being changed, alter or empty a table, or read a file on the server. `migrate` makes that login and brings it back to exactly this each time it runs, so there is nothing to set up, and nothing to do after a restore. Until you choose otherwise the two logins share `DB_PASSWORD`. Set `DB_APP_PASSWORD` to a second password, made the same way, and run `docker compose up -d`: the containers that face the internet then hold no password of the owner's. `scripts/check-database-login.sh` checks a running stack: it says which login the application is connected as, and fails if that login could change a rule.

A command that changes the database's own rules runs as the owner, through `migrate`. The one you may meet is the reporting role's, in [Reporting](reporting.md).

**Look after accounts.** Give each person an account of their own, with the least role their work needs. A password is at least 12 characters, and ten wrong tries at one address close sign-in for that address for fifteen minutes. When someone leaves, deactivate them under **Settings**, **Team & Access**: they are signed out at once, and their AI connections are disconnected.

**Turn on two-step sign-in.** After a password, DonorOS asks for a six-digit code. Each person sets it up for their own account under **Sign-in security**, in the menu beside their name, with an authenticator app on their phone or, once [email is set up](#email), a code by email. An authenticator app is the stronger of the two, and comes with recovery codes to keep for the day a phone is lost. Under **Settings**, **Team & Access**, an admin sees who uses it, and **Two-step sign-in** asks it of everyone: nobody is signed out, and each person who has not set it up is asked to when they next open DonorOS. Until they have, the rest of the workspace stays closed to them, and so do their AI connections. Ten wrong codes for one account close its second step for an hour.

Someone who has lost their phone and their recovery codes asks an admin, who chooses **Turn off two-step sign-in** beside their name. They then sign in with their password and set it up again. An admin with no other admin to ask does the same from the server:

```sh
docker compose exec app php artisan donoros:two-step-off
```

**Set up email before you invite anyone.** While `MAIL_MAILER` is `log`, every message is written to the worker's log in full, a password reset link included.

**Protect what is on disk.** Turn on disk encryption with your hosting provider, or use an encrypted volume, since donor details are not encrypted inside the database. Encrypt each backup, as [Back up](#back-up) shows. Let only the account that runs DonorOS read its settings:

```sh
chmod 600 .env
```

Do the same for `.env.extensions` if you have one.

**Know what the logs hold.** Each container keeps at most 50 MB of log. A query that fails is logged without its values, and a webhook's body is never logged.

**Install only extensions you trust.** An extension runs with everything DonorOS can do, and its database migrations run as soon as it is installed, enabled or not. Read one you did not write before you add it. `donoros:extension:check` looks for writes to the core's tables. It does not make an extension safe.

**Keep the database to DonorOS.** Leave PostgreSQL unpublished, as the stack has it. A reporting tool connects as the read-only role that [Reporting](reporting.md) makes, never as DonorOS itself.

If you find a weakness in DonorOS, [SECURITY.md](../SECURITY.md) says how to report it privately.

## Running the image another way

The Compose stack is one way to run the image. On a platform that runs containers for you, give the image the same settings, with `DB_CONNECTION=pgsql` and your database's `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`. Run it three times:

| Process | Command |
| --- | --- |
| Web | the image's default command, serving HTTP on port 8080 |
| Worker | `php artisan queue:work --tries=3 --backoff=30 --timeout=60 --max-time=3600` |
| Scheduler | `php artisan schedule:work` |

On start, a container applies pending migrations and then caches its configuration. Set `AUTORUN_LARAVEL_MIGRATION=false` on the worker and the scheduler, so that only the web container migrates.

Run in a container of its own, PostgreSQL needs more shared memory than the 64 MB Docker gives a container by default, or a count over a large ledger fails. The Compose stack gives it 256 MB of shared memory with `shm_size`.

DonorOS needs PostgreSQL 16 or later with the `pg_trgm` extension, which lets a search find text inside a name or a number without reading every row. The extension is one of PostgreSQL's standard modules: the official Docker image has it, as do most managed PostgreSQL services. DonorOS adds it to its database when it migrates. If the user DonorOS connects as may not add an extension, the migration stops, says so, and changes nothing. Have the owner of the database run `CREATE EXTENSION pg_trgm;` in DonorOS's database, then start DonorOS again.

When the database is on another network, set `DB_DISABLE_PREPARES=true`. DonorOS then sends each query to PostgreSQL in one trip instead of three, and a page that runs many queries is answered sooner. The database still binds the values, so nothing else changes. With the database beside the application, as in the Compose stack, leave it off.

## Running a public demo

A public demo lets people try DonorOS on sample data without an account of their own. It is a separate installation with a database of its own. Never turn demo mode on where real records are kept: a demo lets anyone sign in, and it erases its database on a schedule.

```ini
DONOROS_DEMO_MODE=true
DONOROS_ENABLED_EXTENSIONS=webhooks
```

A demo erases and rebuilds its own database, which takes an owner's rights. On a demo, `migrate` gives the application's login those rights, which it has nowhere else.

Start the stack, then seed the sample data once:

```sh
docker compose up -d
docker compose exec app php artisan donoros:demo-reset --force
```

While demo mode is on:

- The sign-in page offers four accounts, one for each role, and signs a visitor in with no password. Those accounts cannot be given another role or password, or be deactivated.
- A notice at the top of the workspace and of every public page says that this is a demo and when its data resets.
- No email is sent. An invitation, a receipt, or a password reset link is held back, and the person who asked for it is told.
- Outbound Webhooks sends no request and looks up no host. A delivery is recorded as simulated.
- The giving pages use a demo gateway in place of Stripe. A donor is shown a page that asks for no card, and completing it records the gift.
- First-run setup is closed.
- AI connections are on and read-only, and an admin cannot change that or disconnect every visitor's connections. A connection keeps its name only when it is an AI app the demo knows. The AI Connections page shows sample activity.
- DonorOS writes an activity log for the demo's operator to standard error: one JSON line for each sign-in, page view, and action, and for each view of the sign-in page by someone who has not signed in. A line names the demo account and the page's route, or the component and the methods an action called, and groups one visitor's lines by a key drawn from their session. It holds no IP address, browser, typed value, name, email address, amount, or record. Each line's `channel` is `demo_activity`, so a log service such as Google Cloud Logging can filter on it.

`donoros:demo-reset` erases the database, applies the migrations, seeds the sample data, and clears the cache. It refuses to run unless `DONOROS_DEMO_MODE` is true, and it refuses a database whose accounts are not the demo's. The scheduler runs it every six hours, at 00:00, 06:00, 12:00, and 18:00 UTC. For a minute or two a visitor is shown a page that says the demo is being reset.

On a platform with no scheduler process, run `php artisan donoros:demo-reset --force` on the same schedule, `0 */6 * * *`, with the settings the web process has. On one with no worker process either, set `QUEUE_CONNECTION=sync`: a receipt run or an import is then done while the page waits.
