# RFC 004: The assistant in the workspace

| | |
| --- | --- |
| Status | Proposed. DonorOS 1.9.0 implements it as written. |
| Date | 2026-12-29 |
| Scope | An assistant beside every page of the workspace: who is offered it, what it is given for the screen a person is on, how it reads and drafts, how it reaches an AI provider, and what is kept |

## Summary

[RFC 003](003-mcp-byoai.md) lets each person connect the AI app they already use. That suits a person who has one, and work that crosses many records. It does not help someone who is looking at a donor, wants to know when they last gave, and would have to leave the page, find the app, and say who they mean.

The assistant is a panel in the workspace. It knows which screen and which record the person has open, and it starts with the few tools that suit that screen. It uses the tools RFC 003 defined, under the same rules, and adds no second way to read or write a record.

The main choices:

- **The same tools, fewer at a time.** Every tool is one `DonorOsServer` already offers. The screen decides which a question starts with, and the assistant can open another area's when it needs them.
- **Nothing is saved until a person agrees.** A tool that drafts is shown as what it would save, in plain words, for a person to save or not. An AI app outside may draft at once, because its own window asks. Here DonorOS is the window, so DonorOS asks.
- **What stays with people still does.** There is no tool that posts, receipts, reverses, charges, or refunds, or that changes users or settings.
- **The organization's own account.** The assistant asks an AI provider with an API key the organization sets on its server. DonorOS sells no AI and passes none through. It is off until an admin turns it on.
- **Any provider, behind one contract.** A driver holds what is particular to a provider. DonorOS has one for Anthropic, and one for OpenAI and any server that speaks its Chat Completions API, which may be a model on the organization's own hardware.
- **What it costs is in view.** The month's estimated cost is shown to admins, who can set a limit that stops the assistant.

It changes nothing about AI connections. An organization may use both, either, or neither.

## Why the core

RFC 003 gave three reasons an AI's access to records belongs in the core: nearly every organization can use it, its safety rests on the core's own boundaries, and its surface is DonorOS's own. Each holds here. The panel stands beside every page, which no panel hook allows an extension to do, and the record it is told about is the core's to name.

RFC 003 also said that DonorOS holds no provider's key and runs no model. That is still true of AI connections. The assistant is the exception, and it is one the organization turns on knowingly.

## 1. Who is offered it

A person is offered the assistant when all of these hold. `AssistantService::refusal()` answers, and gives the reason when they do not.

1. An admin has turned it on, or the installation is a demo.
2. The person is active, and has set up two-step sign-in where the organization asks for it.
3. The provider named by `DONOROS_ASSISTANT_PROVIDER` has the settings it needs.

Until then no page shows any part of it. A misspelled provider is as good as none, and is explained to an admin on the AI Connections page: no page of the workspace fails over it.

## 2. Screens and tools

`AssistantScreens` names the screen from the route: its area, its title, and the record its address holds. The panel works it out when the page is drawn and holds it locked, so that a browser cannot name another. It is told to the model as a sentence, with the record's id, and the model looks the record up through a tool like any other. Nothing on the page is sent.

An area is a case of `AssistantArea` and lists its tools:

| Area | Screens | Tools |
| --- | --- | --- |
| Overview | Home, Settings, AI Connections | Stewardship cues, giving summary, search, donor profile, log a note |
| People | People & Households, a profile | Search, profile, notes, gifts, log a note, update contact details, add a donor |
| Gifts | The ledger, a gift, batches, batch entry, receipts | Gift detail, gifts, batches, batch detail, search, funds and campaigns, stage a draft batch, add to a draft batch |
| Campaigns | Campaigns & Funds, giving pages | Funds and campaigns, giving summary, gifts |
| Reports | Views & Reports and each view | Giving summary, lapsed donors, stewardship cues, funds and campaigns, search, donor profile |
| Data Health | Data Health and its pages | Data health, search, donor profile, update contact details |
| Extensions | An extension's own pages | The extension's own tools |

Fewer tools make a better and cheaper answer: the model chooses among seven that fit and not among twenty.

