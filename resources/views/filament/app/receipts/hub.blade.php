@php
    use App\Enums\ReceiptRunStatus;
    use App\Livewire\ReceiptsWaiting;
@endphp

<x-filament-panels::page>
    <div class="flex flex-col gap-6" @if ($hasPending || $waitingToBeEmailed > 0) wire:poll.4s @endif>
        @if (! $ready)
            @include('filament.app.receipts.readiness')
        @endif

        @if ($notEmailed > 0)
            <div class="dos-card ring-warning-600/30 dark:ring-warning-400/30 flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm" data-receipts-not-emailed-notice>
                <div>
                    <p class="text-ink font-medium tabular-nums">
                        {{ number_format($notEmailed) }} {{ $notEmailed === 1 ? 'receipt' : 'receipts' }} could not be emailed in the last {{ $notEmailedDays }} days
                    </p>
                    <p class="text-ink-soft">
                        The mail provider did not accept {{ $notEmailed === 1 ? 'the message' : 'the messages' }}. Whoever looks after your server can find the reason in its log.
                    </p>
                </div>
                {{ $this->notEmailedAction }}
            </div>
        @endif

        @if ($waitingToBeEmailed > 0)
            <p class="text-ink-soft text-sm tabular-nums" data-receipts-waiting-to-be-emailed>
                {{ number_format($waitingToBeEmailed) }} {{ $waitingToBeEmailed === 1 ? 'receipt is' : 'receipts are' }} waiting to be emailed.
            </p>
        @endif

        <div class="grid gap-4 page-lg:grid-cols-3">
            <section class="dos-card flex flex-col gap-3 p-5">
                <h2 class="dos-eyebrow">Unacknowledged gifts</h2>
                <livewire:receipts-waiting :what="ReceiptsWaiting::GIFTS" />
                <div class="mt-auto">{{ $this->issueUnacknowledgedAction }}</div>
            </section>

            <section class="dos-card flex flex-col gap-3 p-5">
                <h2 class="dos-eyebrow">A posted batch</h2>
                <livewire:receipts-waiting :what="ReceiptsWaiting::BATCHES" />
                <div class="mt-auto">{{ $this->issueBatchAction }}</div>
            </section>

            <section class="dos-card flex flex-col gap-3 p-5">
                <h2 class="dos-eyebrow">Year-end statements</h2>
                <p class="font-display text-ink text-2xl font-semibold tracking-tight">By tax year</p>
                <p class="text-ink-soft text-sm">One statement for each donor's giving in a calendar year, joint for a household.</p>
                <div class="mt-auto">{{ $this->issueStatementsAction }}</div>
            </section>
        </div>

        <section class="dos-card relative overflow-x-auto" aria-labelledby="runs-heading">
            <h2 id="runs-heading" class="dos-eyebrow px-5 pt-4 pb-3">Runs</h2>

            @if ($runs->isEmpty())
                <p class="text-ink-muted px-5 pb-6 text-sm">No run has been started yet.</p>
            @else
                <table class="w-full text-sm" data-receipt-runs>
                    <thead>
                        <tr class="border-hairline border-y text-left">
                            <th class="dos-eyebrow px-5 py-2 font-medium">Run</th>
                            <th class="dos-eyebrow px-3 py-2 font-medium">Status</th>
                            <th class="dos-eyebrow px-3 py-2 text-right font-medium">Issued</th>
                            <th class="dos-eyebrow px-3 py-2 text-right font-medium">To email</th>
                            <th class="dos-eyebrow px-3 py-2 text-right font-medium">To print</th>
                            <th class="dos-eyebrow px-3 py-2 text-right font-medium">Held back</th>
                            <th class="px-5 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-hairline divide-y">
                        @foreach ($runs as $run)
                            <tr wire:key="run-{{ $run->id }}">
                                <td class="px-5 py-2.5">
                                    <span class="text-ink font-medium">{{ $run->subject() }}</span>
                                    <span class="text-ink-muted block text-xs">
                                        {{ $run->created_at?->format('M j, Y g:i a') }}{{ $run->createdBy === null ? '' : " · {$run->createdBy->name}" }}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5">
                                    <x-filament::badge :color="$run->status->getColor()">{{ $run->status->getLabel() }}</x-filament::badge>
                                    @if ($run->isListing())
                                        <span class="text-ink-muted mt-1 block text-xs tabular-nums">Listing recipients: {{ number_format($run->recipient_count) }} so far</span>
                                    @elseif ($run->status === ReceiptRunStatus::Running && $run->recipient_count > 0)
                                        <span class="text-ink-muted mt-1 block text-xs tabular-nums">{{ number_format($run->issued_count + $run->held_count + $run->failed_count) }} of {{ number_format($run->recipient_count) }}</span>
                                    @endif
                                </td>
                                <td class="text-ink px-3 py-2.5 text-right tabular-nums">{{ number_format($run->issued_count) }}</td>
                                <td class="text-ink-soft px-3 py-2.5 text-right tabular-nums">{{ number_format($run->emailed_count) }}</td>
                                <td class="text-ink-soft px-3 py-2.5 text-right tabular-nums">{{ number_format($run->print_count) }}</td>
                                <td @class(['px-3 py-2.5 text-right tabular-nums', 'text-warning-700 dark:text-warning-400 font-medium' => $run->held_count + $run->failed_count > 0, 'text-ink-soft' => $run->held_count + $run->failed_count === 0])>{{ number_format($run->held_count + $run->failed_count) }}</td>
                                <td class="px-5 py-2.5 text-right whitespace-nowrap">
                                    <span class="inline-flex items-center gap-4">
                                        @if ($run->exceptions !== [])
                                            {{ ($this->exceptionsAction)(['run' => $run->id]) }}
                                        @endif
                                        @if ($run->print_count > 0)
                                            <a href="{{ route('filament.app.receipt-runs.packet', ['run' => $run]) }}" class="dos-link text-sm">Download PDF to print</a>
                                        @endif
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>
</x-filament-panels::page>
