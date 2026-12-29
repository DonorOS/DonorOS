{{-- The Assistant tab of AI Connections: what it is, whether it is on, and what it has used. --}}
<section class="dos-card flex flex-col gap-5 p-6" data-assistant-status="{{ $isDemo ? 'demo' : ($isOn ? ($isConnected ? 'on' : 'disconnected') : 'off') }}">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex max-w-2xl items-start gap-3">
            <span @class(['dos-tile', 'dos-tile-sun' => $isOn && ! $isConnected])>
                <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="size-5" />
            </span>
            <div class="flex flex-col gap-1">
                <h2 class="font-display text-ink text-lg font-semibold">An assistant beside your work</h2>
                <p class="text-ink-soft text-sm">
                    @if ($isDemo)
                        On this public demo it answers a few set questions from the sample data, and asks no AI provider.
                    @elseif ($isAvailable)
                        It is on. Choose Ask at the top of any page, and ask about what is on your screen.
                    @elseif ($isOn && ! $isConnected)
                        It is on, and not connected to an AI provider, so nobody is offered it yet.
                    @elseif ($managesSettings)
                        It is off. It works through an account of your own with an AI provider, which charges you for what it uses.
                    @else
                        It is off. An admin can turn it on.
                    @endif
                </p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            {{ $this->testAssistantAction }}
            {{ $this->assistantAction }}
        </div>
    </div>

    <ul class="text-ink-soft flex list-disc flex-col gap-1.5 ps-5 text-sm">
        <li>It sees what your role sees, and starts with the tools that suit the screen you are on.</li>
        <li>It can prepare a note, a contact detail, a new donor, or a draft gift. You read what would be saved, and nothing is saved unless you agree.</li>
        <li>Posting, receipts, refunds, charges, users, and settings stay with people.</li>
        <li>A conversation ends with your sign-in, and is let go {{ $keptHours }} hours after you last use it. What it looked up stays in the activity log, under Safety & Activity.</li>
    </ul>
</section>

@if ($managesSettings && ! $isDemo)
    <section class="dos-card flex flex-col gap-4 p-6" data-assistant-provider>
        <div class="flex flex-col gap-1">
            <h2 class="font-display text-ink text-lg font-semibold">AI provider</h2>
            <p class="text-ink-muted text-sm">Set on the server, in the same place as your payment keys. DonorOS never stores or shows a key.</p>
        </div>

        @if ($misconfigured !== null)
            <p class="text-danger-700 dark:text-danger-400 text-sm">{{ $misconfigured }}</p>
        @else
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div class="flex items-center justify-between gap-3 rounded-lg bg-gray-950/3 px-3 py-2 dark:bg-white/5">
                    <dt class="text-ink-soft">{{ $driver->label() }}</dt>
                    <dd><x-filament::badge :color="$isConnected ? 'success' : 'warning'">{{ $isConnected ? 'Connected' : 'Not connected' }}</x-filament::badge></dd>
                </div>
                <div class="flex items-center justify-between gap-3 rounded-lg bg-gray-950/3 px-3 py-2 dark:bg-white/5">
                    <dt class="text-ink-soft">Model</dt>
                    <dd class="dos-code text-ink truncate">{{ $driver->model() ?: 'Not chosen' }}</dd>
                </div>
            </dl>

            @unless ($isConnected)
                <dl class="flex flex-col gap-2 text-sm" data-assistant-variables>
                    @foreach ($driver->connectionSettings() as $variable => $meaning)
                        <div>
                            <dt class="dos-code text-ink">{{ $variable }}</dt>
                            <dd class="text-ink-muted">{{ $meaning }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endunless

            <p class="text-ink-soft text-sm">
                To answer a question, {{ $driver->label() }} is sent the question, your organization's name, the role of the person asking, and what the tools look up: donors' names, contact details, gifts, and notes, as far as the question needs them. Read how it keeps and uses what it is sent before you turn this on.
            </p>
        @endif
    </section>

    <section class="dos-card flex flex-col gap-4 p-6" data-assistant-usage>
        <div class="flex flex-col gap-1">
            <h2 class="font-display text-ink text-lg font-semibold">This month</h2>
            <p class="text-ink-muted text-sm">An estimate, from the tokens the provider reports and the price it lists. Its own bill is the one that counts.</p>
        </div>

        <dl class="grid gap-4 sm:grid-cols-3">
            <div>
                <dt class="dos-eyebrow">Estimated cost</dt>
                <dd class="dos-figure text-2xl">{{ $month->requests > 0 && $month->unpriced === $month->requests ? 'Not known' : $money->format($month->costCents()) }}</dd>
            </div>
            <div>
                <dt class="dos-eyebrow">{{ $month->limitCents === null ? 'Monthly limit' : 'Left of '.$money->format($month->limitCents) }}</dt>
                <dd class="dos-figure text-2xl">{{ $month->limitCents === null ? 'None' : $money->format($month->leftCents()) }}</dd>
            </div>
            <div>
                <dt class="dos-eyebrow">Tokens</dt>
                <dd class="dos-figure text-2xl">{{ number_format($month->tokens) }}</dd>
            </div>
        </dl>

        @if ($month->percent() !== null)
            <x-meter :percent="$month->percent()" label="This month's limit used" />
        @endif

        @if ($month->hasReachedLimit())
            <p class="text-warning-700 dark:text-warning-400 text-sm">The limit is reached. The assistant answers again next month, or once you raise it.</p>
        @elseif (! $month->isPriced())
            <p class="text-ink-muted text-sm">{{ number_format($month->unpriced) }} of {{ number_format($month->requests) }} requests went to a model whose price DonorOS does not know. Set DONOROS_ASSISTANT_INPUT_PRICE and DONOROS_ASSISTANT_OUTPUT_PRICE on the server to count them.</p>
        @endif
    </section>
@endif
