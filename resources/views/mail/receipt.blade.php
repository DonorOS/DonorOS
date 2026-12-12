<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $isStatement ? 'Your giving statement' : 'Your gift receipt' }}</title>
</head>
<body style="margin: 0; padding: 0; background: #f6f7f5; color: #111111; font-family: -apple-system, 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.55;">
    <div style="max-width: 560px; margin: 0 auto; padding: 32px 24px;">
        <div style="background: #ffffff; border: 1px solid #e3e6e1; border-radius: 12px; padding: 32px;">
            <p style="margin: 0 0 4px; font-size: 20px; font-weight: 600;">{{ data_get($snapshot, 'organization.name') }}</p>
            <p style="margin: 0 0 24px; color: #5b6660; font-size: 13px;">{{ $isStatement ? "{$year} giving statement" : 'Tax receipt' }} No. {{ $number }}</p>

            <p style="margin: 0 0 16px;">Dear {{ data_get($snapshot, 'recipient.name') }},</p>

            @if ($isStatement)
                <p style="margin: 0 0 16px;">Thank you for your generosity in {{ $year }}. Your giving statement for the year is attached as a PDF. Please keep it with your tax records.</p>
            @else
                <p style="margin: 0 0 16px;">Thank you for your gift. Your receipt is attached as a PDF. Please keep it with your tax records.</p>
            @endif

            @if (filled(data_get($snapshot, 'closing')))
                <p style="margin: 0 0 16px;">{!! nl2br(e(data_get($snapshot, 'closing'))) !!}</p>
            @endif

            @if (filled(data_get($snapshot, 'signer.name')))
                <p style="margin: 24px 0 0;">
                    <strong>{{ data_get($snapshot, 'signer.name') }}</strong><br>
                    <span style="color: #5b6660;">{{ collect([data_get($snapshot, 'signer.title'), data_get($snapshot, 'organization.name')])->filter()->join(', ') }}</span>
                </p>
            @endif
        </div>

        <p style="margin: 16px 8px 0; color: #5b6660; font-size: 12px;">
            {{ collect([
                data_get($snapshot, 'organization.legal_name'),
                filled(data_get($snapshot, 'organization.ein')) ? 'EIN '.data_get($snapshot, 'organization.ein') : null,
                collect(data_get($snapshot, 'organization.address', []))->join(', ') ?: null,
            ])->filter()->join(' · ') }}
        </p>
    </div>
</body>
</html>
