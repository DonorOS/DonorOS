@php
    use App\Enums\AssistantDecision;
    use App\Enums\AssistantMessageKind;
    use App\Enums\AssistantStatus;
    use App\Actions\Assistant\AskAssistantAction;
@endphp

{{--
    The assistant's panel. It is a part of the page and not a dialog: on a wide
    screen it stands beside the work, which stays in reach, and on a phone it
    covers it. The browser remembers whether it was left open.

    A button that goes away once it is pressed asks for its work with an event,
    because what it began would lose its place in the page with it.
--}}
<aside
    id="assistant"
    role="complementary"
    aria-label="Assistant"
    class="dos-assistant"
    x-data="{
        open: false,
        running: false,
        waiting: false,
        lost: false,
        stepping: null,
        init() {
            this.$wire.$intercept('step', ({ action }) => (this.stepping = action))
            this.$watch('open', (open) => {
                document.documentElement.classList.toggle('dos-assistant-open', open)
                window.dispatchEvent(new CustomEvent('assistant-toggled', { detail: open }))
            })

            if (this.remembered() === 'open' && window.matchMedia('(min-width: 80rem)').matches) {
                this.show(false)
            }
        },
        remembered() {
            try { return localStorage.getItem('donoros:assistant') } catch { return null }
        },
        remember(state) {
            try { localStorage.setItem('donoros:assistant', state) } catch {}
        },
        async show(focus = true) {
            this.open = true
            this.remember('open')
            await this.$wire.open().catch(() => (this.lost = true))
            this.toEnd()
            if (focus) this.$nextTick(() => this.$refs.question?.focus())
            this.run()
        },
        hide() {
            this.open = false
            this.remember('closed')
            document.querySelector('[data-assistant-button]')?.focus()
        },
        toggle() {
            this.open ? this.hide() : this.show()
        },
        toEnd() {
            this.$nextTick(() => this.$refs.thread?.scrollTo({ top: this.$refs.thread.scrollHeight }))
        },
        async run(again = false) {
            if (this.running) return

            this.running = true
            this.lost = false

            while (again || this.$wire.status === 'working') {
                try {
                    const moved = await this.$wire.step(again)
                    again = false
                    this.waiting = ! moved
                    this.toEnd()
                    if (! moved) await new Promise((next) => setTimeout(next, 2000))
                } catch {
                    this.lost = ! this.stepping?.isCancelled()
                    break
                }
            }

            this.waiting = false
            this.running = false
        },
        async send(action, argument) {
            if (this.running) return
            await this.$wire[action](argument).catch(() => (this.lost = true))
            this.toEnd()
            this.run()
        },
        async stop() {
            this.stepping?.cancel()
            await this.$wire.stop().catch(() => (this.lost = true))
        },
    }"
    x-on:assistant-toggle.window="toggle()"
    x-on:assistant-send="send($event.detail.action, $event.detail.argument)"
    x-on:assistant-retry="run($event.detail)"
    x-on:assistant-stop="stop()"
    x-on:keydown.escape="hide()"
    x-bind:class="open || 'hidden'"
    x-cloak
    wire:ignore.self
