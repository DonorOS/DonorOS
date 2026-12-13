{{--
    The notice above the top bar of a public demo. It says what the visitor
    is looking at and when the sample data is put back.
--}}
<div
    class="border-hairline bg-rail text-ink-soft flex items-center justify-center gap-x-2 border-b px-4 py-1.5 text-center text-xs"
    role="note"
    data-demo-banner
>
    <span class="bg-success-600 dark:bg-success-400 size-1.5 shrink-0 rounded-full" aria-hidden="true"></span>
    <span>
        <span class="text-ink font-medium">Public demo</span>
        <span aria-hidden="true">·</span>
        Sample data resets every {{ $hours }} hours<span class="hidden sm:inline">. Nothing is emailed or charged</span>
    </span>
</div>
