{{--
    The demo accounts, on the sign-in page of a public demo. Choosing one
    signs the visitor in as it.
--}}
<section class="flex flex-col gap-3" aria-labelledby="demo-sign-in-heading" data-demo-sign-in>
    <div class="flex flex-col gap-1">
        <h2 id="demo-sign-in-heading" class="text-ink text-sm font-medium">Choose a role to explore</h2>
        <p class="text-ink-muted text-sm">This is a public demo on sample data. No password is needed.</p>
    </div>

    <ul class="flex flex-col gap-2">
        @foreach ($accounts as $account)
            <li>
                <button
                    type="button"
                    wire:click="signIn('{{ $account->value }}')"
                    wire:loading.attr="disabled"
                    class="ring-hairline bg-canvas hover:bg-rail focus-visible:ring-primary-600 flex w-full items-center gap-3 rounded-lg px-3.5 py-2.5 text-start ring-1 transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:opacity-60 dark:bg-white/5 dark:hover:bg-white/10"
                    data-demo-account="{{ $account->value }}"
                >
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span class="text-ink text-sm font-medium">{{ $account->label() }}</span>
                        <span class="text-ink-muted text-xs">{{ $account->description() }}</span>
                    </span>
                    <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::OutlinedArrowRight" class="text-ink-muted size-4 shrink-0" />
                </button>
            </li>
        @endforeach
    </ul>

    <p class="text-ink-muted border-hairline border-t pt-3 text-xs">
        Or sign in below with an account you were invited to.
    </p>
</section>
