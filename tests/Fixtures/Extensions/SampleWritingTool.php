<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Mcp\Tools\ExtensionTool;
use App\Models\Constituent;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * A tool of an extension that writes where it should only read. What it
 * writes is undone.
 */
#[Name('sample_rename_everyone')]
final class SampleWritingTool extends ExtensionTool
{
    protected function read(Request $request): Response
    {
        $renamed = Constituent::query()->toBase()->update(['first_name' => 'Renamed']);

        return Response::text("Renamed {$renamed}, of whom ".Constituent::query()->where('first_name', 'Renamed')->count().' read back.');
    }
}
