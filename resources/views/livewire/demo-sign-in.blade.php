{{--
    The demo accounts, on the sign-in page of a public demo. Choosing one
    signs the visitor in as it.
--}}
<section class="flex flex-col gap-4" aria-label="Demo accounts" data-demo-sign-in>
    <ul class="border-hairline divide-hairline flex flex-col divide-y border-y">
        @foreach ($accounts as $account)
            <li>
                <button
                    type="button"
                    wire:click="signIn('{{ $account->value }}')"
                    wire:loading.attr="disabled"
                    class="group hover:bg-canvas focus-visible:outline-primary-600 dark:focus-visible:outline-primary-400 -mx-3 flex w-[calc(100%+1.5rem)] cursor-pointer flex-col gap-x-6 gap-y-2 rounded-md px-3 py-4 text-start transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 disabled:cursor-wait disabled:opacity-60 sm:flex-row sm:items-center dark:hover:bg-white/5"
                    data-demo-account="{{ $account->value }}"
                >
                    <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="text-ink text-base font-semibold">{{ $account->label() }}</span>
                        <span class="text-ink-soft text-sm">{{ $account->description() }}</span>
                    </span>
                    <span class="ring-field text-primary-600 dark:text-primary-300 group-hover:bg-primary-600 group-hover:ring-primary-600 bg-panel inline-flex shrink-0 items-center self-start rounded-lg px-3.5 py-2 text-sm font-medium ring-1 transition-colors group-hover:text-white sm:self-center">
                        Sign in
                    </span>
                </button>
            </li>
        @endforeach
    </ul>

    <p class="text-ink-muted text-sm">
        Change anything you like. The sample data is put back every {{ $resetHours }} hours, nothing is emailed, and no card is charged.
    </p>
</section>
