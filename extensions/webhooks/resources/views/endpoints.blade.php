@inject('demo', \App\Contracts\Extensions\PublicDemo::class)

<x-filament-panels::page>
    @if ($demo->isEnabled())
        <p class="dos-card text-ink-soft max-w-3xl p-4 text-sm" role="note" data-demo-webhooks>
            <span class="text-ink font-medium">Nothing is sent from the public demo.</span>
            An endpoint is saved and its events are recorded as they would be, and each delivery is marked simulated.
        </p>
    @endif

    @if ($this->revealed !== null)
        {{-- A signing secret, shown this once. --}}
        <section class="dos-card flex flex-col gap-3 p-5 text-sm" aria-labelledby="signing-secret-heading" data-signing-secret x-data="{ copied: false }">
            <div class="flex flex-col gap-1">
                <h2 id="signing-secret-heading" class="text-ink font-medium">Signing secret for {{ $this->revealed['name'] }}</h2>
                <p class="text-ink-soft">
                    Copy it into the receiver now. It is not shown again. If it is lost, rotate the secret to get a new one.
                </p>
            </div>

            <div class="flex items-center gap-2">
                <x-filament::input.wrapper class="min-w-0 flex-1">
                    <x-filament::input
                        type="text"
                        readonly
                        :value="$this->revealed['secret']"
                        class="font-mono"
                        x-ref="value"
                        x-on:focus="$el.select()"
                        aria-label="Signing secret"
                    />
                </x-filament::input.wrapper>
                <x-filament::button
                    color="gray"
                    x-on:click="$refs.value.select(); window.navigator.clipboard?.writeText($refs.value.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                >
                    <span x-show="! copied">Copy</span>
                    <span x-show="copied" x-cloak>Copied</span>
                </x-filament::button>
                <x-filament::button color="gray" outlined wire:click="dismissSecret">Done</x-filament::button>
            </div>
        </section>
    @endif

    {{ $this->table }}

    <p class="text-ink-muted max-w-3xl text-sm">
        Each request is signed. Its <span class="dos-code">X-DonorOS-Signature</span> header holds
        <span class="dos-code">v1=</span> and the HMAC-SHA256 of the timestamp, a full stop, and the body, under the endpoint's secret.
        A request that fails is tried again for about nine hours.
    </p>
</x-filament-panels::page>
