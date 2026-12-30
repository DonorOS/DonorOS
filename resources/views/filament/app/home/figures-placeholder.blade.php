{{-- Home's key figures, while they are being worked out. --}}
<section class="@container" aria-label="Key figures" aria-busy="true" data-figures-loading>
    <div class="grid gap-4 @lg:grid-cols-2 @min-[52rem]:grid-cols-4">
        @foreach ($headings as $heading)
            <article class="dos-card flex flex-col gap-3 p-5">
                <h2 class="dos-eyebrow">{{ $heading }}</h2>
                <span class="inline-block h-9 w-24 animate-pulse rounded-md bg-gray-950/5 dark:bg-white/10" role="status" aria-label="Adding up"></span>
                <span class="inline-block h-4 w-40 max-w-full animate-pulse rounded-md bg-gray-950/5 dark:bg-white/10" aria-hidden="true"></span>
            </article>
        @endforeach
    </div>
</section>
