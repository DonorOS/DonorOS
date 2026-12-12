Dear {{ data_get($snapshot, 'recipient.name') }},

@if ($isStatement)
Thank you for your generosity in {{ $year }}. Your giving statement for the year (No. {{ $number }}) is attached as a PDF. Please keep it with your tax records.
@else
Thank you for your gift. Your receipt (No. {{ $number }}) is attached as a PDF. Please keep it with your tax records.
@endif
@if (filled(data_get($snapshot, 'closing')))

{{ data_get($snapshot, 'closing') }}
@endif
@if (filled(data_get($snapshot, 'signer.name')))

{{ data_get($snapshot, 'signer.name') }}
{{ collect([data_get($snapshot, 'signer.title'), data_get($snapshot, 'organization.name')])->filter()->join(', ') }}
@endif

{{ collect([data_get($snapshot, 'organization.legal_name'), filled(data_get($snapshot, 'organization.ein')) ? 'EIN '.data_get($snapshot, 'organization.ein') : null])->filter()->join(' · ') }}
