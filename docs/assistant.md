# The assistant

DonorOS can have an assistant beside your work. Choose **Ask** at the top of any page, and ask about what is on your screen: "When did they last give?", "Log that I thanked them by phone", "Who should I call this week?" It knows which donor, gift, or batch you have open.

It is off until an admin turns it on. It works through an account of your organization's own with an AI provider, which charges for what it uses. To use the AI app you already pay for instead, see [AI connections](ai-connections.md). An organization can use both.

## What it can do

| | |
| --- | --- |
| **Look things up** | Donors, gifts, batches, funds, campaigns, giving, stewardship cues, and data health, as far as your role goes |
| **Prepare something for you to save** | A note, a contact detail, a new donor, or gifts in a draft batch |
| **Never** | Post or close a batch, change or refund a gift, issue or void a receipt, charge anyone, or change users, access, or settings |

When it prepares something, it shows you exactly what would be saved, and asks. Nothing is saved until you say so. A draft gift stays a draft until a person posts its batch.

It can be wrong. The figures it quotes come from DonorOS, and it links the records it names, so check anything that matters before you act on it.

## Using it

- **Ask** is at the top of every page. Press Escape to close the panel. Your conversation stays with you from page to page.
- A question is about the screen you are on when you ask it. Move to another donor, and "they" means that donor.
- Each screen suggests a few questions. The assistant can look elsewhere in DonorOS when the answer is not on your screen.
- The pencil at the top of the panel starts a new conversation. A conversation also ends when you sign out, and is deleted 24 hours after you last use it. Nobody else is shown it.

## Turning it on

This is for the admin who looks after the installation.

### 1. Choose a provider

**Anthropic** is the default. Create an API key in the [Claude Console](https://platform.claude.com), and add it to `.env` on the server:

```ini
ANTHROPIC_API_KEY=
```

It uses `claude-opus-5-6` unless `DONOROS_ASSISTANT_MODEL` names another. That model needs an Anthropic account that keeps requests for 30 days, as accounts do by default. An account with a zero data retention agreement can name `claude-opus-5-5`. A smaller model, such as `claude-haiku-5-5`, costs less and is less thorough.

**OpenAI, or a server that speaks the same API.** Name the provider and the model:

```ini
DONOROS_ASSISTANT_PROVIDER=openai
DONOROS_ASSISTANT_MODEL=
OPENAI_API_KEY=
```

Many other services, and programs that run a model on your own hardware, speak OpenAI's Chat Completions API. Set `OPENAI_BASE_URL` to the address of one, such as `http://192.168.1.20:11434/v1`. A server of your own may need no key. The model has to support tools, also called function calling. From inside a container, `localhost` is the container itself, so give a server on the same machine by its network address.

The key of an API account is not the same as a Claude or ChatGPT subscription. DonorOS does not use a subscription's sign-in.

Run `docker compose up -d` to apply the settings.

### 2. Test it and turn it on

Open **AI Connections**, then **Assistant**. The provider shows as connected. **Test the connection** asks the provider one short question, and sends nothing of yours. Then choose **Change**, and turn on **Offer the assistant to staff**.

### 3. Set a limit

**Change** also holds a monthly limit. DonorOS estimates what the assistant costs from the tokens the provider reports, and shows the month so far. With a monthly limit, the assistant stops for everyone when the estimate reaches it, until the next month or until you raise it. The last answer may pass the limit by a little. The provider's bill is the one that counts, so set a limit in your account there as well.

DonorOS knows the prices of Anthropic's current models. For any other model, give the price in US dollars for a million tokens, or the cost is shown as not known and a limit cannot be kept:

```ini
DONOROS_ASSISTANT_INPUT_PRICE=
DONOROS_ASSISTANT_OUTPUT_PRICE=
```

For a model on your own hardware, set both to `0`.

## What is sent, and what is kept

To answer a question, the provider is sent the question, the conversation so far, your organization's name, the role of the person asking, the screen they are on, and what the assistant looks up. That includes donors' names, contact details, gifts, and notes, as far as the question needs them. It is not told who is asking, though a note may name the staff member who wrote it. It is never sent a card or bank account number, because DonorOS holds none.

Read how the provider keeps and uses what it is sent, and decide whether that suits what you have promised your donors, before you turn it on. With a model on your own hardware, nothing is sent to an outside provider.

DonorOS keeps:

- **The conversation**, encrypted, until it ends or for 24 hours.
- **What it looked up and saved**, in the activity log under Safety & Activity, for a year, by the same rules as an AI connection.
- **What each request used**, for 400 days: who asked, from which part of DonorOS, the model, the tokens, and the estimated cost. None of the words.

An admin can turn it off at any time on the same tab, and **Limit AI connections to reading**, under Safety & Activity, stops it from preparing anything to save.

## On the public demo

The demo's assistant answers a few set questions from the sample data, so that you can see how it works. It asks no AI provider.

## For developers

[RFC 004](rfcs/004-assistant.md) is the design. The assistant uses the tools of `App\Mcp\Servers\DonorOsServer`: one added there and listed in an area of `App\Enums\AssistantArea` is offered on that area's screens. A tool that drafts also implements `App\Mcp\Contracts\ProposesDraft`, which says what it would save. The tools of an extension join on its own pages and on the pages it adds to, with nothing more to do.

`tests/Fixtures/Assistant/ScriptedAssistant.php` stands in for a provider. No test reaches one.

## Troubleshooting

| What you see | What to do |
| --- | --- |
| No **Ask** at the top of the page | An admin has not turned it on, or the provider is not connected. The Assistant tab says which |
| "The test did not succeed" | The words beside it say why: a key that is not accepted, an account with no credit, a model the account cannot use, or a server that cannot be reached |
| It stopped partway | Choose **Try again**. A provider that is busy usually answers a moment later |
| It says the month's limit is reached | An admin can raise the limit on the Assistant tab |
| It says it cannot save anything | Your role cannot, or an admin has limited AI to reading |