>
    @if ($isShown)
        <header class="border-hairline flex items-center gap-2 border-b px-4 py-3">
            <div class="min-w-0 flex-1">
                <h2 class="font-display text-ink text-base font-semibold">Assistant</h2>
                <p class="text-ink-muted truncate text-xs" data-assistant-screen>Looking at: {{ $title }}</p>
            </div>

            @if ($messages->isNotEmpty())
                <button type="button" class="dos-icon-button" title="Start a new conversation" x-on:click="stepping?.cancel(); $wire.startOver()" data-assistant-start-over>
                    <x-filament::icon icon="heroicon-o-pencil-square" class="size-5" />
                    <span class="sr-only">Start a new conversation</span>
                </button>
            @endif

            <button type="button" class="dos-icon-button" title="Close" x-on:click="hide()">
                <x-filament::icon icon="heroicon-o-x-mark" class="size-5" />
                <span class="sr-only">Close the assistant</span>
            </button>
        </header>

        <div class="flex-1 overflow-y-auto overscroll-contain px-4 py-4" x-ref="thread" tabindex="0" aria-label="Conversation">
            <div class="flex flex-col gap-4" aria-live="polite">
                @if ($messages->isEmpty())
                    <p class="text-ink-soft text-sm text-pretty">
                        Ask about what is on your screen, or anything in DonorOS your role can see. It can prepare a note, a contact detail, or a draft gift, and saves nothing until you say so.
                    </p>
                @endif

                @foreach ($messages as $message)
                    @php($content = $message->content)
                    @continue($message->kind === AssistantMessageKind::Reply && $content['text'] === '' && $content['calls'] !== [])
                    @continue($message->kind === AssistantMessageKind::Lookup && ($content['label'] === null || $content['is_error']))

                    <div wire:key="assistant-{{ $message->id }}" data-assistant-message="{{ $message->kind->value }}">
                        @switch($message->kind)
                            @case(AssistantMessageKind::Question)
                                <p class="bg-rail text-ink ml-8 w-fit max-w-full justify-self-end rounded-xl px-3 py-2 text-sm break-words whitespace-pre-line dark:bg-white/6"><span class="sr-only">You asked: </span>{{ $content['text'] }}</p>
                                @break

                            @case(AssistantMessageKind::Reply)
                                @if ($content['text'] !== '')
                                    <div class="dos-answer">{{ $markdown->toHtml($content['text']) }}</div>
                                @elseif ($content['declined'])
                                    <p class="text-ink-muted text-sm">{{ $provider }} would not answer that. Try asking it another way.</p>
                                @else
                                    <p class="text-ink-muted text-sm">No answer came back. Try asking it another way.</p>
                                @endif

                                @if ($content['cut_short'])
                                    <p class="text-ink-muted mt-2 text-xs">The answer ran out of room. Ask for less at a time.</p>
                                @endif
                                @break

                            @case(AssistantMessageKind::Lookup)
                                <p class="text-ink-muted flex items-center gap-1.5 text-xs">
                                    <x-filament::icon icon="heroicon-m-check" class="text-success-700 dark:text-success-400 size-3.5" />
                                    Looked at {{ $content['label'] }}
                                </p>
                                @break

                            @case(AssistantMessageKind::Draft)
                                <div class="dos-card flex flex-col gap-3 p-4" data-assistant-draft="{{ $message->decision?->value }}">
                                    <p class="text-ink text-sm font-semibold">{{ $content['proposal']['title'] }}</p>

                                    @if ($content['proposal']['details'] !== [])
                                        <dl class="flex flex-col gap-2 text-sm">
                                            @foreach ($content['proposal']['details'] as $name => $value)
                                                <div>
                                                    <dt class="dos-eyebrow">{{ $name }}</dt>
                                                    <dd class="text-ink-soft break-words whitespace-pre-line">{{ $value }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    @endif

                                    @switch($message->decision)
                                        @case(AssistantDecision::Pending)
                                            <div class="flex flex-wrap items-center gap-2">
                                                <x-filament::button size="sm" x-on:click="$dispatch('assistant-send', { action: 'saveDraft', argument: {{ $message->id }} })">{{ $content['proposal']['confirm'] }}</x-filament::button>
                                                <x-filament::button size="sm" color="gray" x-on:click="$dispatch('assistant-send', { action: 'declineDraft', argument: {{ $message->id }} })">Don't save</x-filament::button>
                                            </div>
                                            @break

                                        @case(AssistantDecision::Saved)
                                            <p class="flex flex-wrap items-center gap-x-1.5 text-sm">
                                                <x-filament::icon icon="heroicon-m-check-circle" class="text-success-700 dark:text-success-400 size-4" />
                                                <span class="text-ink-soft">Saved.</span>
                                                @if ($content['review_url'] ?? null)
                                                    <a href="{{ $content['review_url'] }}" class="dos-link">Review it</a>
                                                @endif
                                            </p>
                                            @break

                                        @case(AssistantDecision::Refused)
                                            <p class="text-danger-700 dark:text-danger-400 text-sm">Not saved. {{ $content['answer'] }}</p>
                                            @break

                                        @default
                                            <p class="text-ink-muted text-sm">Not saved.</p>
                                    @endswitch
                                </div>
                                @break
                        @endswitch
                    </div>
                @endforeach

                @if ($status === AssistantStatus::Working->value)
                    <p class="text-ink-muted flex items-center gap-2 text-sm" x-show="! lost" wire:key="assistant-working" data-assistant-working>
                        <span class="bg-success-600 dark:bg-success-400 size-2 rounded-full motion-safe:animate-pulse" aria-hidden="true"></span>
                        <span x-text="waiting ? 'Waiting for a turn' : 'Looking into it'">Looking into it</span>
                    </p>
                @endif

                @if ($status === AssistantStatus::Stalled->value)
                    <div class="bg-sun text-ink flex flex-col items-start gap-2 rounded-xl p-3 text-sm" wire:key="assistant-stalled" data-assistant-problem>
                        <p>{{ $problem }}</p>
                        <x-filament::button size="sm" color="gray" x-on:click="$dispatch('assistant-retry', true)">Try again</x-filament::button>
                    </div>
                @endif

                <div class="bg-sun text-ink flex flex-col items-start gap-2 rounded-xl p-3 text-sm" x-show="lost" x-cloak wire:key="assistant-lost">
                    <p>The connection to DonorOS was lost. Nothing you were shown was saved without you.</p>
                    <x-filament::button size="sm" color="gray" x-on:click="$dispatch('assistant-retry', false)">Try again</x-filament::button>
                </div>
            </div>
        </div>

        <footer class="border-hairline flex flex-col gap-2 border-t px-4 py-3">
            @if ($starters !== [] && $status !== AssistantStatus::Working->value)
                <div class="flex flex-wrap gap-1.5" data-assistant-starters>
                    @foreach ($starters as $starter)
                        <button type="button" class="dos-starter" x-on:click="$dispatch('assistant-send', { action: 'start', argument: '{{ $starter->value }}' })">{{ $starter->getLabel() }}</button>
                    @endforeach
                </div>
            @endif

            @if ($notice !== null)
                <p class="text-danger-700 dark:text-danger-400 text-sm" role="alert" data-assistant-notice>{{ $notice }}</p>
            @endif

            <form class="flex items-end gap-2" x-on:submit.prevent="send('ask')">
                <label class="sr-only" for="assistant-question">Ask the assistant</label>
                <textarea
                    id="assistant-question"
                    x-ref="question"
                    wire:model="question"
                    rows="2"
                    maxlength="{{ AskAssistantAction::LONGEST }}"
                    placeholder="Ask about this screen"
                    class="dos-assistant-field"
                    x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); $el.form.requestSubmit() }"
                ></textarea>

                @if ($status === AssistantStatus::Working->value)
                    <x-filament::button color="gray" x-on:click="$dispatch('assistant-stop')" data-assistant-stop>Stop</x-filament::button>
                @else
                    <x-filament::button type="submit" x-bind:disabled="running">Ask</x-filament::button>
                @endif
            </form>

            <p class="text-ink-muted text-xs text-pretty">
                @if ($isDemo)
                    On this demo, the answers are written from the sample data, and no AI provider is asked.
                @else
                    Your question, and what it takes to answer it, go to {{ $provider }}. Check what matters before you rely on it.
                @endif
            </p>

            @if ($month !== null && $month->requests > 0)
                <div class="flex flex-col gap-1.5" data-assistant-month>
                    <p class="text-ink-muted text-xs tabular-nums">
                        @if ($month->limitCents !== null)
                            About {{ $money->format($month->costCents()) }} of {{ $money->format($month->limitCents) }} used this month
                        @elseif ($month->isPriced())
                            About {{ $money->format($month->costCents()) }} used this month
                        @else
                            {{ number_format($month->tokens) }} tokens used this month
                        @endif
                    </p>
                    @if ($month->percent() !== null)
                        <x-meter :percent="$month->percent()" label="This month's limit used" />
                    @endif
                </div>
            @endif
        </footer>
    @endif
</aside>
