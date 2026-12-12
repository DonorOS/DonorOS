@props(['percent' => 0, 'label' => null])

{{-- A thin progress bar. `percent` is a whole number; the bar stops at 100. --}}
<div
    {{ $attributes->class('dos-meter') }}
    role="progressbar"
    aria-valuemin="0"
    aria-valuemax="100"
    aria-valuenow="{{ min(100, max(0, (int) $percent)) }}"
    @if ($label) aria-label="{{ $label }}" @endif
>
    <div class="dos-meter-fill" style="width: {{ min(100, max(0, (int) $percent)) }}%"></div>
</div>
