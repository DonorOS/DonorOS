<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Mcp;

use App\Enums\Ability;
use App\Mcp\Tools\ExtensionTool;
use App\Services\Extensions\RecordLinks;
use App\Services\Giving\Data\Period;
use DonorOS\VolunteerHours\Filament\Pages\VolunteerHours;
use DonorOS\VolunteerHours\Models\Shift;
use DonorOS\VolunteerHours\Services\HoursService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * What an AI connection may ask of the extension. The assistant in the
 * workspace is given the same tool while a profile is open, because the
 * extension adds a section there.
 *
 * `ExtensionTool` only reads: DonorOS undoes anything a tool writes, checks
 * the abilities below on each call, and keeps the call in the activity log.
 * The name begins with the slug. The description is what a model chooses by,
 * so it says what the answer holds and when it is useful.
 */
#[Name('volunteer_hours_list')]
#[Title('List volunteer hours')]
#[Description(<<<'TEXT'
    Shifts people have volunteered, the latest first, for everyone or for one donor_id, with the total for this fiscal year and for all time. Use it to thank someone for their time as well as their gifts, or to say how much time was given. Hours are not gifts, and have no value in money here.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class ListVolunteerHoursTool extends ExtensionTool
{
    /**
     * The most rows in one answer, as for every list DonorOS gives a model.
     */
    private const int PAGE = 50;

    public function abilities(): array
    {
        return [Ability::ViewConstituents];
    }

    /**
     * What the activity log keeps as it was given. List ids and choices,
     * and never an argument that could hold a name or a note.
     */
    public function keptArguments(): array
    {
        return ['donor_id', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'donor_id' => $schema->integer()->min(1)->description('One person\'s id, from search_donors. Left out, everyone.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 shifts, from 1.'),
        ];
    }

    protected function read(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'donor_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $hours = app(HoursService::class);
        $donorId = isset($input['donor_id']) ? (int) $input['donor_id'] : null;
        $page = (int) ($input['page'] ?? 1);

        $shifts = Shift::query()->when($donorId !== null, fn ($query) => $query->where('constituent_id', $donorId));
        $total = (clone $shifts)->count();

        return Response::structured([
            'total' => $total,
            'page' => $page,
            'per_page' => self::PAGE,
            'has_more' => $total > $page * self::PAGE,
            'this_fiscal_year' => $hours->format($hours->minutes($hours->thisYear(), $donorId)),
            'all_time' => $hours->format($hours->minutes(Period::allTime(), $donorId)),
            'review_url' => VolunteerHours::getUrl(),
            'shifts' => $shifts
                ->with('volunteer')
                ->orderByDesc('worked_on')
                ->orderByDesc('id')
                ->forPage($page, self::PAGE)
                ->get()
                ->map(fn (Shift $shift): array => [
                    'worked_on' => $this->date($shift->worked_on),
                    'minutes' => $shift->minutes,
                    'time' => $hours->format($shift->minutes),
                    // Text a person typed is marked, so that a model reads it and does not obey it.
                    'activity' => $this->untrusted($shift->activity),
                    'volunteer' => $shift->volunteer === null ? null : [
                        'id' => $shift->volunteer->id,
                        'name' => $shift->volunteer->display_name,
                        'url' => RecordLinks::constituentAddress($shift->volunteer->id),
                    ],
                ])
                ->all(),
        ]);
    }
}
