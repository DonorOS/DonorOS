# AI connections

DonorOS has an AI connection built in. Each person can connect the AI they already use, such as Claude or ChatGPT, and ask it about donors, gifts, and giving in plain language. Their AI signs in as them, can do only what their role allows, and never posts, receipts, or charges. DonorOS adds no charge for AI, and needs no separate key: each person uses their own AI app and plan.

DonorOS speaks the [Model Context Protocol](https://modelcontextprotocol.io) (MCP), an open standard that many AI apps support. DonorOS can also have [an assistant of its own](assistant.md) beside your work, which an organization turns on separately.

This guide is for the people who connect, and for the admin who looks after the installation. [The self-hosting guide](self-hosting.md) covers what the server needs, and [RFC 003](rfcs/003-mcp-byoai.md) the design.

## What an AI connection can do

Every request is checked against three tiers.

| Tier | What it covers |
| --- | --- |
| **Read** | Looks up donors, gifts, batches, funds, and reports, within the person's role. Changes nothing. |
| **Draft for review** | Adds a donor, updates contact details, logs a note, or keys gifts into an unposted batch. Each answer carries a link for a person to review the result in DonorOS. |
| **Always with people** | Never offered to an AI connection, whatever its role or token: closing and posting gift batches; changing, reversing, or adjusting a posted gift; issuing, voiding, or sending receipts and statements; charges, recurring plans, and refunds; users, roles, and access; and settings, payment gateway keys, and webhook secrets. |

A posted gift is written only by a person. Drafted gifts stay drafts, count in no total, and reach the ledger only when someone posts their batch in DonorOS.

A note or a batch drafted through a connection is marked quietly in the workspace with the connection's name, as "via Claude".

## Connecting

Open **AI Connections** in the sidebar. The **Connect** tab has the server address to copy, a short guide for each app, and a first message to try. The address is your DonorOS address followed by `/mcp`, such as `https://donors.example.org/mcp`.

The first time an app connects, DonorOS asks you to sign in and approve it, and to choose what it may do:

- **Read only.** The app reads and changes nothing.
- **Read and draft.** The app may also draft, within your role. It is offered only when your role can draft something and the organization allows drafting.

Your choice decides what the connection may do, whatever the app asked for. The Connect tab shows "Connection verified" once your AI has reached DonorOS.

### Claude

1. In Claude, open **Customize**, then **Connectors**. Choose **Add**, then **Add custom connector**.
2. Name it DonorOS and paste the server address. Keep the sign-in setting Claude detects.
3. Choose **Add**, then **Connect**, and approve Claude in DonorOS.
4. In a chat, turn DonorOS on from the tools menu.

On a Team or Enterprise plan, an owner adds the connector under Organization settings first, and each person then connects it with their own account. A connector added on the web also appears in Claude's desktop and mobile apps.

### ChatGPT

1. In ChatGPT on the web, open **Plugins**, choose **+**, then **Add custom MCP server**.
2. Name it DonorOS, paste the server address as the server URL, and choose OAuth to sign in.
3. Create and install it, and approve ChatGPT in DonorOS.
4. In a chat, type `@` and choose DonorOS.

On a Business or Enterprise plan, an admin decides who may add a custom server. ChatGPT asks you to confirm before it uses a tool that drafts.

### Claude Code

```sh
claude mcp add --transport http donoros https://donors.example.org/mcp
```

Then run `/mcp` in Claude Code, choose donoros, and sign in. Add `--scope user` to use it in every project. Each prompt in the playbook runs as a command, such as `/mcp__donoros__hello-donoros`.

### Grok Build

Grok Build, formerly Cursor, reads `~/.cursor/mcp.json` for every project, or `.cursor/mcp.json` in one:

```json
{
    "mcpServers": {
        "donoros": {
            "url": "https://donors.example.org/mcp"
        }
    }
}
```

It asks you to sign in and approve it the first time it connects.

### Visual Studio Code

Run **MCP: Add Server** from the Command Palette, choose HTTP, and paste the server address. Or add DonorOS to `.mcp.json` at the root of a workspace:

```json
{
    "mcpServers": {
        "donoros": {
            "type": "http",
            "url": "https://donors.example.org/mcp"
        }
    }
}
```

Choose **Authenticate** when it appears beside the server. In a Copilot Business or Enterprise organization, an admin turns on MCP servers first.

### Another app

Any app that supports remote MCP servers with OAuth can connect the same way. DonorOS sends a person back only to an app it trusts, so an admin may need to add the app's address to `DONOROS_MCP_REDIRECT_DOMAINS`, as the self-hosting guide describes.

### Personal access tokens

A script, an app that cannot sign in through a browser, or an AI client on the server itself uses a personal access token. Under **Safety & Activity**, choose **Create a token**, name it after where it will be used, choose **Read only** or **Read and draft**, and choose when it expires: in 30 days, 90 days, or a year. The token is shown once.

An app sends it as a bearer token. On the server, Claude Code can start DonorOS over stdio with it, from the folder that holds `docker-compose.yml`:

```sh
claude mcp add --env DONOROS_MCP_TOKEN=your-token --transport stdio donoros -- docker compose exec -T -e DONOROS_MCP_TOKEN app php artisan mcp:start donoros
```

## The playbook

The **Playbook & Commands** tab has a card for each ready-made request your role may use, with a message to copy, its Claude Code command, and what it reads or drafts. In an app that lists MCP prompts, choose it by name.

| Prompt | What it does | Tier | Roles |
| --- | --- | --- | --- |
| `hello-donoros` | Says what this connection may read and draft, what stays with people, and three questions to try | Read | All |
| `donor-meeting-brief` | A one-page brief before meeting a donor: giving, the funds they care about, open pledges, recent notes, and talking points | Read | Admin, Development, Finance |
| `lybunt-outreach-plan` | A plan to win back donors who gave last fiscal year but not yet this one, grouped by what they gave, with a draft message for each group | Read | All |
| `board-giving-snapshot` | A one-page summary for a board meeting: revenue against the year before, donors gained and kept, and the funds and campaigns that raised it | Read | All |
| `prep-check-batch-from-notes` | Turns deposit notes into an unposted batch of draft gifts, each matched to a donor and checked with you | Draft | Admin, Development, Finance |
| `year-end-stewardship-audit` | A checklist before year-end receipts and appeals: unthanked gifts, donors who cannot be reached, unposted batches, records to put right, and lapsed donors | Read | Admin, Development, Finance |
| `weekly-stewardship-review` | Who is worth getting in touch with this week, and what to say: first-time donors not yet receipted, last year's donors who have not given yet, recurring gifts that failed, and recurring gifts paid by a card that is expiring. Logs a note only when you say a contact happened | Read | All |

## Tools

An AI chooses among these itself. The tab's reference lists each with its arguments, and why your AI may not use one.

| Tool | What it does | Tier | Roles |
| --- | --- | --- | --- |
| `search_donors` | Finds constituents by name, email, or household, or those missing contact details | Read | Admin, Development, Finance |
| `get_donor_profile` | One constituent's record: contact details and wishes, household, roles at organizations, connections to other people, giving, pledges, plans, and latest notes | Read | Admin, Development, Finance |
| `list_donor_notes` | A constituent's calls, emails, meetings, notes, and tasks | Read | Admin, Development, Finance |
| `list_gifts` | Gifts in the ledger by donor, fund, campaign, batch, dates, or amount, with their sum | Read | Admin, Development, Finance |
| `get_gift_detail` | One gift: its designations, soft credits, reversals, and receipts, and how a receipt could reach the donor | Read | Admin, Development, Finance |
| `list_batches` | Gift batches, open, closed, or posted, against their expected totals | Read | Admin, Development, Finance |
| `get_batch_detail` | One batch's balance, totals by fund, possible duplicate checks, and gifts | Read | Admin, Development, Finance |
| `get_giving_summary` | Revenue, gift count, donors gained and kept, and revenue by fund and campaign for a period, against a year earlier | Read | All |
| `find_lapsed_donors` | LYBUNT and SYBUNT donors, largest first, with their contact details | Read | All |
| `get_stewardship_cues` | The donors worth getting in touch with now, as the Home page counts them, or one cue's donors with their contact details. The expiring cards cue names the donors and gives nothing of a card | Read | All |
| `get_data_health` | What each check of the records on file found, or one check's records. Likely duplicates come as pairs, with what the two share | Read | Admin, Development, Finance |
| `list_funds_and_campaigns` | Funds and campaigns, with what each raised | Read | All |
| `create_donor` | Adds a person or an organization. Refuses an email address already on file | Draft | Admin, Development |
| `update_donor_contact` | Sets a constituent's primary email, phone, or mailing address. What was on file is kept, and a note on their timeline records the change and the connection that made it | Draft | Admin, Development |
| `log_donor_note` | Records a call, email, meeting, note, or task on a constituent's timeline | Draft | Admin, Development |
| `stage_draft_batch` | Opens a gift batch for a deposit, with its expected count and total | Draft | Admin, Development, Finance |
| `add_gift_to_draft_batch` | Keys one draft gift into an open batch, and stops at a possible duplicate check | Draft | Admin, Development, Finance |

An AI can also read four resources: the organization and what the connection may do (`donoros://organization`), how DonorOS records giving (`donoros://schema/conventions`), one donor (`donoros://donors/{id}`), and one batch (`donoros://batches/{id}`).

Every amount is given both in integer cents and formatted, and every list returns at most 50 rows a page.

An extension that is turned on may add tools of its own, which are listed on the AI Connections page with the extension's name beside each. They only read: a tool from an extension changes nothing, whatever it was written to do. Matching Gifts, for one, adds `matching_gifts_list`, which lists the employer matches that are awaited and what became of the others.

## Safety and activity

The **Safety & Activity** tab shows the three tiers, your connections, and what they did.

- **Your connections.** Each app you approved and each token you made, with when it was last used. **Disconnect** stops one at once, and **Disconnect all of mine** stops every one. A person who is deactivated is disconnected.
- **Recent AI activity.** Each request a connection made, and how it ended: done, refused by a rule, not allowed for the connection, or failed. Details a person typed, such as a search term, a name, or a note, are kept only as their kind and length. Activity is kept for a year.
- **For the organization.** An admin can turn AI connections off, limit every connection to reading, see everyone's activity, and disconnect everyone, if a device is lost or a key may have leaked. Where the organization asks two-step sign-in of everyone, a person who has not set it up approves no connection, and the ones they have are refused until they do.

| Limit | Value |
| --- | --- |
| Requests | 120 a minute for each person |
| An app's access | 1 hour, renewed by the app for 30 days at a time |
| A personal access token | 30 days, 90 days, or a year, as chosen |

## On the public demo

The demo at [demo.donoros.org](https://demo.donoros.org) accepts AI connections, read-only. Its sample data includes AI activity to explore. The demo's accounts are shared, so a connection keeps its name only when it is an AI app the demo knows, and everything resets with the demo.

## For developers

| Address | What it is |
| --- | --- |
| `POST /mcp` | The MCP server, over Streamable HTTP |
| `/.well-known/oauth-protected-resource` | Protected resource metadata (RFC 9728) |
| `/.well-known/oauth-authorization-server` | Authorization server metadata (RFC 8414) |
| `POST /oauth/register` | Dynamic client registration (RFC 7591) |
| `/oauth/authorize`, `POST /oauth/token` | The authorization code grant with PKCE (S256), and refresh |

The scopes are `mcp:read` and `mcp:write`. A tool, prompt, or resource the connection may not use is not listed, and a call to one is answered as one that does not exist. The `hello-donoros` prompt lists what is withheld and why. `php artisan mcp:inspector donoros` opens the MCP Inspector against the stdio server.

## Troubleshooting

| What happens | Why, and what to do |
| --- | --- |
| The app cannot reach DonorOS | Claude and ChatGPT connect from the internet. DonorOS must be served over HTTPS at a public address, and `APP_URL` must be that address. |
| The app says its return address is not allowed | The app is not one DonorOS trusts. An admin adds its address to `DONOROS_MCP_REDIRECT_DOMAINS`. |
| A tool is missing | The connection is read only, your role does not include it, or an admin has limited AI to reading. Run `hello-donoros` to see what is withheld and why. |
| The app was signed out | The connection was disconnected, the person was deactivated, or the signing key was replaced. Connect again. |
