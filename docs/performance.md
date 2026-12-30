# Performance

How DonorOS answers with a large organization's records on file, what was changed to make it so, and how to measure it again. Every figure here was measured with the two commands DonorOS ships for the purpose, on the machine described below.

## The machine and the database

- A laptop with 4 processor cores (8 threads), 31 GB of memory, and an NVMe solid-state disk.
- PostgreSQL 16 in the image the Compose stack runs, `postgres:16-alpine`, with its default settings: 128 MB of shared buffers and 4 MB of memory for each sort. Every write was made durable, and autovacuum was on, as in production.
- The application ran on the same machine and reached PostgreSQL through a published port.

A server with less memory holds less of the database in memory, and a large ledger is read from disk more often. The figures are a guide to the shape of the work, not a promise for other hardware.

## The data

`php artisan donoros:benchmark-seed` writes a synthetic nonprofit into an empty database. Three presets give its size:

| Preset | Constituents | Gifts |
| --- | ---: | ---: |
| `small` | 10,000 | 50,000 |
| `medium` | 100,000 | 1,000,000 |
| `large` | 1,000,000 | 10,000,000 |

Each covers eight years of giving to the day it is seeded. Constituents are people in households of one to four, with about one in twenty an organization. About three in five give, most a little and a few a great deal, and more in December. About one gift in eighty is refunded in part or in full. Some give monthly, some have pledged, some are deceased or archived, a few hundred in every hundred thousand are planted duplicates, and about three in a hundred have no way to be reached. Most gifts are receipted, and the receipts and year-end statements are on file. About one adult in seven has a role at an organization, and about one household in ten a connection to someone in another. Names and addresses are made up, and every email address is at `example.com`, `example.net`, or `example.org`, which can never receive mail.

The seeder copies rows in bulk and raises no event, so no extension hears of them. It still inserts each gift as a draft and posts it by update, so PostgreSQL's ledger triggers check every gift's designations.

| Preset | Seeded in | Database | Write-ahead log written |
| --- | ---: | ---: | ---: |
| `small` | 18 seconds | 95 MB | 221 MB |
| `medium` | 4.6 minutes | 957 MB | 3.1 GB |
| `large` | 69 minutes | 9.7 GB | 64 GB |

PostgreSQL recycles its write-ahead log as it goes, and kept about 1 GB of it on disk. The large preset needs about 12 GB of free disk in all.

## What is measured

`php artisan donoros:benchmark-run` signs in as the first active admin and opens each page as a browser would. A page is opened inside the process, through the whole of the application's handling of a request but no network. It runs each scenario once to warm up and then five times, and reports the median time, the 95th percentile, and the number of queries. `--explain` adds PostgreSQL's plan for the slowest queries of each.

The scenarios are Home and each part of it, People & Households by name, by lifetime giving, and searched, the gift ledger and its filters, Views & Reports and each pinned view and the count on its card, the profiles of the donor with the most gifts, the organization with the most people, and the person with the most connections, Duplicates, Data Health, the Receipts tab and what it counts as waiting, search in the top bar for an email address, a surname, three letters, and two, the donor picker searched for a surname and for two letters, Campaigns and Funds and what each has raised, the export of All Active Donors, lapsed donors over MCP, what the dialog shows before a receipt run starts and the first page of the run that lists a year's statements, and on PostgreSQL the queries a reporting tool sends to [the reporting views](reporting.md). `donoros:benchmark-run --list` names them all.

## Before and after

The median of five runs, after one to warm up. "Did not finish" is a query stopped after thirty seconds. Before the changes below, only the medium preset was measured.

