@php
    use App\Enums\PaymentMethod;
    use Carbon\CarbonImmutable;

    $isStatement = $receipt['type'] === 'annual_statement';
    $isJoint = $isStatement && ($receipt['recipient']['household_id'] ?? null) !== null;
    $currency = $receipt['currency'];
    $organization = $receipt['organization'];
    $lines = $receipt['lines'];
    $number = $receipt['receipt_number'] === null ? null : str_pad((string) $receipt['receipt_number'], 6, '0', STR_PAD_LEFT);
    $issuedOn = CarbonImmutable::parse($receipt['issued_on']);
    $year = $isStatement ? CarbonImmutable::parse($receipt['period']['start'])->year : null;
    $date = fn (string $value): string => CarbonImmutable::parse($value)->format('M j, Y');
    $amount = fn (?int $cents): string => $cents === null ? '—' : $money->format($cents, $currency);
    $method = fn (string $value): string => PaymentMethod::from($value)->getLabel();
    $issuer = $organization['legal_name'] ?? $organization['name'];
@endphp

<div class="receipt">
    <table class="masthead">
        <tr>
            <td>
                <div class="organization">{{ $organization['name'] }}</div>
            </td>
            <td class="right">
                <div class="eyebrow">{{ $isStatement ? "{$year} giving statement" : 'Tax receipt' }}</div>
                <div class="number">{{ $number === null ? 'Preview' : "No. {$number}" }}</div>
                <div class="muted">{{ $number === null ? 'Not yet issued' : 'Issued '.$issuedOn->format('F j, Y') }}</div>
            </td>
        </tr>
    </table>

    <div class="rule"></div>

    <table class="parties">
        <tr>
            <td>
                <div class="eyebrow">{{ $isStatement ? 'Prepared for' : 'Received from' }}</div>
                <div class="strong">{{ $receipt['recipient']['name'] }}</div>
                @foreach ($receipt['recipient']['address'] ?? [] as $line)
                    <div>{{ $line }}</div>
                @endforeach
            </td>
            <td>
                <div class="eyebrow">Issued by</div>
                <div class="strong">{{ $issuer }}</div>
                @foreach ($organization['address'] ?? [] as $line)
                    <div>{{ $line }}</div>
                @endforeach
                @if (filled($organization['ein'] ?? null))
                    <div>EIN <span class="number" style="font-size: 9pt">{{ $organization['ein'] }}</span></div>
                @endif
                @if (filled($organization['email'] ?? null) || filled($organization['phone'] ?? null))
                    <div class="muted">{{ collect([$organization['email'] ?? null, $organization['phone'] ?? null])->filter()->join(' · ') }}</div>
                @endif
            </td>
        </tr>
    </table>

    @if ($isStatement)
        <p class="lead">Thank you for your generosity in {{ $year }}. This statement lists the contributions we received from {{ $isJoint ? 'your household' : 'you' }} between {{ $date($receipt['period']['start']) }} and {{ $date($receipt['period']['end']) }}.</p>

        <table class="ledger">
            <thead>
                <tr>
                    <th>Date</th>
                    @if ($isJoint)
                        <th>Donor</th>
                    @endif
                    <th>Designation</th>
                    <th>Method</th>
                    <th class="num">Amount</th>
                    <th class="num">Goods or services</th>
                    <th class="num">Tax-deductible</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td style="white-space: nowrap">{{ $date($line['gift_date']) }}</td>
                        @if ($isJoint)
                            <td>{{ $line['donor_name'] }}</td>
                        @endif
                        <td>{{ $line['designation'] ?? '—' }}</td>
                        <td>{{ $method($line['payment_method']) }}</td>
                        @if ($line['is_non_cash'])
                            <td colspan="3">{{ $line['asset_description'] }} <span class="muted">(value not stated)</span></td>
                        @else
                            <td class="num">{{ $amount($line['amount_cents']) }}</td>
                            <td class="num">{{ $amount($line['fair_market_value_cents']) }}</td>
                            <td class="num">{{ $amount($line['tax_deductible_cents']) }}</td>
                        @endif
                    </tr>
                @endforeach
                <tr class="total">
                    <td colspan="{{ $isJoint ? 4 : 3 }}">Total</td>
                    <td class="num">{{ $amount($receipt['total_amount_cents']) }}</td>
                    <td class="num">{{ $amount($receipt['total_fair_market_value_cents'] ?? 0) }}</td>
                    <td class="num">{{ $amount($receipt['total_tax_deductible_cents']) }}</td>
                </tr>
            </tbody>
        </table>
    @else
        <p class="lead">Thank you for your gift. Please keep this receipt with your tax records.</p>

        @foreach ($lines as $line)
            <table class="facts">
                <tr>
                    <th>Gift date</th>
                    <td>{{ $date($line['gift_date']) }}</td>
                </tr>
                <tr>
                    <th>Payment method</th>
                    <td>{{ $method($line['payment_method']) }}</td>
                </tr>
                @if (filled($line['designation'] ?? null))
                    <tr>
                        <th>Designation</th>
                        <td>{{ $line['designation'] }}</td>
                    </tr>
                @endif
                @if ($line['is_non_cash'])
                    <tr>
                        <th>Description of property</th>
                        <td>{{ $line['asset_description'] }}</td>
                    </tr>
                    <tr class="total">
                        <th>Value</th>
                        <td>Not stated on this receipt</td>
                    </tr>
                @else
                    <tr>
                        <th>Amount received</th>
                        <td>{{ $amount($line['amount_cents']) }}</td>
                    </tr>
                    <tr>
                        <th>Goods or services received</th>
                        <td>{{ $amount($line['fair_market_value_cents']) }}</td>
                    </tr>
                    <tr class="total">
                        <th>Tax-deductible amount</th>
                        <td>{{ $amount($line['tax_deductible_cents']) }}</td>
                    </tr>
                @endif
            </table>
        @endforeach
    @endif

    <div class="disclosure">
        <div class="eyebrow">Tax information</div>
        @foreach (array_filter($receipt['statements']) as $statement)
            <p>{{ $statement }}</p>
        @endforeach
    </div>

    @if (filled($receipt['closing'] ?? null))
        <p class="closing">{!! nl2br(e($receipt['closing'])) !!}</p>
    @endif

    @if (filled($receipt['signer']['name'] ?? null))
        <div class="signer">
            <div class="strong">{{ $receipt['signer']['name'] }}</div>
            @if (filled($receipt['signer']['title'] ?? null))
                <div class="muted">{{ $receipt['signer']['title'] }}</div>
            @endif
        </div>
    @endif

    <div class="footnote">
        {{ collect([
            $number === null ? null : ($isStatement ? 'Statement' : 'Receipt')." No. {$number}",
            $issuer,
            filled($organization['ein'] ?? null) ? "EIN {$organization['ein']}" : null,
        ])->filter()->join(' · ') }}
        @if (($receipt['replaces_receipt_number'] ?? null) !== null)
            <br>This document replaces No. {{ str_pad((string) $receipt['replaces_receipt_number'], 6, '0', STR_PAD_LEFT) }}, which has been voided.
        @endif
    </div>
</div>
