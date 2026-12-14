<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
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

#[Name('get_donor_profile')]
#[Title('Get donor profile')]
#[Description(<<<'TEXT'
    One constituent's full record: contact details and mailing address, communication wishes (do not email, mail, or call; anonymous; deceased), household and its members, lifetime and this fiscal year's giving, the funds they give to most, recent gifts, open pledges, recurring plans, tags, and their latest notes. Respect their wishes in anything you draft for them.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetDonorProfileTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewConstituents];
    }

    public function keptArguments(): array
    {
        return ['donor_id'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'donor_id' => $schema->integer()->min(1)->required()->description('The constituent\'s id, from search_donors.'),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $input = $request->validate(['donor_id' => ['required', 'integer', 'min:1']]);

        $donor = Constituent::query()->find((int) $input['donor_id']);

        if ($donor === null) {
            return Response::error("No constituent has the id {$input['donor_id']}. Use search_donors to find one.");
        }

        return Response::structured(app(RecordPresenter::class)->donorProfile($this->about($donor)));
    }
}
