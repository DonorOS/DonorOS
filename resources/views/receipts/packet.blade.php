<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Receipts to print</title>
    <style>
        @include('receipts.styles')
    </style>
</head>
<body>
@foreach ($bodies as $body)
    <div class="{{ $loop->last ? 'page-last' : 'page' }}">{!! $body !!}</div>
@endforeach
</body>
</html>
