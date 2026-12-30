@php
    use App\Enums\ReceiptType;

    $receipts ??= $getState();
@endphp

@if ($receipts->isEmpty())
    <p class="text-ink-muted text-sm">No receipt has been issued yet.</p>
@else
    <ul class="divide-hairline flex flex-col divide-y text-sm" data-receipt-history>
        @foreach ($receipts as $receipt)
            <li wire:key="receipt-{{ $receipt->id }}" class="flex flex-col gap-1 py-2.5 first:pt-0 last:pb-0">
                <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                    <span class="flex flex-wrap items-center gap-2">
                        <span @class(['dos-code text-ink font-medium', 'line-through' => $receipt->isVoided()])>No. {{ $receipt->formattedNumber() }}</span>
                        <span class="text-ink-soft">{{ $receipt->type === ReceiptType::AnnualStatement ? $receipt->taxYear().' statement' : 'Receipt' }}</span>
                        @if ($receipt->isVoided())
                            <span class="dos-pill">Void</span>
                        @endif
                    </span>
                    <span class="text-ink-muted tabular-nums">{{ $receipt->issued_at->format('M j, Y') }}</span>
                </div>

                <p class="text-ink-muted text-xs">
                    @if ($receipt->emailed_at !== null)
                        Emailed to {{ $receipt->emailed_to }} on {{ $receipt->emailed_at->format('M j, Y') }}
                        @if ($receipt->isWaitingToBeEmailed())
                            · Waiting to be emailed again since {{ $receipt->email_queued_at->format('M j, Y g:i a') }}
                        @endif
                    @elseif ($receipt->isWaitingToBeEmailed())
                        Waiting to be emailed since {{ $receipt->email_queued_at->format('M j, Y g:i a') }}
                    @else
                        {{ $receipt->delivery_method->getLabel() }}
                    @endif
                    @if ($receipt->isVoided())
                        · Voided {{ $receipt->voided_at->format('M j, Y') }}: {{ $receipt->void_reason }}
                        @if ($receipt->replacedBy !== null)
                            · Replaced by No. {{ $receipt->replacedBy->formattedNumber() }}
                        @endif
                    @endif
                </p>

                @if ($receipt->couldNotBeEmailed() && ! $receipt->isVoided())
                    <p class="text-warning-700 dark:text-warning-400 text-xs font-medium" data-receipt-email-failed>
                        Could not be emailed on {{ $receipt->email_failed_at->format('M j, Y') }}. Send it again, or download the PDF to print and mail.
                    </p>
                @endif

                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <a href="{{ route('filament.app.receipts.pdf', ['receipt' => $receipt]) }}" class="dos-link text-sm">Download PDF</a>
                    @if (! $receipt->isVoided())
                        @if ($this->resendReceiptAction->isVisible())
                            {{ ($this->resendReceiptAction)(['receipt' => $receipt->id]) }}
                        @endif
                        {{ ($this->voidReceiptAction)(['receipt' => $receipt->id]) }}
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endif
