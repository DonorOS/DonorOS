<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $receipt['type'] === 'annual_statement' ? 'Giving statement' : 'Tax receipt' }}{{ $receipt['receipt_number'] === null ? '' : ' '.str_pad((string) $receipt['receipt_number'], 6, '0', STR_PAD_LEFT) }}</title>
    <style>
        @include('receipts.styles')
    </style>
</head>
<body>
<!--receipt-->
@include('receipts.body')
<!--/receipt-->
</body>
</html>
