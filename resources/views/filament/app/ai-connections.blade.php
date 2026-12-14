@php
    use App\Enums\McpTier;
@endphp

<x-filament-panels::page>
    <div class="flex max-w-5xl flex-col gap-6">
        <div class="flex flex-wrap items-center gap-1" role="tablist" aria-label="AI Connections">
            @foreach ($tabs as $key => $label)
                <button
                    type="button"
                    role="tab"
                    wire:click="$set('tab', '{{ $key }}')"
                    aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                    data-tab="{{ $key }}"
                    @class([
                        'rounded-md px-2.5 py-1 text-sm font-medium transition',
                        'bg-primary-600/8 text-primary-700 dark:text-primary-300 dark:bg-white/8' => $tab === $key,
                        'text-ink-muted hover:text-ink' => $tab !== $key,
                    ])
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>

        @if ($tab === 'connect')
            {{-- Connect: the address, a guide for each client, and a first message. --}}
            <section class="dos-card flex flex-col gap-5 p-6" data-connect>
                <div
                    class="flex flex-wrap items-start justify-between gap-4"
                    @if ($firstConnectedAt === null && $connectRefusal === null) wire:poll.15s @endif
                    data-connection-status
                >
                    @if ($firstConnectedAt !== null)
                        <div class="flex items-start gap-3">
                            <span class="bg-success-600/10 text-success-700 dark:text-success-400 flex size-9 shrink-0 items-center justify-center rounded-full">
                                <x-filament::icon icon="heroicon-o-check-circle" class="size-5" />
                            </span>
                            <div>
                                <p class="text-ink font-semibold">Connection verified</p>
                                <p class="text-ink-muted text-sm">Your AI first reached DonorOS {{ $firstConnectedAt->diffForHumans() }}. Connect another app at any time with the same address.</p>
                            </div>
                        </div>
                    @else
                        <div class="flex items-start gap-3">
                            <span class="text-ink-muted flex size-9 shrink-0 items-center justify-center rounded-full bg-gray-950/5 dark:bg-white/8">
                                <x-filament::icon icon="heroicon-o-link" class="size-5" />
                            </span>
                            <div>
                                <p class="text-ink font-semibold">Not connected yet</p>
                                <p class="text-ink-muted text-sm">This turns to verified when your AI first reaches DonorOS.</p>
                            </div>
                        </div>
                    @endif
                </div>

                @if ($connectRefusal !== null)
                    <p class="text-warning-700 dark:text-warning-400 text-sm" data-connect-refusal>{{ $connectRefusal }}</p>
                @endif

                <x-copy-field :value="$serverUrl" label="Server address" data-server-url />

                <p class="text-ink-soft text-sm">
                    Your AI signs in as you, and asks you to approve it here first. It can read and draft only what your role can, and nothing it does is posted, receipted, or charged.
                    @if ($isDemo)
                        On this public demo, every connection is read-only, and the demo resets with all of them.
                    @endif
                </p>
            </section>

            <section class="dos-card flex flex-col gap-4 p-6" x-data="{ client: 'claude' }" data-guides>
                <div class="flex flex-col gap-1">
                    <h2 class="text-ink font-display text-lg font-semibold">Connect your AI</h2>
                    <p class="text-ink-muted text-sm">Pick the app you use. Each one signs in through DonorOS and asks you to approve it.</p>
                </div>

                <div class="flex flex-wrap items-center gap-1" role="tablist" aria-label="AI app">
                    @foreach ($clients as $client => $clientLabel)
                        <button
                            type="button"
                            role="tab"
                            x-on:click="client = '{{ $client }}'"
                            x-bind:aria-selected="client === '{{ $client }}'"
                            class="rounded-md px-2.5 py-1 text-sm font-medium transition"
                            x-bind:class="client === '{{ $client }}' ? 'bg-primary-600/8 text-primary-700 dark:text-primary-300 dark:bg-white/8' : 'text-ink-muted hover:text-ink'"
                        >
                            {{ $clientLabel }}
                        </button>
                    @endforeach
                </div>

                <div x-show="client === 'claude'" class="flex flex-col gap-3 text-sm" data-guide="claude">
                    <ol class="text-ink-soft flex list-decimal flex-col gap-1.5 pl-5">
                        <li>In Claude, open <span class="text-ink font-medium">Customize</span>, then <span class="text-ink font-medium">Connectors</span>. Choose <span class="text-ink font-medium">Add</span>, then <span class="text-ink font-medium">Add custom connector</span>.</li>
                        <li>Name it DonorOS and paste the server address above. Keep the sign-in setting Claude detects.</li>
                        <li>Choose <span class="text-ink font-medium">Add</span>, then <span class="text-ink font-medium">Connect</span>. DonorOS asks you to sign in and approve Claude.</li>
                        <li>In a chat, turn DonorOS on from the tools menu, and send the first message below.</li>
                    </ol>
                    <p class="text-ink-muted">On a Team or Enterprise plan, an owner adds the connector under Organization settings first, and each person then connects it with their own account. A connector added on the web also appears in the desktop and mobile apps.</p>
                </div>

                <div x-show="client === 'chatgpt'" x-cloak class="flex flex-col gap-3 text-sm" data-guide="chatgpt">
                    <ol class="text-ink-soft flex list-decimal flex-col gap-1.5 pl-5">
                        <li>In ChatGPT on the web, open <span class="text-ink font-medium">Plugins</span>, choose <span class="text-ink font-medium">+</span>, then <span class="text-ink font-medium">Add custom MCP server</span>.</li>
                        <li>Name it DonorOS, paste the server address above as the server URL, and choose OAuth to sign in.</li>
                        <li>Create and install it. DonorOS asks you to sign in and approve ChatGPT.</li>
                        <li>In a chat, type <span class="dos-code">@</span> and choose DonorOS, then send the first message below.</li>
                    </ol>
                    <p class="text-ink-muted">On a Business or Enterprise plan, an admin decides who may add a custom server. ChatGPT asks you to confirm before it uses a tool that drafts.</p>
                </div>

                <div x-show="client === 'claude-code'" x-cloak class="flex flex-col gap-3 text-sm" data-guide="claude-code">
                    <p class="text-ink-soft">Add DonorOS from a terminal. Then run <span class="dos-code">/mcp</span> in Claude Code, choose {{ $serverKey }}, and sign in to approve it. Add <span class="dos-code">--scope user</span> to use it in every project.</p>
                    <x-copy-field :value="'claude mcp add --transport http '.$serverKey.' '.$serverUrl" />
                    <p class="text-ink-muted">Each prompt in the playbook then runs as a command, such as <span class="dos-code">/mcp__{{ $serverKey }}__hello-donoros</span>.</p>
                </div>

                <div x-show="client === 'grok-build'" x-cloak class="flex flex-col gap-3 text-sm" data-guide="grok-build">
                    <p class="text-ink-soft">Grok Build, formerly Cursor, reads <span class="dos-code">~/.cursor/mcp.json</span> for every project, or <span class="dos-code">.cursor/mcp.json</span> in one. Add DonorOS there. It asks you to sign in and approve it the first time it connects.</p>
                    <x-copy-field multiline :value="json_encode(['mcpServers' => [$serverKey => ['url' => $serverUrl]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)" />
                </div>

                <div x-show="client === 'vscode'" x-cloak class="flex flex-col gap-3 text-sm" data-guide="vscode">
                    <p class="text-ink-soft">In Visual Studio Code, run <span class="text-ink font-medium">MCP: Add Server</span> from the Command Palette, choose HTTP, and paste the server address above. Or add DonorOS to <span class="dos-code">.mcp.json</span> at the root of a workspace:</p>
                    <x-copy-field multiline :value="json_encode(['mcpServers' => [$serverKey => ['type' => 'http', 'url' => $serverUrl]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)" />
                    <p class="text-ink-muted">Choose <span class="text-ink-soft font-medium">Authenticate</span> when it appears beside the server. In a Copilot Business or Enterprise organization, an admin turns on MCP servers first.</p>
                </div>

                <div x-show="client === 'server'" x-cloak class="flex flex-col gap-3 text-sm" data-guide="server">
                    <p class="text-ink-soft">For an AI client on the server that runs DonorOS. Create a personal access token under Safety &amp; Activity, then start DonorOS over stdio through Docker Compose. Replace the path with the folder that holds <span class="dos-code">docker-compose.yml</span>.</p>
                    <x-copy-field multiline :value="'claude mcp add --env DONOROS_MCP_TOKEN=your-token --transport stdio '.$serverKey.' -- docker compose -f /path/to/donoros/docker-compose.yml exec -T -e DONOROS_MCP_TOKEN app php artisan mcp:start '.$serverKey" />
                    <p class="text-ink-muted">The stdio server acts as the person whose token it holds, and checks the token again for every message.</p>
                </div>
            </section>

            <section class="dos-card flex flex-col gap-4 p-6" data-first-message>
                <div class="flex flex-col gap-1">
                    <h2 class="text-ink font-display text-lg font-semibold">Try your first message</h2>
                    <p class="text-ink-muted text-sm">Once connected, send this in a new chat. It only reads.</p>
                </div>

                <x-copy-field
                    multiline
                    :mono="false"
                    value="Using DonorOS, tell me what you can help me with. Then show me who gave last fiscal year but has not given yet this year, largest gifts first."
                />

                <x-copy-field :value="'/mcp__'.$serverKey.'__hello-donoros'" label="In Claude Code" />
            </section>
        @elseif ($tab === 'playbook')
            {{-- Playbook: each prompt this person's AI may run, from the server's own list. --}}
            <div class="flex flex-col gap-1">
                <p class="text-ink-soft text-sm">
                    Ready-made requests for the work you do most. Copy one into your AI, or run its command in Claude Code. Each lists what it reads or drafts.
                </p>
                @if ($draftRefusal !== null)
                    <p class="text-ink-muted text-sm" data-draft-refusal>Drafting is not offered: {{ $draftRefusal }}</p>
                @endif
            </div>

            @if ($playbook->isEmpty())
                <div class="dos-card text-ink-muted p-8 text-center text-sm">{{ $connectRefusal ?? 'Nothing in the playbook is open to your role yet.' }}</div>
            @else
                <div class="grid gap-4 md:grid-cols-2" data-playbook>
                    @foreach ($playbook as $card)
                        <article class="dos-card flex flex-col gap-4 p-5" data-playbook-card="{{ $card->name }}">
                            <div class="flex flex-col gap-1.5">
                                <div class="flex items-start justify-between gap-3">
                                    <h3 class="text-ink font-semibold">{{ $card->title }}</h3>
                                    <x-filament::badge :color="$card->tier->getColor()">{{ $card->tier->getLabel() }}</x-filament::badge>
                                </div>
                                <p class="text-ink-soft text-sm">{{ $card->description }}</p>
                                <p class="text-ink-muted text-xs">{{ $card->touches }}</p>
                            </div>

                            <x-copy-field multiline :mono="false" :value="$card->example" label="Say" />

                            <div class="flex flex-col gap-1.5">
                                <x-copy-field :value="$card->command" label="Claude Code" />
                                @if ($card->arguments !== [])
                                    <p class="text-ink-muted text-xs">
                                        Asks for
                                        @foreach ($card->arguments as $argument)
                                            <span class="dos-code">{{ $argument['name'] }}</span>@if (! $argument['required']) (optional)@endif{{ $loop->last ? '.' : ',' }}
                                        @endforeach
                                    </p>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            <details class="dos-card group p-5" data-tool-reference>
                <summary class="text-ink flex cursor-pointer list-none items-center justify-between gap-3 font-semibold">
                    <span>Every tool, and what it takes</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="text-ink-muted size-4 transition group-open:rotate-180" />
                </summary>

                <p class="text-ink-muted mt-2 text-sm">Your AI chooses among these itself. One your role or the organization's settings keep from it is listed with the reason.</p>

                <ul class="divide-hairline mt-4 flex flex-col divide-y">
                    @foreach ($tools as $tool)
                        <li @class(['flex flex-col gap-1.5 py-3', 'opacity-60' => ! $tool->isAvailable()]) data-tool="{{ $tool->name }}">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="dos-code text-ink">{{ $tool->name }}</span>
                                <x-filament::badge :color="$tool->tier->getColor()" size="sm">{{ $tool->tier->getLabel() }}</x-filament::badge>
                                @unless ($tool->isAvailable())
                                    <span class="text-ink-muted text-xs">Not offered: {{ $tool->refusal }}</span>
                                @endunless
                            </div>
                            <p class="text-ink-soft text-sm">{{ $tool->description }}</p>
                            @if ($tool->arguments !== [])
                                <dl class="text-ink-muted grid gap-x-3 gap-y-0.5 text-xs sm:grid-cols-[minmax(0,12rem)_1fr]">
                                    @foreach ($tool->arguments as $argument)
                                        <dt class="dos-code">{{ $argument['name'] }}@if ($argument['required']) <span class="text-ink-soft">(required)</span>@endif</dt>
                                        <dd>{{ $argument['description'] }}</dd>
                                    @endforeach
                                </dl>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </details>
        @else
            {{-- Safety & Activity: the three tiers, the switches, connections, and what they did. --}}
            @if ($newToken !== null)
                <section class="dos-card ring-success-600/30 flex flex-col gap-3 p-6" data-new-token>
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-ink font-semibold">Copy your token for {{ $newTokenName }}</p>
                            <p class="text-ink-muted text-sm">It is shown only this once. Keep it as you would a password.</p>
                        </div>
                        <x-filament::button color="gray" size="sm" wire:click="forgetNewToken">Done</x-filament::button>
                    </div>
                    <x-copy-field :value="$newToken" />
                </section>
            @endif

            <section class="flex flex-col gap-3" data-safety-tiers>
                <div class="flex flex-col gap-1">
                    <h2 class="text-ink font-display text-lg font-semibold">Three tiers of safety</h2>
                    <p class="text-ink-muted text-sm">What any AI connection may do, whoever connects it. The ledger is written only by people.</p>
                </div>

                <div class="grid gap-4 md:grid-cols-3">
                    <article class="dos-card flex flex-col gap-3 p-5" data-tier="read">
                        <div class="flex items-center gap-2">
                            <x-filament::icon icon="heroicon-o-eye" class="text-ink-muted size-5" />
                            <h3 class="text-ink font-semibold">Reads</h3>
                            <x-filament::badge :color="McpTier::Read->getColor()" class="ml-auto">{{ McpTier::Read->getLabel() }}</x-filament::badge>
                        </div>
                        <p class="text-ink-soft text-sm">Looks up donors, gifts, batches, and reports, within your role. Changes nothing.</p>
                        <ul class="text-ink-muted flex flex-col gap-0.5 text-xs">
                            @foreach ($readTools as $tool)
                                <li>{{ $tool->title }}</li>
                            @endforeach
                        </ul>
                    </article>

                    <article class="dos-card flex flex-col gap-3 p-5" data-tier="draft">
                        <div class="flex items-center gap-2">
                            <x-filament::icon icon="heroicon-o-pencil-square" class="text-ink-muted size-5" />
                            <h3 class="text-ink font-semibold">Drafts for review</h3>
                            <x-filament::badge :color="McpTier::Draft->getColor()" class="ml-auto">{{ McpTier::Draft->getLabel() }}</x-filament::badge>
                        </div>
                        <p class="text-ink-soft text-sm">Prepares donors, notes, and unposted batches, each with a link for a person to review. Never posts.</p>
                        <ul class="text-ink-muted flex flex-col gap-0.5 text-xs">
                            @foreach ($draftTools as $tool)
                                <li>{{ $tool->title }}</li>
                            @endforeach
                        </ul>
                        @if ($draftRefusal !== null)
                            <p class="text-ink-muted border-hairline border-t pt-2 text-xs">Off for you: {{ $draftRefusal }}</p>
                        @endif
                    </article>

                    <article class="dos-card flex flex-col gap-3 p-5" data-tier="people">
                        <div class="flex items-center gap-2">
                            <x-filament::icon icon="heroicon-o-shield-check" class="text-success-600 dark:text-success-400 size-5" />
                            <h3 class="text-ink font-semibold">Always with people</h3>
                            <x-filament::badge color="success" class="ml-auto">Never offered</x-filament::badge>
                        </div>
                        <p class="text-ink-soft text-sm">No AI connection is offered these, whatever its role or token.</p>
                        <ul class="text-ink-muted flex flex-col gap-0.5 text-xs">
                            @foreach ($withPeople as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                    </article>
                </div>
            </section>

            <section class="dos-card flex flex-col gap-4 p-6" data-switches>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-ink font-display text-lg font-semibold">For the organization</h2>
                        <p class="text-ink-muted text-sm">
                            @if ($managesSettings)
                                These apply to everyone's connections.
                            @else
                                An admin sets these for everyone.
                            @endif
                        </p>
                    </div>
                    @if ($this->switchesAction->isVisible())
                        {{ $this->switchesAction }}
                    @endif
                </div>

                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div class="flex items-center justify-between gap-3 rounded-lg bg-gray-950/3 px-3 py-2 dark:bg-white/5">
                        <dt class="text-ink-soft">AI connections</dt>
                        <dd><x-filament::badge :color="$enabled ? 'success' : 'gray'">{{ $enabled ? 'On' : 'Off' }}</x-filament::badge></dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 rounded-lg bg-gray-950/3 px-3 py-2 dark:bg-white/5">
                        <dt class="text-ink-soft">Drafting</dt>
                        <dd><x-filament::badge :color="$readOnly || $isDemo ? 'gray' : 'info'">{{ $readOnly || $isDemo ? 'Reading only' : 'Allowed' }}</x-filament::badge></dd>
                    </div>
                </dl>

                @if ($isDemo)
                    <p class="text-ink-muted text-sm">On the public demo, AI connections stay on and read-only until the demo resets.</p>
                @endif
            </section>

            <section class="dos-card flex flex-col gap-4 p-6" data-my-connections>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-ink font-display text-lg font-semibold">Your connections</h2>
                        <p class="text-ink-muted text-sm">The AI apps you approved and the tokens you made. Disconnecting one stops it at once.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($myConnections->isNotEmpty())
                            {{ $this->revokeMineAction }}
                        @endif
                        {{ $this->createTokenAction }}
                    </div>
                </div>

                @if ($myConnections->isEmpty())
                    <p class="text-ink-muted rounded-lg bg-gray-950/3 p-6 text-center text-sm dark:bg-white/5">No connections yet. Connect an app from the Connect tab, or create a token.</p>
                @else
                    <ul class="divide-hairline ring-hairline flex flex-col divide-y rounded-lg ring-1">
                        @foreach ($myConnections as $connection)
                            <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" wire:key="connection-{{ $connection->kind }}-{{ $connection->key }}" data-connection="{{ $connection->name }}">
                                <div class="flex min-w-0 flex-col gap-0.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-ink font-medium">{{ $connection->name }}</span>
                                        <x-filament::badge :color="$connection->tier->getColor()" size="sm">{{ $connection->tier === McpTier::Draft ? 'Read and draft' : 'Read only' }}</x-filament::badge>
                                    </div>
                                    <p class="text-ink-muted text-xs tabular-nums">
                                        {{ $connection->isApp() ? 'App' : 'Personal access token' }}
                                        · Connected {{ $connection->since->format('M j, Y') }}
                                        · {{ $connection->lastUsedAt === null ? 'Not used yet' : 'Last used '.$connection->lastUsedAt->diffForHumans() }}
                                        @if ($connection->expiresAt !== null)
                                            · Expires {{ $connection->expiresAt->format('M j, Y') }}
                                        @endif
                                    </p>
                                </div>
                                {{ ($this->revokeAction)(['kind' => $connection->kind, 'key' => $connection->key]) }}
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($this->revokeEveryoneAction->isVisible())
                    <div class="border-hairline flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                        <p class="text-ink-muted text-sm">Disconnect every person's apps and tokens, if a device is lost or a key may have leaked.</p>
                        {{ $this->revokeEveryoneAction }}
                    </div>
                @endif
            </section>

            <section class="dos-card flex flex-col gap-4 p-6" data-activity>
                <div class="flex flex-col gap-1">
                    <h2 class="text-ink font-display text-lg font-semibold">Recent AI activity</h2>
                    <p class="text-ink-muted text-sm">
                        {{ $showsEveryone ? 'What every connection asked for lately.' : 'What your connections asked for lately.' }}
                        Details a person typed are kept only as their kind and length.
                    </p>
                </div>

                @if ($activity->isEmpty())
                    <p class="text-ink-muted rounded-lg bg-gray-950/3 p-6 text-center text-sm dark:bg-white/5">Nothing yet. Each request an AI connection makes is listed here.</p>
                @else
                    <ol class="divide-hairline ring-hairline flex flex-col divide-y rounded-lg ring-1">
                        @foreach ($activity as $entry)
                            <li class="flex items-start justify-between gap-4 px-4 py-3" wire:key="activity-{{ $entry->id }}" data-activity-entry>
                                <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <p class="text-ink text-sm">
                                        <span class="font-medium">{{ $titles[$entry->name] ?? $entry->name }}</span>
                                        <span class="dos-pill ml-1">via {{ $entry->connection_name }}</span>
                                    </p>
                                    <p class="text-ink-muted text-xs">
                                        @if ($showsEveryone)
                                            {{ $entry->user?->name ?? 'A former user' }} ·
                                        @endif
                                        <span class="dos-code">{{ $entry->name }}</span>
                                        @if ($entry->message)
                                            · {{ $entry->message }}
                                        @endif
                                    </p>
                                </div>
                                <div class="flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-2">
                                    <x-filament::badge :color="$entry->outcome->getColor()" size="sm">{{ $entry->outcome->getLabel() }}</x-filament::badge>
                                    <time class="text-ink-muted text-xs tabular-nums" datetime="{{ $entry->created_at?->toIso8601String() }}">{{ $entry->created_at?->format('M j, g:i A') }}</time>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
