@php
    use App\Livewire\ReceiptsWaiting;
@endphp

{{-- How many gifts, or posted batches, are waiting for a receipt. --}}
<div class="flex flex-col gap-3" data-receipts-waiting="{{ $what }}">
    <p class="dos-figure text-2xl">{{ number_format($count) }}</p>
    <p class="text-ink-soft text-sm">
        @if ($what === ReceiptsWaiting::GIFTS)
            Posted gifts that have no receipt yet. Each one gets its own.
        @else
            {{ $count === 1 ? 'Batch' : 'Batches' }} with gifts still to receipt. Receipt a day's mail in one pass.
        @endif
    </p>
</div>
