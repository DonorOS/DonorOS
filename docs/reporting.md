# Reporting

DonorOS keeps a set of views in its PostgreSQL database for reporting tools such as Metabase, Power BI, Tableau, Looker Studio, or Excel. A tool connects with a role of its own that can read those views and nothing else, so a board dashboard or a year-end analysis can be built where the people who build them already work. The workspace's own pages, under Views & Reports, need none of this.

This guide is for the admin who looks after the installation and for whoever builds the reports. [The self-hosting guide](self-hosting.md) covers the server.

The views need PostgreSQL, as every installation in production runs it. A development copy on SQLite has none.

## What the views follow

The views follow the rules the workspace's own figures follow, so a total in a report agrees with the same total in DonorOS.

- **Posted gifts only.** A gift still in a batch is a draft, and appears nowhere until its batch is posted.
- **Signed amounts.** A refund or a correction is an entry of its own with a negative amount, so a sum over any rows nets it out. A gift is never edited after it is posted.
- **Cents and decimals.** Every amount is given as a whole number of cents, such as `2500`, and as an exact decimal, such as `25.00`. Neither passes through a floating-point number.
- **Hard credit and soft credit apart.** The donor of a gift holds its hard credit, which is revenue. A soft credit recognizes someone else, such as a donor-advised fund's advisor or a spouse, and is never revenue: it has a view of its own. Do not add the two.
- **The fiscal year.** Each gift carries its calendar year and its fiscal year, which follows the month the organization's year starts in, set under Settings. A fiscal year is named by the calendar year it starts in: with a year starting in July, a gift of 15 March 2027 is in fiscal year `2026`, written `FY 2026–27` as the workspace writes it. "Current" means the fiscal year the database's date falls in.
- **Currencies.** Each gift keeps its own currency. Totals for a donor or a fund are in the organization's currency, and a campaign's in the campaign's. A gift in another currency is in `reporting_gifts` with its own code.
- **Nothing a report does not need.** The views hold no memo, check number, payment processor identifier, or anything of a card or bank account. Names and contact details are in one view that a role reads only when it is given it.

The views are always current: each query reads the records as they stand.

## The views

Join them by their ids: `constituent_id` to a donor, `fund_id` to a fund, and `campaign_id` to a campaign. Within a major version of DonorOS a view only gains columns, added at its end, so a report keeps working across upgrades. A column is never renamed, retyped, or removed before the next major version.

### `reporting_gifts`

One row for each posted entry of the ledger: each gift, and each reversal that takes back part or all of one.

| Column | Type | Holds |
| --- | --- | --- |
| `gift_id` | bigint | The entry's id. |
| `entry_type` | text | `gift`, or `reversal` for an entry that takes back part or all of a gift. |
| `reverses_gift_id` | bigint | For a reversal, the gift it takes back. |
| `reversal_reason` | text | For a reversal, why: `refund`, `chargeback`, `returned_payment`, or `entry_error`. |
| `constituent_id` | bigint | The donor, who holds the hard credit. |
| `gift_date` | date | The date of the gift, or of the reversal. |
| `calendar_year` | integer | The calendar year of `gift_date`. |
| `fiscal_year` | integer | The fiscal year of `gift_date`, named by the calendar year it starts in. |
| `fiscal_year_label` | text | The fiscal year as the workspace writes it: `2026`, or `FY 2026–27`. |
| `amount_cents` | bigint | The amount in cents. Negative for a reversal. |
| `amount` | numeric(20,2) | The amount as a decimal. |
| `tax_deductible_cents` | bigint | The part that is tax-deductible, in cents. Negative or zero for a reversal. |
| `tax_deductible_amount` | numeric(20,2) | The tax-deductible part as a decimal. |
| `currency` | character(3) | The ISO 4217 code, such as `USD`. |
| `payment_method` | text | `card`, `ach`, `check`, `cash`, `daf`, `stock`, `in_kind`, or `other`. |
| `is_anonymous` | boolean | Whether the donor asked that this gift not be credited to them in public. |
| `is_acknowledged` | boolean | For a gift, whether a receipt in force lists it, or it was acknowledged before it was imported. Empty for a reversal. |
| `pledge_id` | bigint | The pledge the gift pays, if any. |
| `recurring_plan_id` | bigint | The recurring plan the gift is an installment of, if any. |
| `giving_page_id` | bigint | The giving page the gift came through, if any. |
| `posted_at` | timestamp with time zone | When the entry was posted to the ledger. |