| Scenario | 1,000,000 gifts, before | 1,000,000 gifts, after | 10,000,000 gifts, after |
| --- | ---: | ---: | ---: |
| Home | did not finish | 0.82 s | 10.9 s |
| Home's figures | did not finish | 0.60 s | 9.3 s |
| Views & Reports | did not finish | 45 ms | 46 ms |
| Unacknowledged Gifts | did not finish | 0.43 s | 5.0 s |
| First-Time Donors | did not finish | 1.5 s | 16 s |
| The gift ledger, unacknowledged only | did not finish | 0.61 s | 7.6 s |
| Search in the top bar | 0.86 s | 5 ms | 0.17 s |
| People & Households, searched | 0.35 s | 60 ms | 0.15 s |
| People & Households, by name | 67 ms | 70 ms | 0.19 s |
| The gift ledger | 0.10 s | 99 ms | 0.33 s |
| The profile of the donor with the most gifts | 79 ms | 76 ms | 0.17 s |
| Open Pledges | 84 ms, 31 queries | 69 ms, 7 queries | 62 ms, 7 queries |
| LYBUNT | 1.2 s | 1.2 s | 13 s |
| Duplicates | 1.1 s | 1.1 s | 18 s |
| Data Health | 1.1 s | 1.1 s | 13 s |
| Who would be sent last year's statements | 11 s | 5.9 s | 67 s |

The small preset answers every scenario but the statements check in under 0.2 seconds, and that one in 0.5.

