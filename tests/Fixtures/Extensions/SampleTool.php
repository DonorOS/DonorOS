<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Enums\Ability;
use App\Mcp\Tools\ExtensionTool;
use App\Models\Constituent;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * A tool an extension adds to AI connections. It asks for an ability of
 * the core and for one of the extension's own.
 */
#[Name('sample_count_seats')]
#[Title('Count seats')]
#[Description('How many seats the hall has, and how many people are on file to fill them.')]
final class SampleTool extends ExtensionTool
{
    public function abilities(): array
    {
        return [Ability::ViewConstituents, SampleExtension::SEATING];
    }

    public function keptArguments(): array
    {
        return ['hall'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'hall' => $schema->string()->description('The hall to count.'),
        ];
    }

    protected function read(Request $request): ResponseFactory
    {
        return Response::structured([
            'hall' => $request->get('hall', 'main'),
            'seats' => 42,
            'people' => Constituent::query()->count(),
            ...$this->money('ticket', 2500, 'USD'),
        ]);
    }
}