### `reporting_gift_designations`

One row for each designation: the part of a posted entry that goes to one fund, and to a campaign if it has one. A gift's designations total its amount, so revenue by fund or by campaign is summed here.

| Column | Type | Holds |
| --- | --- | --- |
| `designation_id` | bigint | The designation's id. |
| `gift_id` | bigint | The entry it belongs to. |
| `entry_type` | text | `gift` or `reversal`, as the entry's. |
| `constituent_id` | bigint | The entry's donor. |
| `gift_date` | date | The entry's date. |
| `calendar_year` | integer | The calendar year of `gift_date`. |
| `fiscal_year` | integer | The fiscal year of `gift_date`. |
| `fund_id` | bigint | The fund. |
| `campaign_id` | bigint | The campaign or appeal, if any. |
| `amount_cents` | bigint | The part of the entry, in cents. Negative for a reversal. |
| `amount` | numeric(20,2) | The part as a decimal. |
| `currency` | character(3) | The entry's currency. |

### `reporting_soft_credits`

One row for each soft credit on a posted entry. A reversal takes back its share of a gift's soft credits with negative amounts.

| Column | Type | Holds |
| --- | --- | --- |
| `soft_credit_id` | bigint | The soft credit's id. |
| `gift_id` | bigint | The entry it recognizes. |
| `constituent_id` | bigint | Who is recognized. |
| `hard_credit_constituent_id` | bigint | The entry's donor. |
| `type` | text | `daf_advisor`, `employer_match`, `household_member`, `peer_to_peer`, `tribute`, `solicitor`, or `other`. |
| `amount_cents` | bigint | The amount recognized, in cents. |
| `amount` | numeric(20,2) | The amount recognized as a decimal. |
| `currency` | character(3) | The entry's currency. |
| `gift_date` | date | The entry's date. |
| `calendar_year` | integer | The calendar year of `gift_date`. |
| `fiscal_year` | integer | The fiscal year of `gift_date`. |

### `reporting_donors`

One row for each constituent, a person or an organization, whether or not they have given. It holds no name or contact detail: those are in `reporting_donor_contacts`. Giving is hard credit in the organization's currency.

| Column | Type | Holds |
| --- | --- | --- |
| `constituent_id` | bigint | The constituent's id. |
| `type` | text | `individual` or `organization`. |
| `household_id` | bigint | A person's household. Empty for an organization. |
| `city` | text | The city of their mailing address: their own primary address, or their household's. |
| `region` | text | The state or region of that address. |
| `postal_code` | text | The postal code of that address. |
| `country` | character(2) | The ISO 3166 code of that address's country. |
| `is_deceased` | boolean | Whether they have died. |
| `do_not_email` | boolean | Whether they have asked not to be emailed. |
| `do_not_mail` | boolean | Whether they have asked not to be mailed. |
| `do_not_call` | boolean | Whether they have asked not to be called. |
| `is_anonymous_donor` | boolean | Whether they give anonymously. |
| `is_archived` | boolean | Whether the record has been archived. Archived records keep their giving. |
| `created_at` | timestamp with time zone | When the record was added. |
| `first_gift_date` | date | The date of their first gift that still stands. |
| `last_gift_date` | date | The date of their latest gift that still stands. |
| `gift_count` | bigint | The gifts that still stand: a gift that has been reversed in full is not counted. |
| `lifetime_cents` | bigint | Everything they have given, net of reversals, in cents. |
| `lifetime_amount` | numeric(20,2) | The same as a decimal. |
| `currency` | character(3) | The organization's currency, which the giving columns are in. |

### `reporting_donor_contacts`

One row for each constituent, with their name and the details used to reach them. A reporting role reads it only when it is set up with `--with-contacts`.