Several of the slowest rows have changed since this table was measured: see [Pages that wait for no count](#pages-that-wait-for-no-count-and-short-searches).

## What changed

Each change was made with PostgreSQL's plan for the query before and after it, at a million gifts, and checked again at ten million.

- **Gifts no receipt lists.** The unacknowledged count on Home, its view, the Gifts list's filter, and the first-time donors cue compared every gift with the list of every receipted gift, `NOT IN` a subquery. Once that list outgrew the memory a query may use, PostgreSQL compared it row by row, and the plan's estimate came to 33.6 billion. The count did not finish in thirty seconds. It is now `NOT EXISTS`, which PostgreSQL answers with an anti-join: 0.4 seconds.
- **Gifts that still stand.** A gift reversed in full counts nowhere. Whether a gift still stands is answered from a small partial index of posted reversals and their amounts, without reading the ledger again.
- **Retention on Home** worked out, for every donor in every year, whether they were new, which Home never shows. It now reads only the two fiscal years it compares.
- **Search.** Search in the top bar, and the People list's search, looked for a word in names, email addresses, check numbers, payment ids, receipt numbers, and other systems' ids by joining those tables and testing each with `OR`, which no index can serve, and read every row: 0.9 seconds at a million gifts. Each is now looked up apart, through a trigram index on its lower-case text, and the ids are put together: 5 milliseconds. This is what needs `pg_trgm`.
- **Counts that wait for no one.** Home's cues and data health, and the count on each card under Views & Reports, are counted after the page is drawn, each in a deferred component.
- **Home's queue.** Home draws the stewardship queue 25 rows at a time, with a button for more. At a million constituents the queue held ten thousand rows, and drawing every one took 14 seconds.
- **Open Pledges** reads the balance of a page of pledges in one query, where it read each pledge's apart.
- **Statements.** The check of who would be sent a year's statements holds a thousand donors in memory at a time, not the year's, and no longer compares each donor with every statement issued.
- **No query in a loop.** In local development and in tests, reading a relation that was not loaded fails, so that a page cannot quietly run a query for each row. `tests/Feature/Performance/QueryCountTest.php` holds Home, the two main lists, each pinned view, and a profile to as many queries with 50 rows as with 5.
- **Shared memory.** At a million constituents, a data health check that PostgreSQL works on with several processes needed more than the 64 MB of shared memory Docker gives a container by default, and Data Health could not open. The Compose stack gives PostgreSQL 256 MB.

The ledger's filters by status and payment method were measured for an index and need none: the ledger is read in date order from the index on the date, filtered or not.

## Home's counts

Beside its figures and the stewardship queue, Home counts the four stewardship cues under Worth a look and the seven checks under Data health. Each counts over the whole ledger or every constituent. They are counted a moment after the page is drawn, in components of their own, so the page does not wait for them, and the counts stay live.

| Count | 1,000,000 gifts | 10,000,000 gifts |
| --- | ---: | ---: |
| First-time donors to thank | 0.63 s | 7.6 s |
| Lapsed donors | 0.47 s | 6.0 s |
| Recurring gifts that need attention | 0.3 ms | 0.4 ms |
| Cards that expire soon | 0.3 ms | 0.8 ms |
| Likely duplicates | 0.28 s | 5.1 s |
| Cannot be sent a receipt | 0.21 s | 2.5 s |
| Deceased with open items | 0.17 s | 0.31 s |
| No way to reach | 39 ms | 0.59 s |
| Incomplete name | 17 ms | 0.13 s |
| Dormant | 0.32 s | 4.0 s |

## People, organizations, and connections

A profile lists eight of a constituent's roles or people and eight of their connections, and counts the rest, so a profile with thousands of either opens as quickly as any other. Measured at 1,000,000 gifts for 1.9, on the same laptop while it was busy with other work, so that the times compare with one another and not with the tables above:

| Scenario | Median | Queries |
| --- | ---: | ---: |
| The profile of the donor with the most gifts | 0.19 s | 34 |
| The profile of the organization with the most people, 2,664 | 94 ms | 28 |
| The profile of the person with the most connections, 598 | 0.11 s | 33 |
| Household role not set, counted, with none to find | 3 ms | 1 |
| Household role not set, counted, with all 57,155 households imported and no spouse's role set | 0.11 s | 1 |

## Exports, statement runs, search, and Campaigns & Funds

A pass through the workspace with the large preset on file, for 1.9, found four places that did not hold up at that size. Each was measured before and after its change at 10,000,000 gifts and 1,000,000 constituents, on the same laptop while it was busy with other work, so that the times compare with one another and not with the tables above.

| Work | Before | After |
| --- | ---: | ---: |
| All Active Donors exported, 413,825 rows | did not finish | 39 s |
| A year's statements run listing its recipients, 304,847 donors | one job of 60 to 75 s | three jobs, none over 30 s |
| Search in the top bar for three letters | 2.1 s | 1.2 s |
| Search in the top bar for a surname 5,108 people share | 0.20 s | 0.15 s |
| Campaigns, 36 of them | 9.7 s | 43 ms, and 3.0 s for what each has raised |
| Funds | 8.2 s | 52 ms, and 8.1 s for what each has raised |

- **Exports.** An export read its list 200 rows at a time, and ran the list's whole query again for each 200: 38 seconds for every thousand rows of All Active Donors. It then built the file in memory before sending it. An export now reads its query once, through a cursor on PostgreSQL, holds 500 rows at a time, and is streamed as it is read: 56 MB of memory at its peak, whatever the length. Major Donors, 92,628 rows, takes 16 seconds, and Unacknowledged Gifts, 1,064,094 rows, about two and a half minutes. An export is allowed fifteen minutes.
- **The date of a donor's last gift**, a column of four views and their exports, asked which gifts stand across the whole ledger for each donor: 3.4 milliseconds a donor. Asked of one donor's gifts, it takes 0.8 milliseconds for 200 donors.
- **Statement runs.** A run listed everyone it would write to in its first job, which reads every donor of the year. That took 60 to 75 seconds, and a job that passes 75 fails its run. A run now lists for 30 seconds, saves where it stands, and queues the next job, and issues nothing until the list is whole.
- **Search.** A word of three or four letters is in many names, and PostgreSQL took the gifts of everyone it names for a large part of the ledger and read the ledger to find them. It is now handed their ids and looks each one up. "Lee", in 4,993 names with 50,213 gifts, went from 2.1 seconds to 0.5 for that query.
- **Campaigns and Funds.** Each page summed the ledger before it drew its table, once for each campaign on the page. The table is now drawn first, the page asks for the amounts once it is shown, and what the campaigns have raised is one query.

## Reporting views

A reporting tool reads [the reporting views](reporting.md). They are not stored: each query reads the ledger as it stands. Five queries such a tool sends, as the `reporting.*` scenarios:

| Query | 1,000,000 gifts | 10,000,000 gifts |
| --- | ---: | ---: |
| Revenue by fiscal year, from `reporting_gifts` | 0.49 s | 4.5 s |
| The fifty donors who have given most, from `reporting_donors` | 0.67 s | 11 s |
| Every fund with its totals, from `reporting_funds` | 1.0 s | 9.9 s |
| Every campaign with its totals, from `reporting_campaigns` | 0.89 s | 13 s |
| Retention for every fiscal year, from `reporting_retention` | 1.5 s | 20 s |

Each is well within the two minutes the reporting role allows a query. At both sizes, the gifts, the designations, and every donor's lifetime giving each come to the ledger's total to the cent. A copy of the views refreshed each night would answer at once, with figures a day old. At these times it is not needed.

## Importing

An import is checked and then imported by the worker, one row at a time in a transaction of its own, through the same actions as a record entered by hand. A sample of 10,000 constituents and then 50,000 gifts was uploaded, checked, and imported through the database queue with one worker, as the Compose stack runs it, into a database that held a handful of records:

| Rows | Checked | Imported |
| --- | ---: | ---: |
| 10,000 constituents | 72 s, 138 a second | 278 s, 36 a second |
| 50,000 gifts | 287 s, 174 a second | 531 s, 94 a second |

The gifts imported came to the file's total to the cent. A slice of rows takes as long late in a run as early in it, so the time grows in step with the rows: 500,000 gifts would take about 48 minutes to check and an hour and a half to import, uploaded as ten files of 50,000. Each imported gift raises its event, as any gift does: an extension that listens hears every one, as [Before a large import](self-hosting.md#before-a-large-import) explains.

## Pages that wait for no count, and short searches

A second pass at the large preset, for 1.9.2, took up what the first had left slow. Each scenario was measured on the release before and then on the change, one after the other, at 10,000,000 gifts and 1,000,000 constituents: the median of three runs, on the same laptop while it was busy with other work. The times compare with one another, and run higher than the first table's would.

| Scenario | Before | After |
| --- | ---: | ---: |
| Home | 17.5 s | 1.8 s, and 15 s for its figures |
| Data Health | 16.0 s | 51 ms, and each check's count as it is ready |
| The Receipts tab | counted on every refresh | 52 ms, and 7.8 s for what is waiting |
| The dialog before a year's statements are run | more than a minute | 2.8 s |
| Duplicates | 26 s | 6.0 s |
| LYBUNT | 20.7 s | 6.5 s |
| The count on LYBUNT's card | 9.1 s | 4.2 s |
| Lapsed donors, counted on Home | 9.8 s | 4.1 s |
| Lapsed donors over MCP | 15.5 s | 5.9 s |
| The gift ledger, unacknowledged only | 7.6 s | 0.12 s |
| Unacknowledged Gifts | 5.3 s | 0.10 s, and 5 s for its count |
| First-Time Donors | 25 s | 12 s |
| All Active Donors | 10.0 s | 6.9 s |
| Major Donors | 6.0 s | 3.7 s |
| Search in the top bar for two letters | 8.4 s | 1.5 s |
| The donor picker, searched for two letters | 1.7 s | 0.37 s |

- **Home, the Receipts tab, and Data Health** each worked out a figure over the whole ledger before drawing anything. Home's four figures, the two counts on the Receipts tab, and each check on Data Health are now components of their own, counted once the page is drawn. The Receipts tab counted again every few seconds while a run was under way, and now counts when a run starts and when the last one ends.
- **A list that does not count itself.** A table counts its rows to say "1 to 25 of 1,064,094", and for a pinned view or the ledger's acknowledged filter that count reads the whole ledger: it was most of the time of the page. These tables now read the page of rows and one more, to know whether another page follows. A pinned view's count arrives above its table a moment later, as it does on the view's card.
- **Before a receipt run.** The dialog that starts a run loaded every recipient to say how many would be emailed, printed, or held back: for a year's statements, 340,000 donors inside one request. It now breaks a run down only up to 5,000 gifts or donors. For a larger run it says so, and the run counts how each receipt went out as it works, as it always has.
- **Duplicates** found every pair four times: for the page of rows, for the count of that page's tab, and for the count of each of the two tabs. One pass now gives the rows and both counts.
- **LYBUNT and lapsed donors** worked out, for every donor of last year, which of their gifts still stand and the date of the last one. They now add up each donor's entries, which net a reversal out, and look up the date of the last gift only for the rows a page shows.
- **One or two letters.** A trigram index cannot narrow a word shorter than three letters, and most names hold any two. Search gathered every constituent or gift that holds them, most of the file, before it chose the few it shows. For a word that short it now reads the list in its order and stops when the page is full. A word of three letters is searched as before, and takes about 2 seconds in the top bar.

The count of likely duplicates on its own did not change: 6 seconds before and after.

## Upgrading

The upgrade to 1.2 adds `pg_trgm` and builds eight trigram indexes and the index of posted reversals while `migrate` runs. On ten million gifts and a million constituents they took 34 seconds to build and take 340 MB of disk. On a million gifts, about 3 seconds and 40 MB.

After an upgrade, the worker compares the constituents already on file for duplicates once, in short jobs. Data Health says it is still comparing until it has finished.

## What is still slow

At a million gifts, every page measured opens in under two seconds, and most in a fraction of one. At ten million, no page waits for a figure over the whole ledger before it is drawn, and the figures themselves take seconds and grow with the ledger:

- **Home's figures** take about 9 seconds to arrive. They count the gifts still to be acknowledged and compare this year's donors with last year's.
- **The count of gifts waiting for a receipt**, on the Receipts tab and above Unacknowledged Gifts, takes 5 to 8 seconds to arrive.
- **First-Time Donors** takes about 12 seconds, **All Active Donors** and **LYBUNT** 6 to 7, and **Major Donors** 4. Each works out every donor's giving before it can choose the page's rows.
- **People & Households sorted by lifetime giving** takes 4 seconds, for the same reason.
- **Duplicates** takes 6 seconds, to find every pair before it shows the first. On Data Health, the counts of likely duplicates and of dormant donors take 4 to 6 seconds to arrive.
- **What each fund has raised** takes 8 seconds, and **what each campaign has raised** 3. Both arrive after their page is drawn.
- **The dialog before a year's statements are run** takes about 3 seconds to open.
- **Search in the top bar** takes about 1.5 seconds for one or two letters, and about 2 for three.

What remains is the time it takes to add up the ledger. The candidates for it are a total kept beside each donor and updated as gifts are posted, or a count made once a night. Either would be a change to how DonorOS keeps its figures, and starts with a design.

## Measuring again

Use a database that holds nothing else, on a server that is not in production. Both commands refuse production and a public demo, and the seeder refuses a database that already holds a constituent or a gift. The seeder sets each table's id sequence and gathers fresh statistics, so it connects as the owner of the database. In the Compose stack that is the `migrate` service: `docker compose run --rm migrate php artisan donoros:benchmark-seed`.

```sh
php artisan migrate --force
php artisan donoros:benchmark-seed --preset=medium
php artisan donoros:benchmark-run --json=medium.json
```

`--preset` takes `small`, `medium`, or `large`, or set `--constituents`, `--gifts`, and `--years` yourself. The same `--seed` on the same day seeds the same records. Name scenarios to measure only those, such as `donoros:benchmark-run home view.*`, and add `--explain` to see the plans, and `--timeout=30` to stop any query that runs longer than thirty seconds.

A page or count added to the workspace gets a scenario in `BenchmarkScenarios`, and a change to a query that grows with the ledger is measured at the large preset, with its plan, before and after.
