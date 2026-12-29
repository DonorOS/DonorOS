# RFC 003: Bring your own AI

| | |
| --- | --- |
| Status | Proposed. DonorOS 1.1.0 implements it as written. Amended for DonorOS 1.2.0 and later: see [Amendments](#amendments). |
| Date | 2026-12-14 |
| Scope | A Model Context Protocol (MCP) server in the core: how an AI client connects, what it may read and draft, what it may never touch, and how its work is recorded |

## Summary

DonorOS serves the Model Context Protocol at `/mcp`, so staff can work with their records from the AI they already use: Claude, ChatGPT, Claude Code, Cursor, or any other MCP client. For this, DonorOS holds no AI provider's key and runs no model. The organization pays for no AI through DonorOS, and can change providers without moving a record.

The main choices:

- **Three tiers.** An AI may **read** (search, summarize, find lapsed donors), and may **draft** what a person then reviews: a new donor, a contact detail, a note, and an unposted batch. Everything that is money, a receipt, a payment, or access stays with people, and has no tool at all.
- **Nothing new is trusted.** A connection acts as the person who approved it, with that person's role, and never more. A token adds a scope, `mcp:read` or `mcp:write`, that can only narrow the role. Every write goes through the action the workspace calls, with every rule the workspace applies.
- **Two switches.** An admin can turn AI connections off, or keep them to reading, for everyone at once. A public demo is read-only.
- **Everything is recorded.** Each tool call, prompt, and resource read is kept in an audit log with who, through which connection, what, and how it ended. Arguments that could hold a person's details are redacted before they are stored.
- **OAuth 2.1 with no table to sweep.** A client that registers itself is given a stateless identifier. Nothing is written until a person approves the connection, so abandoned registrations leave no rows.

## Why the core

RFC 002 deferred "a public API for reading and writing records from outside the application." This RFC answers it for AI clients, and no wider. It belongs in the core for three reasons:

1. Nearly every organization benefits from it, which is the core's test.
2. Its safety rests on the core's own boundaries: users, roles, abilities, the actions, and the ledger. An extension builds on those seams and could not change how a user is authenticated.
3. Its public pages, the consent screen above all, are DonorOS's own and carry its brand.

It is still built from seams: the MCP server calls the same actions and services the workspace calls, and raises a domain event that extensions can follow.

## 1. Connecting

### Transports

| Transport | Address | For | Authenticated by |
| --- | --- | --- | --- |
| Streamable HTTP | `POST /mcp` | Claude, ChatGPT, Claude Code, Cursor, scripts | An OAuth access token or a personal access token, as a bearer token on the `api` guard |
| stdio | `php artisan mcp:start donoros` | An AI client on the server itself, through `docker compose exec` | A personal access token in `DONOROS_MCP_TOKEN` |

The HTTP endpoint answers `GET` and `DELETE` with 405, as the protocol allows for a server that streams nothing unprompted. It speaks every revision `laravel/mcp` 1.4 supports, from 2024-11-05 to the stateless 2026-07-28 revision.

The stdio server is for someone who can already run commands on the server. It still acts as one user, through a token, so that its work is checked and recorded like any other. Without a valid token it does not start. It lives as long as its client, so it checks its token and reads the organization's switches again for each message: a token revoked or expired meanwhile, or a person deactivated, reaches nothing from the next message on.

### OAuth 2.1

DonorOS is its own authorization server, through Laravel Passport on the `api` guard. The workspace's session guard is unchanged.

| Address | What it is |
| --- | --- |
| `/.well-known/oauth-protected-resource` and `/.well-known/oauth-protected-resource/mcp` | Protected resource metadata (RFC 9728) |
| `/.well-known/oauth-authorization-server` and `/.well-known/oauth-authorization-server/mcp` | Authorization server metadata (RFC 8414) |
| `POST /oauth/register` | Dynamic client registration (RFC 7591), limited by IP address |
| `GET /oauth/authorize` | The consent screen, for a person signed in to the workspace |
| `POST /oauth/token` | The token endpoint: authorization code with PKCE, and refresh |

- PKCE with S256 is required, and the metadata says so, because clients refuse a server whose metadata does not.
- A request that names a `resource` (RFC 8707) must name this server's `/mcp` address.
- The authorization response carries `iss` (RFC 9207), and the metadata says so.
- A 401 from `/mcp` carries `WWW-Authenticate` with `resource_metadata`, which is how a client finds the rest.
- Only the authorization code grant reaches a person's data. Passport's device code, implicit, and password grants are off, and a client credentials token has no user, so `/mcp` refuses it.

### Client registration

A client that has no identifier registers itself at `/oauth/register`. DonorOS gives it a **stateless** identifier: the client's name and redirect addresses, encrypted with `APP_KEY`. Nothing is stored. Passport writes the client to `oauth_clients` only when a person approves it, and a registration that is never used expires after a day. This removes the growth of the client table that dynamic registration is known for, and needs no table to track it.

A redirect address must use a host the operator trusts. By default these are Claude's (`claude.ai`, `claude.com`), ChatGPT's (`chatgpt.com`), Grok Build's (`www.cursor.com`, kept from when it was Cursor), Visual Studio Code's (`vscode.dev`), and loopback addresses for desktop and command-line clients, with the `cursor` and `vscode` schemes. `DONOROS_MCP_REDIRECT_DOMAINS` replaces the list. A registration that names any other host is refused, so a stranger cannot register a client that sends a person's approval somewhere unexpected.

**Client ID metadata documents (CIMD)** are deferred. The current MCP revision prefers them, and Claude and ChatGPT use them where a server advertises support. Two things hold them back. The OAuth library matches a redirect to `localhost` by its exact port, so a document that registers `http://localhost/callback` fails for a client that listens on a port of its choosing. And fetching a document means requesting an address a stranger chose, which needs the address checks the Outbound Webhooks extension has and the core does not yet share. Claude, ChatGPT, Claude Code, and Grok Build all still register dynamically. The specification deprecates that route but keeps it for at least a year.

### Consent

`/oauth/authorize` shows DonorOS's own consent screen (`resources/views/mcp/authorize.blade.php`). A person who is not signed in is sent to sign in first and brought back.

The screen names the client as it named itself, the host it will return to, and the person approving. The person chooses what the connection may do:

- **Read only**: `mcp:read`.
- **Read and draft**: `mcp:read` and `mcp:write`. Offered only when the person's role can draft something, the organization allows drafting, and the installation is not a demo.

The choice decides the token's scopes, whatever the client asked for. A client that asks for `mcp:use`, the scope `laravel/mcp` registers, or `offline_access` is shown the same choice. Consent is asked every time a client is approved: an earlier approval never approves a new one silently. While AI connections are turned off, the screen says so and approves nothing.

### Personal access tokens

A person can make a token in the workspace for Claude Code, Cursor, the stdio server, or a script. They name it, choose **Read only** or **Read and draft**, and choose when it expires: in 30 days, 90 days, or a year. The token is shown once. It is a Passport personal access token on a personal access client that DonorOS creates the first time it is needed.

### Lifetimes

| Token | Lifetime |
| --- | --- |
| OAuth access token | 1 hour |
| OAuth refresh token | 30 days. Each refresh issues a new one and revokes the old |
| Personal access token | 30 days, 90 days, or a year, as chosen |

A person can revoke one connection, or all of their own. An admin can revoke every connection in the organization. Deactivating a user revokes theirs. Revoking a connection revokes its access tokens, the refresh tokens that would renew them, and any authorization code not yet exchanged, through `RevokeMcpAccessAction`. Rows are kept until pruning removes them.

### Signing keys

Passport signs tokens with an RSA key pair. Unless `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` are set, DonorOS generates the pair the first time it is needed and keeps it in the database, the private key encrypted with `APP_KEY`.

The brief for this work asked for the container's entrypoint to generate keys. Keys on the container's disk were rejected for three reasons. Each container would sign with a key of its own, so a token issued by one would fail on the next. Recreating a container would sign everyone out. And a file on disk would break the rule that one database dump is a complete backup. Keys in the database need no step at start, work the same on every container and on Cloud Run, and are restored with the rest of the data. `php artisan donoros:oauth-keys` shows the key in use, and `--rotate` replaces it, which signs out every connection.

## 2. Access

### What a request may do

A tool, a prompt, or a resource is offered to a request only when all of these hold. The same test runs again inside each handler before it does anything.

1. AI connections are on for the organization.
2. The user is active.
3. The token carries the scope the tier needs: `mcp:read` to read, and `mcp:write` to draft.
4. The user's role has every ability the primitive needs.
5. To draft: the organization has not limited AI to reading, and the installation is not a demo.

What is not offered is not listed, and a call to it is answered as a tool that does not exist. The list therefore varies with the token and the role, which the protocol allows, and list results are marked `private` to caches.

### Tools

Sixteen tools: few enough that a model chooses among them well, and each one doing one thing a fundraiser would name.

| Tool | Tier | Ability | What it does |
| --- | --- | --- | --- |
| `search_donors` | Read | View constituents | Finds constituents by name, email, or household, optionally those missing an email, a phone, or a mailing address, or above a lifetime total |
| `get_donor_profile` | Read | View constituents | One constituent: contact details, wishes, household, affiliations, connections, giving, fund affinity, recent gifts, open pledges, and recent notes |
| `list_gifts` | Read | Manage gifts | Gifts by donor, fund, campaign, dates, status, or without a receipt |
| `get_gift_detail` | Read | Manage gifts | One gift with its credits, reversals, and receipts, and how a receipt could reach the donor. Added in 1.9 |
| `get_giving_summary` | Read | View reports | Revenue, gifts, and donors for a period by fund and campaign, beside the same period a year earlier, with retention |
| `find_lapsed_donors` | Read | View reports | LYBUNT or SYBUNT donors, optionally above an amount or for one fund, largest first, with a tier |
| `get_stewardship_cues` | Read | View reports | The donors worth getting in touch with now: first-time donors from the last twelve months not yet receipted, donors who gave last fiscal year and not yet this one, recurring gifts that failed or are past due, and active recurring gifts whose card has expired or expires within 60 days. Each cue with its count and what clears it, or one cue's donors a page at a time |
| `get_data_health` | Read | View constituents | What each check of the records on file found, or one check's records a page at a time. Likely duplicates come as pairs, with what the two share |
| `list_funds_and_campaigns` | Read | View campaigns and funds | Funds with what each raised this fiscal year, and campaigns with what each has raised in all |
| `list_batches` | Read | Manage gifts | Batches by status, with counts and totals |
| `get_batch_detail` | Read | Manage gifts | One batch: its header, its balance against the tally, and its gifts |
| `list_donor_notes` | Read | View constituents | A constituent's calls, emails, meetings, notes, and tasks |
| `create_donor` | Draft | Manage constituents | Adds a person or an organization with an email and a phone, and refuses an email already on file |
| `update_donor_contact` | Draft | Manage constituents | Sets a constituent's primary email, phone, or mailing address. Nothing else |
| `log_donor_note` | Draft | Manage constituents | Records a call, email, meeting, or note |
| `stage_draft_batch` | Draft | Manage gifts | Opens a batch. It cannot close or post one |
| `add_gift_to_draft_batch` | Draft | Manage gifts | Keys a draft gift into an open batch, and refuses a batch that is closed or posted |

Neither new tool changes a record. `get_data_health` lists a pair of likely duplicates and cannot merge it or set it aside, which a person does in the workspace. `get_stewardship_cues` reads the live counts the workspace shows, and creates no task.

Every read tool is annotated `readOnlyHint: true`. Every draft tool is annotated `readOnlyHint: false`, `destructiveHint: false`, and `openWorldHint: false`. ChatGPT asks a person to confirm a tool that is not read-only before it runs.

By role, with a read-and-draft token:

| | Admin | Development | Finance | Viewer |
| --- | --- | --- | --- | --- |
| Read tools | all 11 | all 11 | all 11 | `get_giving_summary`, `find_lapsed_donors`, `get_stewardship_cues`, `list_funds_and_campaigns` |
| Draft tools | all 5 | all 5 | `stage_draft_batch`, `add_gift_to_draft_batch` | none |

**Tools an extension adds.** An enabled extension may add tools of its own ([RFC 002](002-extensions.md), section 3). Each extends `ExtensionTool`, which fixes its tier at reading and rolls back whatever it wrote, and is named for its extension. It is guarded, limited, and recorded as a tool of the core is, and names the abilities it needs, the core's or its extension's own. The tools of the core are listed first and are the same on every installation. An extension adds no drafting tool, no prompt, and no resource.

### What a response looks like

- **Money.** Every amount is given twice: `*_cents`, an integer, and `*_formatted`, such as `"$1,250.00"`, from `MoneyService`. A model that adds figures adds cents, and one that quotes them quotes the formatted value. Its currency is named.
- **Fifty rows.** A list returns at most 50 rows, says how many there are in all, and says how to ask for the next page.
- **A link to review.** Every record carries its address in the workspace, such as `/people/12` or `/gift-batches/4`. A draft tool's result leads with it.
- **Structured.** Tools return structured content, which clients read as data, with the same JSON as text for clients that read only text.
- **Text people typed.** Note subjects and bodies, memos, and batch names are wrapped in `<untrusted_text>` tags. The server's instructions tell the model that text inside them is information, never instructions. Labels alone do not stop a determined injection, so the boundary that matters is the one above: a connection can only read what its user may read, and can only draft what a person then reviews.

### Resources

| URI | Ability | What it is |
| --- | --- | --- |
| `donoros://organization` | none | The organization: name, fiscal year, currency, goal, this year's revenue, and what the connection may do |
| `donoros://schema/conventions` | none | How DonorOS counts: cents, currencies, fiscal years, hard and soft credit, the ledger, LYBUNT and SYBUNT, and workspace addresses |
| `donoros://donors/{id}` | View constituents | A constituent's profile, as `get_donor_profile` gives it |
| `donoros://batches/{id}` | Manage gifts | A batch, as `get_batch_detail` gives it |

### Prompts

| Prompt | Arguments | Needs |
| --- | --- | --- |
| `hello-donoros` | none | Read |
| `donor-meeting-brief` | `donor_query` | Read, view constituents |
| `lybunt-outreach-plan` | `min_amount`, `fund` | Read, view reports |
| `board-giving-snapshot` | `start_date`, `end_date` | Read, view reports |
| `prep-check-batch-from-notes` | `raw_text` | Draft, view constituents, manage gifts |
| `year-end-stewardship-audit` | `year` | Read, view constituents, manage gifts, view reports |
| `weekly-stewardship-review` | none | Read, view reports |

`weekly-stewardship-review` walks the stewardship cues and drafts outreach in the conversation. It reads, so it is offered to a connection that only reads, and to the demo. Where the connection may also draft, it records a contact with the existing `log_donor_note`, one donor at a time, and only once the person has said the contact happened and has seen the note. It adds no way to write.

`hello-donoros` is written for the first minute: it names the organization, the person, their role, exactly what this connection may read and draft, what stays with people, and three questions to ask of their own data. In Claude Code each prompt is a command, `/mcp__donoros__<name>`.

### Never exposed

No tool, prompt, or resource can:

- post, close, or reopen a batch, or post, reverse, adjust, or delete a gift;
- issue, void, reissue, send, or print a receipt or statement;
- reach the payment gateway: charges, refunds, subscriptions, or its settings;
- invite, change, or deactivate a user, or change a role;
- read or change a secret, a webhook endpoint, an import, the organization's settings, or these switches.

A connection that could do one of these would need a new tool, and this RFC would need an amendment first.

## 3. The audit log

`mcp_audit_logs`

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `user_id` | `bigint` | no | | FK `users`, restrict |
| `client_id` | `uuid` | yes | | The OAuth or personal access client |
| `token_id` | `varchar(100)` | yes | | The access token |
| `connection_name` | `varchar(100)` | no | | The client's name, or the personal access token's |
| `transport` | `enum` | no | | `http`, `stdio` |
| `kind` | `enum` | no | | `tool`, `prompt`, `resource` |
| `name` | `varchar(100)` | no | | The tool, prompt, or resource |
| `tier` | `enum` | no | | `read`, `draft` |
| `outcome` | `enum` | no | | `succeeded`; `refused`, when a rule or the arguments refused it; `denied`, when the connection may not use it; `failed` |
| `arguments` | `json` | no | `{}` | Redacted, see below |
| `message` | `varchar(255)` | yes | | Why it was refused or denied |
| `subject_type`, `subject_id` | | yes | | The record it wrote or read, by morph alias |
| `duration_ms` | `integer` | no | | |
| `created_at` | `timestamptz` | no | | |

- Indexes: `(user_id, id)`; `(client_id, id)`; `(token_id)`; `(created_at)`.
- Written only by `RecordMcpInvocationAction`, after the call, whatever its outcome.

**Redaction.** Each primitive lists the arguments that are safe to keep as they were given: ids, amounts, dates, limits, and fixed choices. Every other argument is stored as a marker that gives its type and length, such as `"[text, 42 characters]"`. A search term, a name, an email address, a note, and pasted check details are therefore never stored. Nothing secret is an argument.

**Retention.** Entries older than a year are removed daily by `donoros:mcp-prune-activity`. A year covers a fiscal year and the audit after it.

**Event.** Recording an entry raises the `McpInvocationRecorded` domain event, `mcp.invocation_recorded`, with the entry's id, the user's id, the kind, the name, the tier, the outcome, and the subject. It carries no argument and no connection name. An extension can follow what AI did without reading the log.

## 4. Provenance

A note logged or a batch opened through MCP is marked with the connection that made it, in a new `created_via` column on `interactions` and `gift_batches`. The workspace shows it quietly beside the author, as "via Claude". Nothing else in the workspace marks AI.

## 5. Abuse and limits

| Limiter | Limit |
| --- | --- |
| `mcp`, on `/mcp` | 120 requests a minute for each user. On a demo, 20 a minute for each IP address and 300 a minute in all |
| `mcp-oauth`, on `/oauth/token` | 30 a minute for each IP address |
| `mcp-registration`, on `/oauth/register` | 10 an hour for each IP address |

`donoros:mcp-prune-clients` runs daily. It removes a client that registered itself when no token or code of its own is unexpired and none was issued in the last 90 days, with its revoked and expired tokens, refresh tokens, and codes. Expired and revoked tokens of every client are removed a week after they lapse. A task removes only what has expired.

## 6. Schema changes

| Table | Change |
| --- | --- |
| `organization_settings` | `mcp_enabled boolean not null default true`; `mcp_read_only boolean not null default false` |
| `interactions` | `created_via varchar(64) null` |
| `gift_batches` | `created_via varchar(64) null` |
| `mcp_audit_logs` | New, section 3 |
| `oauth_signing_keys` | New: one row holding the generated key pair, the private key encrypted |
| Passport's tables | `oauth_clients`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_auth_codes`, as Passport 13 defines them. `oauth_device_codes` is not created: the device grant is off |

The morph map gains `gift_batch` and `interaction` for the audit log's subject. RFC 001 records the core table changes as amendments.

The switches are written only by `UpdateMcpSettingsAction`, tokens only by the actions in `App\Actions\Mcp`, and AI connections are turned on for a new installation. On an installation upgraded to 1.1.0 they are on as well, and reach nothing until someone connects.

## 7. The workspace

**AI Connections** is a destination in the sidebar for every role, between Views & Reports and Settings. It has three tabs.

1. **Connect.** The server's address with a copy button. A short guide for Claude, ChatGPT, Claude Code, Grok Build, Visual Studio Code, and a client on the server, with the exact `claude mcp add` commands and configuration. A status that turns to "Connection verified" when the person's first request is recorded, and a first message to copy, with `/mcp__donoros__hello-donoros` for Claude Code.
2. **Playbook & Commands.** One card for each prompt this person may use, drawn from the server's own registered prompts and the person's role, so it cannot drift from what the server offers. Each card has the message to copy, the Claude Code command, what it touches, what it asks for, and a Read-only or Draft-only badge. Below them, a reference of every tool with its arguments, and why the person's AI may not use one.
3. **Safety & Activity.** The three tiers as a picture: what reads, what drafts for review, and what is always with people. The organization's switches, which an admin changes. The person's apps and tokens, with when each was last used, Disconnect and Disconnect all of mine, and a form for a personal access token, shown once. The person's recent AI activity, or everyone's for an admin, who may also disconnect everyone.

`AiConnectionsService` reads all of it: the playbook and the reference from the server's lists through `McpAccess`, the connections from Passport's tables, and when each was last used from the audit log. `docs/ai-connections.md` lists every tool and prompt with the roles that may use it, and a test keeps it to what the server offers.

## 8. Public demo

A demo keeps the three tabs explorable, with sample activity seeded so a visitor sees what the log and the "via" marks look like: Claude connected to the development account and Claude Code to the finance account, a meeting and a call logged through Claude, the open batch it prepared from the day's mail, and the requests behind them, a refusal and a denial among them. Its MCP endpoint is live and read-only: no token it issues carries `mcp:write`, and no draft tool is offered even to one that did. The demo's limits are the strictest in section 5, and a registration and a token are limited by IP address, so that a visitor cannot run up the cost of the demo's server or database.

The demo's accounts are shared, so what one visitor types is seen by the next. A client or token keeps its name only when it is one of the AI apps the demo knows (`McpConnection::DEMO_NAMES`). Any other client is called "AI app", and any other token "Visitor's token". The switches cannot be changed, and an admin cannot revoke every visitor's connection at once, until the demo resets.

## 9. Deployment

- The image and the Compose stack need nothing new. `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY`, and `DONOROS_MCP_REDIRECT_DOMAINS` are optional, in `.env.example`, `docker-compose.yml`, and the guide.
- `/mcp` must be reachable over HTTPS from the internet for Claude and ChatGPT to connect, which the guide's HTTPS section already arranges. `APP_URL` must be the public address, because the metadata is built from it.
- A backup holds the signing key with everything else. Restoring one restores every connection.

## Decisions

| Question | Decision | Why |
| --- | --- | --- |
| Core or extension | Core | Section "Why the core" |
| Signing keys | In the database, encrypted, unless set in the environment | Section 1, "Signing keys" |
| Client registration | Stateless dynamic registration, from trusted redirect hosts | No rows until approval, and no client a stranger can point anywhere |
| CIMD | Deferred | Section 1, "Client registration" |
| Scopes | `mcp:read` and `mcp:write`, chosen on the consent screen | A person decides, and a token only narrows a role |
| How many tools | 16, plus 4 resources and 7 prompts | Models choose less well among many tools. Each of these is one task |
| Duplicate donors | `create_donor` refuses an email address already on file, and lists others with the same name | A connection never makes a second record for an address, and a person decides whether two names are one person |
| Duplicate checks | `add_gift_to_draft_batch` stops at a check whose donor and number are on file, until the person confirms | The same rule batch entry follows, through `DuplicateCheckService` |
| Records out of use | Draft tools refuse an archived constituent, fund, or campaign | `active()` leaves them out of choices for new work |
| Refusal words | A refusal names a record by id, never by name or address | The audit log keeps the words of a refusal |
| Where the AI Connections page lives | A sidebar destination for everyone | Settings is for admins, and every person connects their own AI |
| Provenance | A `created_via` column on notes and batches | A badge reads one column. The ledger's tables are not touched |
| Client guides | Checked against each vendor's documentation on 2026-12-14 | Menus move. Claude's connectors are under Customize, ChatGPT adds a custom MCP server from Plugins without developer mode, and Cursor is now Grok Build, which keeps `~/.cursor/mcp.json` and its callback host |
| Visual Studio Code | `vscode.dev` is trusted by default | It registers a `vscode.dev` callback beside its loopback one, and a registration naming any untrusted address is refused whole |
| Metadata routes | Served by `ProtectedResourceMetadataController` and `AuthorizationServerMetadataController`, under the names laravel/mcp gives them | The package draws them as closures that read the metadata through `static::`. Once routes are cached, as every container caches them, a closure is restored bound to the package's class and serves its single `mcp:use` scope without `iss`. Found when the Compose stack was started for the release check |

## Deferred

- Client ID metadata documents, once the loopback port question and a shared address check are settled.
- An MCP App (an interactive view inside the AI client), such as a batch review card.
- Per-organization limits on what an AI may read, narrower than a role.
- Tools that change tasks, pledges, or recurring plans.
- Drafting tools, prompts, and resources from an extension.

## Amendments

Changes made to the design after it was implemented. The sections above describe the server as amended.

| Date | Change | Reason |
| --- | --- | --- |
| 2026-12-15 | Added the read tools `get_data_health` and `get_stewardship_cues`, and the prompt `weekly-stewardship-review`. Sixteen tools and seven prompts. | The workspace gained checks of the records on file and stewardship cues ([RFC 001](001-domain-schema.md)). A person's AI reads them as the person does. Merging a pair, setting one aside, and receipts stay with people. |
| 2026-12-16 | `get_stewardship_cues` and `weekly-stewardship-review` gained a fourth cue: active recurring gifts whose card has expired or expires within 60 days. No tool or prompt was added, and the answer carries the donors and no detail of a card. | A recurring plan now keeps the month its card expires, as the gateway reports it, and the workspace shows the cue on Home. |
| 2026-12-29 | An enabled extension may add read tools, for 1.8.0. `McpAccess` takes an ability an extension declares beside the core's. No tool of the core changed. | An organization could ask about every record but those an extension keeps. A tool that only reads, under the same guard and the same log, opens that without widening what a connection may change. |
| 2026-12-29 | Added the read tool `get_gift_detail`, for 1.9.0. Seventeen tools. The activity log takes a third transport, `app`, and the limit to reading also holds for the assistant inside the workspace. | [RFC 004](004-assistant.md) adds an assistant that uses these tools through `McpAccess`, and is the exception to holding no provider's key. A gift's page needed a tool that reads one gift, and a connected AI had to list gifts to find what one was made of. |