| Column | Type | Holds |
| --- | --- | --- |
| `constituent_id` | bigint | The constituent's id. |
| `display_name` | text | The name as the workspace shows it. |
| `sort_name` | text | The name as lists sort it, such as "Lovelace, Ada". |
| `first_name` | text | A person's first name. |
| `last_name` | text | A person's last name. |
| `organization_name` | text | An organization's name. |
| `email` | text | Their primary email address. |
| `phone` | text | Their primary phone number. |
| `address_line1` | text | Their mailing address: their own primary address, or their household's. |
| `address_line2` | text | The second line of that address. |
| `city` | text | The city of that address. |
| `region` | text | The state or region of that address. |
| `postal_code` | text | The postal code of that address. |
| `country` | character(2) | The ISO 3166 code of that address's country. |
| `is_deceased` | boolean | Whether they have died. |
| `do_not_email` | boolean | Whether they have asked not to be emailed. |
| `do_not_mail` | boolean | Whether they have asked not to be mailed. |
| `do_not_call` | boolean | Whether they have asked not to be called. |

Check the last four before using a list to reach anyone.

### `reporting_funds`

One row for each fund, with what it has raised in the organization's currency.

| Column | Type | Holds |
| --- | --- | --- |
| `fund_id` | bigint | The fund's id. |
| `name` | text | The fund's name. |
| `code` | text | Its short code. |
| `gl_code` | text | The general ledger account it posts to. |
| `restriction` | text | `unrestricted` or `restricted`. |
| `is_archived` | boolean | Whether it has been archived. |
| `currency` | character(3) | The organization's currency, which the totals are in. |
| `current_fiscal_year` | integer | The current fiscal year. |
| `lifetime_cents` | bigint | What it has raised, net of reversals, in cents. |
| `lifetime_amount` | numeric(20,2) | The same as a decimal. |
| `current_fiscal_year_cents` | bigint | What it has raised in the current fiscal year, in cents. |
| `current_fiscal_year_amount` | numeric(20,2) | The same as a decimal. |

### `reporting_campaigns`

One row for each campaign and appeal. What a campaign has raised includes its appeals at every level, as the workspace shows it, so do not add a campaign's total to its appeals'.

| Column | Type | Holds |
| --- | --- | --- |
| `campaign_id` | bigint | The campaign's id. |
| `parent_id` | bigint | The campaign it is an appeal of, if any. |
| `name` | text | Its name. |
| `code` | text | Its short code. |
| `starts_on` | date | The day it starts, if set. |
| `ends_on` | date | The day it ends, if set. |
| `goal_cents` | bigint | Its goal in cents, if set. |
| `goal_amount` | numeric(20,2) | Its goal as a decimal. |
| `is_archived` | boolean | Whether it has been archived. |
| `currency` | character(3) | Its currency, which the totals are in. |
| `current_fiscal_year` | integer | The current fiscal year. |
| `lifetime_cents` | bigint | What it and its appeals have raised, net of reversals, in cents. |
| `lifetime_amount` | numeric(20,2) | The same as a decimal. |
| `current_fiscal_year_cents` | bigint | What it and its appeals have raised in the current fiscal year, in cents. |
| `current_fiscal_year_amount` | numeric(20,2) | The same as a decimal. |

### `reporting_retention`

One row for each fiscal year from the first gift to the current year. A donor gave in a year when their gifts in it, net of reversals, come to more than zero.

| Column | Type | Holds |
| --- | --- | --- |
| `fiscal_year` | integer | The fiscal year. |
| `fiscal_year_label` | text | The fiscal year as the workspace writes it. |
| `donors` | bigint | The donors who gave in the year. |
| `previous_donors` | bigint | The donors who gave in the year before. |
| `retained_donors` | bigint | The donors who gave in both. |
| `new_donors` | bigint | The donors who gave in the year and never before it. |
| `reactivated_donors` | bigint | The donors who gave in the year and in some earlier year, but not the year before. |
| `lapsed_donors` | bigint | The donors who gave in the year before and not in this one. |
| `retention_rate` | numeric | The share of the year before's donors who gave again, from 0 to 1, to four places. Empty when nobody gave the year before. |

## The reporting role

A reporting tool signs in to PostgreSQL as a role of its own. Create it on the server:

```sh
docker compose run --rm migrate php artisan donoros:reporting-role
```

The command runs in `migrate`, which connects as the owner of the database. The running application's own login cannot make a role.

It asks for a password of at least 16 characters, which you then give the reporting tool. The password is not shown, and the server receives only the SCRAM verifier PostgreSQL keeps in its place. The role is named `donoros_reporting` unless you name another, as in `donoros:reporting-role board_reports`.

