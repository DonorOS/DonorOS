{{--
    The demo accounts, on the sign-in page of a public demo. Choosing one
    signs the visitor in as it.
--}}
<section class="flex flex-col gap-4" aria-label="Demo accounts" data-demo-sign-in>
    <ul class="flex flex-col gap-3">
        @foreach ($accounts as $account)
            <li>
                <button
                    type="button"
                    wire:click="signIn('{{ $account->value }}')"
                    wire:loading.attr="disabled"
                    class="group ring-hairline hover:bg-mint hover:ring-primary-600/30 focus-visible:outline-primary-600 dark:focus-visible:outline-primary-400 flex w-full cursor-pointer items-start gap-4 rounded-2xl p-4 text-start ring-1 transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-wait disabled:opacity-60 sm:items-center"
                    data-demo-account="{{ $account->value }}"
                >
                    <span class="dos-tile size-11">
                        <x-filament::icon :icon="$account->icon()" class="size-6" />
                    </span>
                    <span class="flex min-w-0 flex-1 flex-col gap-x-6 gap-y-3 sm:flex-row sm:items-center">
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="font-display text-ink text-lg leading-snug font-bold">{{ $account->label() }}</span>
                            <span class="text-ink-soft text-sm">{{ $account->description() }}</span>
                        </span>
                        <span class="ring-field text-primary-600 dark:text-primary-200 group-hover:bg-primary-600 group-hover:ring-primary-600 bg-panel inline-flex shrink-0 items-center self-start rounded-lg px-3.5 py-2 text-sm font-semibold ring-1 transition-colors group-hover:text-white sm:self-center">
                            Sign in
                        </span>
                    </span>
                </button>
            </li>
        @endforeach
    </ul>

    <p class="text-ink-muted text-sm">
        Change anything you like. The sample data is put back every {{ $resetHours }} hours, nothing is emailed, and no card is charged.
    </p>
</section>
