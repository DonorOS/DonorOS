<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Enums\Ability;
use App\Enums\InteractionType;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
use App\Services\Mcp\McpAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('log_donor_note')]
#[Title('Log donor note')]
#[Description(<<<'TEXT'
    Records a call, email, meeting, or note on a constituent's timeline, or a task with a due date, as the person you act for. DonorOS shows it as logged through this connection. Write what happened plainly, as a colleague would read it. Returns the constituent's link.
    TEXT)]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class LogDonorNoteTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Draft;
    }

    public function abilities(): array
    {
        return [Ability::ManageConstituents];
    }

    public function keptArguments(): array
    {
        return ['donor_id', 'type', 'occurred_on', 'due_on'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'donor_id' => $schema->integer()->min(1)->required()->description('The constituent\'s id, from search_donors.'),
            'type' => $schema->string()->enum(array_column(InteractionType::cases(), 'value'))->required()->description('call, email, meeting, note, or task.'),
            'subject' => $schema->string()->max(255)->description('A short subject.'),
            'body' => $schema->string()->max(10000)->description('What happened, or what is to be done.'),
            'occurred_on' => $schema->string()->format('date')->description('When it happened, as YYYY-MM-DD. Defaults to now. Not for a task.'),
            'due_on' => $schema->string()->format('date')->description('When a task is due, as YYYY-MM-DD. Only for a task.'),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'donor_id' => ['required', 'integer', 'min:1'],
            'type' => ['required', Rule::enum(InteractionType::class)],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:10000'],
            'occurred_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $donor = Constituent::query()->find((int) $input['donor_id']);

        if ($donor === null) {
            return Response::error("No constituent has the id {$input['donor_id']}. Use search_donors to find one.");
        }

        $access = app(McpAccess::class);
        $note = $this->about(app(LogInteractionAction::class)->handle(new InteractionData(
            type: InteractionType::from($input['type']),
            constituent: $donor,
            subject: $input['subject'] ?? null,
            body: $input['body'] ?? null,
            occurredAt: $input['occurred_on'] ?? null,
            dueOn: $input['due_on'] ?? null,
            author: $access->user(),
            createdVia: $access->connection()->name,
        )));

        $presenter = app(RecordPresenter::class);

        return Response::structured([
            'review_url' => $presenter->donorUrl($donor->id),
            'logged' => $presenter->noteRow($note->load('author')),
            'next' => 'The note is on their timeline. Give the person the link to review it.',
        ]);
    }
}