- **Another area.** When there are tools the question was not given, the model is also given `open_area`, which adds an area's tools for the rest of that question. The tool reads nothing. An area that would add nothing for the person's role is not offered.
- **Extensions.** The tools of an extension join when a page of its own is open, or a page it adds a part to: a profile for `ContributesToConstituentProfile`, a gift for `ContributesToGift`, and Views & Reports for `ContributesToReports`. An extension does nothing more to take part.
- **Role.** A tool the person's role does not allow is never offered, and is refused if it is asked for all the same.

`get_gift_detail` was added to the tools for the gift's page: one entry of the ledger with its designations, soft credits, reversals, and receipts. AI connections have it as well.

The panel suggests a few questions for the screen, which are cases of `AssistantStarter`.

## 3. Reading, drafting, and the activity log

`RunAssistantToolAction` runs a tool inside `McpAccess::assisting()`, which names the person signed in as the one the tool works for. All of `McpAccess` then holds as it does for a connection, except that the assistant's own switch takes the place of the one for AI connections. **Limit AI connections to reading**, under Safety & Activity, applies to both.

**What reads** runs at once, and the panel says what was looked at.

**What drafts** waits for the person.

1. The tool is run and everything it wrote is rolled back, so that a rule that would refuse it refuses now, before the person is asked.
2. The tool's `proposal()`, from the contract `ProposesDraft`, gives what it would save as labels and values. It is worked out by the tool, from the arguments the tool would use, and not by the model. The panel shows it in full.
3. The person saves it or does not. Nothing else in the application runs a drafting tool for the assistant. A tool that drafts and offers no proposal cannot be used.
4. Saving runs the tool again, for that person, through the action the workspace calls. A rule may still refuse it, and the panel says so.

A note or a batch saved this way carries "DonorOS Assistant" in `created_via`.

Every tool that is run is written to the activity log with the transport `app`, beside the work of AI connections, by the rules of RFC 003, section 3. A rehearsal that is rolled back, and a draft the person did not save, leave no row: nothing was done.

## 4. Providers

`AssistantDriver` is the contract. A driver says who it is, which model it asks, what settings connect it, what the model costs if it knows, and answers one `ModelRequest` with one `ModelReply`. It is registered by name with `AssistantDrivers::extend()`. Nothing outside a driver names a provider.

| Driver | Reaches | Settings |
| --- | --- | --- |
| `anthropic` | Anthropic's Messages API | `ANTHROPIC_API_KEY`, and `DONOROS_ASSISTANT_MODEL` if another than the default is wanted |
| `openai` | OpenAI, or any server that speaks its Chat Completions API at `OPENAI_BASE_URL` | `OPENAI_API_KEY` where the server needs one, and `DONOROS_ASSISTANT_MODEL` |

- **Keys.** A key stays in the environment and is read through `config/services.php`. It is not stored, logged, or shown. It is an API key the organization is billed on. DonorOS does not sign in to a person's own AI subscription, and holds no session of one.
- **Plain HTTP.** Each driver makes one request of one address and needs no more of a provider's library than that, so neither adds a dependency.
- **Failures.** A driver throws `AssistantUnavailableException` with words that are safe to show. A provider's own message, and any part of its answer, stay out of the log and the page.
- **One step at a time.** The panel asks for one step of an answer in each request: ask the model once, run what it asked for, save, and return. A question has at most ten steps, and on the last the model is told to answer with what it has. A conversation is claimed for the length of a step, so that two windows never run the same one, and at most three steps wait on a provider at once across the installation, because each holds a worker of the web server.
- **The transcript only grows.** A model that reasons before it answers may refuse a conversation whose earlier part was changed. Within a question, its replies go back exactly as they came. When the tools change part of the way through, what was found so far is told in words and the question is put again. Earlier questions are sent as text and answers, the last ten and no more than 160,000 characters.

