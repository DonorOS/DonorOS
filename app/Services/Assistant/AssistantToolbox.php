<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\ContributesToGift;
use App\Contracts\Extensions\ContributesToReports;
use App\Enums\AssistantArea;
use App\Enums\McpTier;
use App\Mcp\Tools\DonorOsTool;
use App\Models\User;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Assistant\Data\ToolSpec;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Mcp\ExtensionTools;
use App\Services\Mcp\McpAccess;

/**
 * The tools the assistant is given for a question (RFC 004, section 2):
 * those of the area the person is in, less any their role may not use.
 *
 * A model handed every tool chooses less well and costs more to ask, so it
 * is given a few, and one more with which it can open another area.
 */
final class AssistantToolbox
{
    /**
     * The tool that opens another area. It is the assistant's own, and
     * reads nothing.
     */
    public const string OPEN_AREA = 'open_area';

    public function __construct(
        private readonly McpAccess $access,
        private readonly ExtensionRegistry $extensions,
        private readonly ExtensionTools $extensionTools,
    ) {}

    /**
     * The tools a person's question may use, by name.
     *
     * @param  list<AssistantArea>  $areas
     * @return array<string, DonorOsTool>
     */
    public function tools(User $user, AssistantScreen $screen, array $areas): array
    {
        return $this->access->assisting($user, function () use ($screen, $areas): array {
            $tools = [];

            foreach ($this->classes($screen, $areas) as $class) {
                $tool = app($class);

                if ($this->access->permits($tool->tier(), $tool->abilities())) {
                    $tools[$tool->name()] = $tool;
                }
            }

            return $tools;
        });
    }

    /**
     * What a model is told of its tools.
     *
     * @param  list<AssistantArea>  $areas
     * @return list<ToolSpec>
     */
    public function specs(User $user, AssistantScreen $screen, array $areas): array
    {
        $specs = array_values(array_map($this->describe(...), $this->tools($user, $screen, $areas)));
        $closed = $this->closedAreas($user, $screen, $areas);

        return $closed === [] ? $specs : [...$specs, $this->opener($closed)];
    }

    /**
     * The areas that would give the person a tool the question does not
     * have.
     *
     * @param  list<AssistantArea>  $areas
     * @return list<AssistantArea>
     */
    public function closedAreas(User $user, AssistantScreen $screen, array $areas): array
    {
        $given = array_keys($this->tools($user, $screen, $areas));

        return array_values(array_filter(
            AssistantArea::cases(),
            fn (AssistantArea $area): bool => ! in_array($area, $areas, true)
                && array_diff(array_keys($this->tools($user, $screen, [$area])), $given) !== [],
        ));
    }

    /**
     * @param  list<AssistantArea>  $areas
     * @return list<class-string<DonorOsTool>>
     */
    private function classes(AssistantScreen $screen, array $areas): array
    {
        $classes = array_merge(...array_map(fn (AssistantArea $area): array => $area->tools(), $areas));

        return array_values(array_unique([...$classes, ...$this->fromExtensions($screen, $areas)]));
    }

    /**
     * The tools of extensions that belong with the screen: those of an
     * extension whose own page it is, and those of each that adds a part
     * to a profile, a gift's page, or Views & Reports while the person is
     * there. Opening the area of extensions gives them all.
     *
     * @param  list<AssistantArea>  $areas
     * @return list<class-string<DonorOsTool>>
     */
    private function fromExtensions(AssistantScreen $screen, array $areas): array
    {
        $byExtension = $this->extensionTools->byExtension();

        if (! in_array(AssistantArea::Extensions, $areas, true)) {
            $onScreen = match (true) {
                $screen->recordType === 'constituent' => ContributesToConstituentProfile::class,
                $screen->recordType === 'gift' => ContributesToGift::class,
                $screen->area === AssistantArea::Reports => ContributesToReports::class,
                default => null,
            };

            $byExtension = in_array($screen->area, $areas, true)
                ? array_filter($byExtension, fn (string $slug): bool => $slug === $screen->extension
                    || ($onScreen !== null && $this->extensions->find($slug) instanceof $onScreen), ARRAY_FILTER_USE_KEY)
                : [];
        }

        return array_merge(...array_values($byExtension));
    }

    private function describe(DonorOsTool $tool): ToolSpec
    {
        $schema = $tool->toArray()['inputSchema'] ?? ['type' => 'object'];

        // An empty list of properties has to be written as an object.
        $schema['properties'] = (object) ($schema['properties'] ?? []);

        $drafts = $tool->tier() === McpTier::Draft
            ? ' The person is shown what this would save, and it is saved only if they agree.'
            : '';

        return new ToolSpec($tool->name(), trim($tool->description()).$drafts, $schema);
    }

    /**
     * @param  non-empty-list<AssistantArea>  $closed
     */
    private function opener(array $closed): ToolSpec
    {
        $areas = implode('; ', array_map(fn (AssistantArea $area): string => "{$area->value}: {$area->purpose()}", $closed));

        return new ToolSpec(
            self::OPEN_AREA,
            "Get the tools of another area of DonorOS, when the ones you have cannot answer. Do this before you say that something cannot be looked up. The areas are {$areas}.",
            [
                'type' => 'object',
                'properties' => (object) [
                    'area' => ['type' => 'string', 'enum' => array_map(fn (AssistantArea $area): string => $area->value, $closed)],
                ],
                'required' => ['area'],
            ],
        );
    }
}