The role:

- reads the views above and nothing else, and cannot change anything;
- reads `reporting_donor_contacts` only when the command is run with `--with-contacts`;
- holds at most five connections, and a query that runs for more than two minutes is stopped, so a report cannot slow the workspace.

Run the command again at any time. It brings the role back to these rules, and asks for a new password, which you may leave empty to keep the one it has. Run it without `--with-contacts` to take the contact details away. To remove the role, run it with `--revoke`.

**After a restore,** run the command again. A backup holds the views, but a role belongs to the database server rather than to the database, so neither the role nor what it may read is in the backup.

**A database you do not manage,** such as a hosted PostgreSQL, may not let DonorOS's own user create roles. Run the command with `--sql` to print the statements instead, have the owner of the database run them, and set the role's password in `psql` with `\password donoros_reporting`.

## Connecting a reporting tool

The tool connects to PostgreSQL, not to DonorOS's web address. In the Compose stack PostgreSQL is reachable only by the other containers, so choose one of the ways below. Each adds a `docker-compose.override.yml` beside `docker-compose.yml`, which Compose reads with it, so the file DonorOS ships stays as it is. If you already have an override file, add the lines to it. Then run `docker compose up -d`.

Whichever way you choose, the tool connects to the database `donoros` as `donoros_reporting`, with the password you chose.

### A tool on the same server

A tool that runs as a container beside DonorOS reaches PostgreSQL over the stack's own network, and nothing new is opened to the outside. This runs Metabase, which keeps its own settings in a volume and listens only on the server itself, on port 3000:

```yaml
services:
  metabase:
    image: metabase/metabase:v0.66.1
    restart: unless-stopped
    ports:
      - "127.0.0.1:3000:3000"
    environment:
      MB_DB_FILE: /metabase-data/metabase.db
    volumes:
      - metabase:/metabase-data
    depends_on:
      - postgres

volumes:
  metabase:
```

Reach it as you reach DonorOS, through your HTTPS proxy or an SSH tunnel, and add a PostgreSQL database with the host `postgres` and the port `5432`.

### A tool on your own computer, through SSH

A desktop tool such as Power BI Desktop, Tableau, or Excel can reach the database through an SSH tunnel, if you can sign in to the server with SSH. Publish PostgreSQL's port to the server itself only:

```yaml
services:
  postgres:
    ports:
      - "127.0.0.1:5432:5432"
```

Then, on your computer, open the tunnel and leave it running while the tool is connected:

```sh
ssh -N -L 5433:127.0.0.1:5432 you@your-server
```

Connect the tool to the host `localhost` and the port `5433`.

### A hosted tool, over the internet

A hosted service such as Looker Studio or Power BI's online service connects from its own servers, so PostgreSQL must listen beyond your server, and should take that connection only over TLS. This publishes the port, turns on TLS with a certificate for the server's name, and lets the reporting role in only over TLS while DonorOS's own user stays on the stack's network.

Put the certificate and its key in `postgres-tls/` beside `docker-compose.yml`. PostgreSQL in the image runs as the user with id 70, and refuses a key that others can read:

```sh
sudo chown root:70 postgres-tls/server.key && sudo chmod 640 postgres-tls/server.key
```

Write `postgres-tls/pg_hba.conf`, which decides who may connect from where:

```text
local    all      all                         trust
host     all      donoros            samenet  scram-sha-256
hostssl  donoros  donoros_reporting  all      scram-sha-256
host     all      all                all      reject
```

Then the override:

```yaml
services:
  postgres:
    command:
      - postgres
      - -c
      - ssl=on
      - -c
      - ssl_cert_file=/etc/postgresql/tls/server.crt
      - -c
      - ssl_key_file=/etc/postgresql/tls/server.key
      - -c
      - hba_file=/etc/postgresql/tls/pg_hba.conf
    volumes:
      - ./postgres-tls:/etc/postgresql/tls:ro
    ports:
      - "5432:5432"
```

Connect the tool to your server's name and the port `5432`, with SSL required. Docker publishes the port past most host firewalls: if the service lists the addresses it connects from, allow only those in your provider's firewall. Renew the certificate before it expires, and run `docker compose restart postgres` after.
