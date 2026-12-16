{{--
    Stands in the place of a widget or a profile section that an extension
    could not draw. The rest of the page is drawn as usual.
--}}
<div
    {{ ($widget ? (new \Illuminate\View\ComponentAttributeBag)->gridColumn('full') : new \Illuminate\View\ComponentAttributeBag)->class(['flex flex-col gap-1', 'fi-wi-widget dos-card p-5' => $widget]) }}
    data-extension-part-failed="{{ $slug }}"
    role="status"
>
    <p class="text-ink text-sm font-medium">{{ $name }} could not show this.</p>
    <p class="text-ink-muted text-sm">The rest of the page carries on without it. The application's log has the details.</p>

    @if ($reason !== null)
        <p class="dos-code text-ink-muted text-xs break-words">{{ $reason }}</p>
    @endif
</div>
