<div class="flex items-center">
    @if ($this->quickGiftAction->isVisible())
        {{ $this->quickGiftAction }}

        <x-filament-actions::modals />
    @endif
</div>
