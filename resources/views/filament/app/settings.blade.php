@php
    use App\Enums\GatewayMode;
@endphp

<x-filament-panels::page>
    <div class="flex max-w-3xl flex-col gap-6">
        <form wire:submit="save" class="flex flex-col gap-6">
            {{ $this->form }}

            <div>
                <x-filament::button type="submit">Save settings</x-filament::button>
            </div>
        </form>

        <x-filament::section data-payments>
            <x-slot name="heading">Payments and integrations</x-slot>
            <x-slot name="description">
                {{ count($gateways) === 1 ? $gateways[0]->label.' takes the payment.' : 'A payment gateway takes each payment.' }}
                DonorOS receives its events and records the gifts, and never sees a card or bank account number.
            </x-slot>

            <div class="flex flex-col gap-6 text-sm">
                {{-- The gateway the giving pages use comes first, then any other that is still connected. --}}
                <div class="divide-hairline flex flex-col gap-6 divide-y">
                    @foreach ($gateways as $gateway)
                        <div
                            @class(['flex flex-col gap-6', 'pt-6' => ! $loop->first])
                            wire:key="gateway-{{ $gateway->provider }}"
                            data-gateway="{{ $gateway->provider }}"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div class="flex flex-col gap-1">
                                    <div class="flex items-center gap-3">
                                        <span class="text-ink font-medium">{{ $gateway->label }}</span>
                                        <x-filament::badge :color="$gateway->mode->getColor()" data-gateway-mode>{{ $gateway->mode->getLabel() }}</x-filament::badge>
                                    </div>
                                    @if (count($gateways) > 1)
                                        <p class="text-ink-muted" data-gateway-role>
                                            {{ $gateway->isDefault
                                                ? 'The giving pages hand donors to this gateway.'
                                                : 'Still connected. Recurring gifts that began here, and refunds of its gifts, are recorded as they arrive.' }}
                                        </p>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    {{ ($this->testConnectionAction)(['provider' => $gateway->provider]) }}
                                    @if ($gateway->isDefault && $this->createGivingLinkAction->isVisible())
                                        {{ $this->createGivingLinkAction }}
                                    @endif
                                </div>
                            </div>

                            {{-- The driver names its own environment variables. One that names none is described in general terms. --}}
                            @if ($gateway->mode === GatewayMode::NotConfigured)
                                <p class="text-ink-soft" data-gateway-setup>
                                    {{ $gateway->label }} is not connected yet, and everything else works without it. To connect,
                                    @if ($gateway->settings->variables === [])
                                        set its keys in the environment as its documentation describes,
                                    @else
                                        set
                                        @foreach ($gateway->settings->variables as $variable)
                                            <span class="dos-code">{{ $variable }}</span>{{ $loop->last ? '' : ($loop->remaining > 1 ? ',' : ($loop->count > 2 ? ', and' : ' and')) }}
                                        @endforeach
                                        in the environment,
                                    @endif
                                    then add the address below as a webhook endpoint in {{ $gateway->label }}.
                                </p>
                            @elseif (! $gateway->canVerifyWebhooks)
                                <p class="text-warning-700 dark:text-warning-400" data-gateway-setup>
                                    The webhook signing secret is not set, so events are refused.
                                    @if ($gateway->settings->webhookSecret === null)
                                        Set it in the environment as the documentation for {{ $gateway->label }} describes.
                                    @else
                                        Set <span class="dos-code">{{ $gateway->settings->webhookSecret }}</span> in the environment.
                                    @endif
                                </p>
                            @endif

                            <div class="flex flex-col gap-2">
                                <label for="webhook-url-{{ $gateway->provider }}" class="text-ink font-medium">Webhook endpoint</label>
                                <div class="flex items-center gap-2" x-data="{ copied: false }">
                                    <x-filament::input.wrapper class="min-w-0 flex-1">
                                        <x-filament::input
                                            id="webhook-url-{{ $gateway->provider }}"
                                            type="text"
                                            readonly
                                            :value="$gateway->webhookUrl"
                                            class="font-mono"
                                            x-ref="value"
                                            x-on:focus="$el.select()"
                                        />
                                    </x-filament::input.wrapper>
                                    <x-filament::button
                                        color="gray"
                                        x-on:click="$refs.value.select(); window.navigator.clipboard?.writeText($refs.value.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                                    >
                                        <span x-show="! copied">Copy</span>
                                        <span x-show="copied" x-cloak>Copied</span>
                                    </x-filament::button>
                                </div>
                                <details class="text-ink-soft">
                                    <summary class="dos-link cursor-pointer">Events to send to this endpoint</summary>
                                    <ul class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                                        @foreach ($gateway->events as $event)
                                            <li class="dos-code">{{ $event }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($givingLinkUrl !== null)
                    <div class="flex flex-col gap-2" data-giving-link>
                        <label for="giving-link" class="text-ink font-medium">Giving link</label>
                        <div class="flex items-center gap-2" x-data="{ copied: false }">
                            <x-filament::input.wrapper class="min-w-0 flex-1">
                                <x-filament::input
                                    id="giving-link"
                                    type="text"
                                    readonly
                                    :value="$givingLinkUrl"
                                    class="font-mono"
                                    x-ref="value"
                                    x-on:focus="$el.select()"
                                />
                            </x-filament::input.wrapper>
                            <x-filament::button
                                color="gray"
                                x-on:click="$refs.value.select(); window.navigator.clipboard?.writeText($refs.value.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                            >
                                <span x-show="! copied">Copy</span>
                                <span x-show="copied" x-cloak>Copied</span>
                            </x-filament::button>
                        </div>
                        <p class="text-ink-muted text-xs">Share this link with donors. It stays in {{ $gateways[0]->label }}, where it can be turned off.</p>
                    </div>
                @endif

                <div class="flex flex-col gap-2">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-ink font-medium">Recent webhook activity</h3>
                        @if ($failedEvents > 0)
                            <span class="text-warning-700 dark:text-warning-400 text-xs tabular-nums">
                                {{ number_format($failedEvents) }} {{ $failedEvents === 1 ? 'event needs' : 'events need' }} attention
                            </span>
                        @endif
                    </div>

                    @if ($events->isEmpty())
                        <p class="text-ink-muted">No event has been received yet.</p>
                    @else
                        <div class="ring-hairline relative overflow-x-auto rounded-lg ring-1">
                            <table class="w-full text-sm" data-webhook-activity>
                                <thead>
                                    <tr class="border-hairline border-b text-left">
                                        <th class="dos-eyebrow px-3 py-2 font-medium">Received</th>
                                        @if ($namesGateways)
                                            <th class="dos-eyebrow px-3 py-2 font-medium">Gateway</th>
                                        @endif
                                        <th class="dos-eyebrow px-3 py-2 font-medium">Event</th>
                                        <th class="dos-eyebrow px-3 py-2 font-medium">Result</th>
                                        <th class="px-3 py-2"><span class="sr-only">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-hairline divide-y">
                                    @foreach ($events as $event)
                                        <tr wire:key="webhook-{{ $event->id }}" class="align-top">
                                            <td class="text-ink-soft px-3 py-2 whitespace-nowrap tabular-nums">{{ $event->received_at->format('M j, g:i a') }}</td>
                                            @if ($namesGateways)
                                                <td class="text-ink-soft px-3 py-2 whitespace-nowrap" data-event-gateway>{{ $gatewayLabels[$event->provider] ?? $event->provider }}</td>
                                            @endif
                                            <td class="px-3 py-2">
                                                <span class="dos-code text-ink">{{ $event->type }}</span>
                                                @if ($event->summary !== null || $event->error !== null)
                                                    <span class="text-ink-soft mt-0.5 block">{{ $event->error ?? $event->summary }}</span>
                                                @endif
                                            </td>
                                            <td class="px-3 py-2">
                                                <div class="w-max">
                                                    <x-filament::badge :color="$event->status->getColor()">{{ $event->status->getLabel() }}</x-filament::badge>
                                                </div>
                                            </td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                                @if ($event->canBeRetried())
                                                    {{ ($this->retryEventAction)(['event' => $event->id]) }}
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
