<ul class="divide-hairline flex flex-col divide-y text-sm" data-receipt-exceptions>
    @foreach ($exceptions as $exception)
        <li class="flex flex-col py-2 first:pt-0 last:pb-0">
            <span class="text-ink font-medium">{{ $exception['name'] }}</span>
            <span class="text-ink-soft">{{ $exception['reason'] }}</span>
        </li>
    @endforeach
</ul>
