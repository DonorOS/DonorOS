@php
    use Carbon\CarbonImmutable;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Deposit summary · {{ $deposit->batchName }}</title>
    <style>
        @include('receipts.styles')
    </style>
</head>
<body>
    <table class="masthead">
        <tr>
            <td>
                <div class="organization">{{ $organization->name }}</div>
            </td>
            <td class="right">
                <div class="eyebrow">Deposit summary</div>
                <div class="number">Batch {{ $deposit->batchId }}</div>
                <div class="muted">{{ $deposit->status }}</div>
            </td>
        </tr>
    </table>

    <div class="rule"></div>

    <table class="parties">
        <tr>
            <td>
                <div class="eyebrow">Batch</div>
                <div class="strong">{{ $deposit->batchName }}</div>
                <div>Deposit date: {{ $deposit->depositDate?->format('F j, Y') ?? 'Not set' }}</div>
            </td>
            <td class="right" style="padding-right: 0">
                <div class="eyebrow">Items</div>
                <div class="strong">{{ number_format($deposit->count) }}</div>
                <div class="eyebrow" style="margin-top: 6pt">Deposit total</div>
                <div class="strong" style="font-size: 13pt">{{ $money->format($deposit->totalCents, $deposit->currency) }}</div>
            </td>
        </tr>
    </table>

    <table class="ledger" style="margin-top: 20pt">
        <thead>
            <tr>
                <th>#</th>
                <th>Check no.</th>
                <th>Received from</th>
                <th>Method</th>
                <th>Fund</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($deposit->lines as $line)
                <tr>
                    <td class="muted">{{ $loop->iteration }}</td>
                    <td><span class="number" style="font-size: 8.5pt">{{ $line->checkNumber ?? '—' }}</span></td>
                    <td>{{ $line->donorName }}</td>
                    <td>{{ $line->paymentMethod }}</td>
                    <td>{{ $line->funds }}</td>
                    <td class="num">{{ $money->format($line->amountCents, $deposit->currency) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="5">Total of {{ number_format($deposit->count) }} {{ $deposit->count === 1 ? 'item' : 'items' }}</td>
                <td class="num">{{ $money->format($deposit->totalCents, $deposit->currency) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="ledger" style="margin-top: 22pt; width: 55%">
        <thead>
            <tr>
                <th>Fund</th>
                <th class="num">Gifts</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($deposit->funds as $fund)
                <tr>
                    <td>{{ $fund->fundName }}</td>
                    <td class="num">{{ number_format($fund->giftCount) }}</td>
                    <td class="num">{{ $money->format($fund->totalCents, $deposit->currency) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footnote">Prepared {{ CarbonImmutable::now()->format('F j, Y') }} · {{ $organization->name }}</div>
</body>
</html>
