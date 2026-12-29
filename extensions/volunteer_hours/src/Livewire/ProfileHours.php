<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Livewire;

use App\Services\Giving\Data\Period;
use DonorOS\VolunteerHours\Models\Shift;
use DonorOS\VolunteerHours\Services\HoursService;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The card on a profile: how much time the person has given, and the latest
 * shifts.
 *
 * DonorOS mounts it with the constituent's id, checks the ability named with
 * the section first, and draws the card and the heading around it.
 */
final class ProfileHours extends Component
{
    private const int LATEST = 5;

    /**
     * Locked, so that a browser cannot ask for someone else's.
     */
    #[Locked]
    public int $constituentId;

    /**
     * Drawn again when a shift is logged on the page above.
     */
    #[On('volunteer-hours-changed')]
    public function refresh(): void {}

    /**
     * The latest shifts. Only the rows that are shown are read, however
     * many there are.
     *
     * @return Collection<int, Shift>
     */
    #[Computed]
    public function latest(): Collection
    {
        return Shift::query()
            ->where('constituent_id', $this->constituentId)
            ->orderByDesc('worked_on')
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get();
    }

    /**
     * What to show above them, each beside its label.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function totals(): array
    {
        $hours = app(HoursService::class);

        return [
            'This fiscal year' => $hours->format($hours->minutes($hours->thisYear(), $this->constituentId)),
            'All time' => $hours->format($hours->minutes(Period::allTime(), $this->constituentId)),
        ];
    }

    public function time(Shift $shift): string
    {
        return app(HoursService::class)->format($shift->minutes);
    }

    /**
     * Use the text tokens (`ink`, `ink-soft`, `ink-muted`), the `dos-*`
     * utilities, and `tabular-nums` where figures are compared: they read
     * well in light and in dark mode. The double braces escape what a
     * person typed.
     */
    public function render(): string
    {
        return <<<'BLADE'
            <div class="flex flex-col gap-4">
                @if ($this->latest->isEmpty())
                    <p class="text-ink-muted text-sm">No hours yet. Choose Log volunteer hours under More.</p>
                @else
                    <dl class="flex flex-wrap gap-x-8 gap-y-2">
                        @foreach ($this->totals as $label => $time)
                            <div>
                                <dt class="dos-eyebrow">{{ $label }}</dt>
                                <dd class="dos-figure text-xl">{{ $time }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    <ul class="flex flex-col gap-2 text-sm">
                        @foreach ($this->latest as $shift)
                            <li class="flex items-baseline justify-between gap-4" wire:key="shift-{{ $shift->id }}">
                                <span class="min-w-0">
                                    <span class="text-ink block break-words">{{ $shift->activity }}</span>
                                    <span class="text-ink-muted text-xs">{{ $shift->worked_on->format('M j, Y') }}</span>
                                </span>
                                <span class="text-ink-soft shrink-0 tabular-nums">{{ $this->time($shift) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            BLADE;
    }
}
