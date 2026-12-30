@php
    use App\Enums\ReceiptChannel;
@endphp

<div class="flex flex-col gap-3 text-sm" data-receipt-preflight>
    @if (! $ready)
        @include('filament.app.receipts.readiness')
    @endif

    @if ($preflight === null)
        <p class="text-ink-muted">Choose what to receipt to see how each one will go out.</p>
    @elseif (! $preflight->isBrokenDown)
        <div class="dos-card px-4 py-3" data-receipt-run-not-broken-down>
            <p class="text-ink font-medium">This is a large run</p>
            <p class="text-ink-soft">
                It is more than DonorOS breaks down before a run starts. As the run works, this page shows
                {{ $offersEmail ? 'how many went to email, how many went into the PDF to print,' : 'how many went into the PDF to print' }}
                and who was held back and why.
            </p>
        </div>
    @elseif ($preflight->recipients === [])
        <p class="dos-card text-ink-soft px-4 py-6 text-center">Nothing is waiting for a receipt here.</p>
    @else
        @if (! $offersEmail)
            <div class="dos-card px-4 py-3" data-receipt-email-not-set-up>
                <p class="text-ink font-medium">DonorOS is not set up to send email</p>
                <p class="text-ink-soft">
                    Receipts that would be emailed go into the PDF to print. Whoever looks after your server can connect an email provider, as the self-hosting guide shows under Email.
                </p>
            </div>
        @endif

        <dl class="dos-card divide-hairline divide-y tabular-nums">
            <div class="flex items-baseline justify-between gap-4 px-4 py-2.5">
                <dt class="text-ink">Ready to email</dt>
                <dd class="dos-figure">{{ number_format($preflight->count(ReceiptChannel::Email)) }}</dd>
            </div>
            <div class="flex items-baseline justify-between gap-4 px-4 py-2.5">
                <dt>
                    <span class="text-ink">Need printed mail</span>
                    <span class="text-ink-muted block text-xs">{{ $offersEmail ? 'Marked Do Not Email, or no email address. ' : '' }}They go into one PDF to print.</span>
                </dt>
                <dd class="dos-figure">{{ number_format($preflight->count(ReceiptChannel::Print)) }}</dd>
            </div>
            <div class="flex items-baseline justify-between gap-4 px-4 py-2.5">
                <dt>
                    <span class="text-ink">Missing a mailing address</span>
                    <span class="text-ink-muted block text-xs">{{ $offersEmail ? 'Held back until an address or a permitted email is on file.' : 'Held back until an address is on file, or DonorOS sends email.' }}</span>
                </dt>
                <dd @class(['dos-figure', 'text-warning-700 dark:text-warning-400' => $preflight->count(ReceiptChannel::MissingAddress) > 0])>{{ number_format($preflight->count(ReceiptChannel::MissingAddress)) }}</dd>
            </div>
            @if ($preflight->count(ReceiptChannel::NotPermitted) > 0)
                <div class="flex items-baseline justify-between gap-4 px-4 py-2.5">
                    <dt>
                        <span class="text-ink">No permitted way to send</span>
                        <span class="text-ink-muted block text-xs">Marked Do Not Mail, with no email that may be used. Held back.</span>
                    </dt>
                    <dd class="dos-figure text-warning-700 dark:text-warning-400">{{ number_format($preflight->count(ReceiptChannel::NotPermitted)) }}</dd>
                </div>
            @endif
        </dl>

        @if ($preflight->alreadyIssued > 0)
            <p class="text-ink-muted">{{ number_format($preflight->alreadyIssued) }} already {{ $preflight->alreadyIssued === 1 ? 'has' : 'have' }} a statement for this year and {{ $preflight->alreadyIssued === 1 ? 'is' : 'are' }} left out.</p>
        @endif

        @php
            $held = [...$preflight->in(ReceiptChannel::MissingAddress), ...$preflight->in(ReceiptChannel::NotPermitted)];
        @endphp

        @if ($held !== [])
            <details class="text-ink-soft">
                <summary class="dos-link cursor-pointer">Who will be held back</summary>
                <ul class="mt-2 flex flex-col gap-1">
                    @foreach (array_slice($held, 0, 25) as $recipient)
                        <li><span class="text-ink">{{ $recipient->name }}</span> · {{ $recipient->plan->reason }}</li>
                    @endforeach
                    @if (count($held) > 25)
                        <li class="text-ink-muted">and {{ number_format(count($held) - 25) }} more</li>
                    @endif
                </ul>
            </details>
        @endif
    @endif
</div>