The drivers are not a seam for extensions yet: see [Deferred](#deferred).

## 5. Conversations

| Table | Holds |
| --- | --- |
| `assistant_conversations` | One row for each person and sign-in: where the conversation stands, the screen the last question was asked from, the areas open to it, and who has claimed it |
| `assistant_messages` | What was asked, answered, looked up, and proposed, with what the person decided. The content is encrypted, because an answer names donors |

- A conversation belongs to one person in one sign-in, found by a hash of the session's id. It follows them from page to page, and nobody else can open it, an admin included.
- It ends when the person signs out or starts again, and is deleted 24 hours after it was last used. `donoros:assistant-prune` runs each hour.
- It is a working aid and not a record. What it did to the records is in the activity log, which keeps a year.

The panel shows an answer as Markdown through `AssistantMarkdown`, which allows no HTML and no image, and keeps a link only when it leads to DonorOS itself. A link to anywhere else could carry a donor's details away in its address.

## 6. Settings, use, and the limit

`organization_settings` gains `assistant_enabled`, off by default, and `assistant_monthly_limit_cents`, null for no limit. Both are changed under AI Connections, on the Assistant tab, by a person who may manage settings. The same tab tells everyone else whether it is on. An admin can test the connection there: the test asks one short question and sends nothing of the organization's.

`assistant_usage` holds one row for each request to a provider: who asked, from which area, the provider and model, the tokens it reported, and an estimated cost in millionths of a US dollar. It holds nothing that was said. Rows are kept 400 days.

- The cost is worked out from the driver's listed prices, or from `DONOROS_ASSISTANT_INPUT_PRICE` and `DONOROS_ASSISTANT_OUTPUT_PRICE`. It is called an estimate wherever it is shown. The provider's bill is the one that counts.
- The limit is checked before each request, so the last one may pass it by its own cost.
- A limit cannot be kept without a price. Where none is known, a limit stops the assistant and says why.

## 7. On a demo

A public demo asks no provider and costs nothing. `DemoDriver` answers the suggested questions from the sample data, through the same tools and the same steps, and says so when it is asked anything else. A demo's connections only read, and so does its assistant.

## 8. What could go wrong

| Risk | What stands in its way |
| --- | --- |
| Text in a record tells the model to do something | Text people typed is marked as untrusted, as in RFC 003. A model that obeys it all the same can only read what the person could, or put a proposal in front of them |
| A proposal hides what it would save | The proposal is written by the tool and not by the model, and shows every value that would be saved |
| An answer carries details away | No image is drawn and no link leaves DonorOS, so an address cannot be used to send anything out |
| A person learns more than their role allows | Every tool checks the role each time, for the person who is signed in |
| The provider learns more than it should | It is sent the question, what the tools returned, the organization's name, the person's role, and the screen. It is not told who is asking, though a note may name the staff member who wrote it. The AI Connections page says this before an admin turns it on |
| It runs up a bill | It is off by default, has a monthly limit, at most ten steps to a question, and three requests at once |
| Someone relies on a wrong answer | Figures come from the same services as the workspace, records are linked, and nothing is saved unread |

## Deferred

- **Showing an answer as it is written.** An answer appears when it is complete. The panel says what it is looking at meanwhile. Streaming would hold a connection open through every proxy an organization may run.
- **Drivers from extensions.** The contract is young, and a provider's needs change quickly. It becomes a seam once a third driver has been built against it.
- **Drafting tools from extensions.** As in RFC 003, an extension's tools only read.
- **Help with building.** The assistant works with records. It does not write an extension or change a form: that is work on files, under review, and [Building an extension](../building-extensions.md) is written for the tools that do it.

## Alternatives set aside

- **Every tool on every screen.** It is simpler, and slower, dearer, and less accurate.
- **Sending what is on the page.** The page holds what its layout needs and not what a question does, and sending it would pass donors' details to a provider that nobody asked about.
- **Signing in with a person's own AI subscription.** Those plans are for the provider's own apps. An API account is what a provider offers for this, and an organization can see and limit what it spends there. A person who wants to use their own plan connects their AI app through RFC 003.
- **An extension.** It would need to stand beside every page and be told of every record, which the panel hooks do not allow and should not.
