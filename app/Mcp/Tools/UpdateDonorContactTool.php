<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Mcp\Data\DraftContactData;
use App\Actions\Mcp\DraftDonorAction;
use App\Enums\Ability;
use App\Enums\AddressType;
use App\Enums\ConstituentType;
use App\Enums\McpTier;
use App\Exceptions\InvariantViolationException;
use App\Mcp\Concerns\TakesContact;
use App\Mcp\Contracts\ProposesDraft;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
use App\Services\Mcp\Data\DraftProposal;
use App\Services\Mcp\McpAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('update_donor_contact')]
#[Title('Update donor contact details')]
#[Description(<<<'TEXT'
    Sets a constituent's primary email address, phone number, or mailing address. The ones they had stay on file, no longer primary. A person's mailing address is their household's, so it changes for everyone in the household. Nothing else about a constituent, and nothing about their giving, can be changed here. The change is saved at once, and a note on their timeline records it. Returns their link for a person to review.
    TEXT)]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class UpdateDonorContactTool extends DonorOsTool implements ProposesDraft
{
    use TakesContact;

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
        return ['donor_id', 'country'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'donor_id' => $schema->integer()->min(1)->required()->description('The constituent\'s id, from search_donors.'),
            ...$this->contactSchema($schema),
        ];
    }

    public function proposal(Request $request): DraftProposal
    {
        [$donor, $contact] = $this->changeFrom($request);

        if ($contact->isEmpty()) {
            throw new InvariantViolationException('Give an email address, a phone number, or a mailing address to set.');
        }

        return DraftProposal::to("Change how {$donor->display_name} is reached", 'Save the change', [
            ...$this->contactDetails($contact),
            'Who it is for' => $contact->address !== null && $donor->type === ConstituentType::Individual
                ? 'The mailing address changes for everyone in the household'
                : null,
        ]);
    }

    /**
     * @return array{Constituent, DraftContactData}
     *
     * @throws InvariantViolationException When nobody has the id.
     */
    private function changeFrom(Request $request): array
    {
        $input = $request->validate([
            'donor_id' => ['required', 'integer', 'min:1'],
            ...$this->contactRules(),
        ]);

        $donor = Constituent::query()->find((int) $input['donor_id'])
            ?? throw new InvariantViolationException("No constituent has the id {$input['donor_id']}. Use search_donors to find one.");

        return [
            $donor,
            $this->contactFrom($input, $donor->type === ConstituentType::Organization ? AddressType::Work : AddressType::Home),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        [$donor, $contact] = $this->changeFrom($request);

        $access = app(McpAccess::class);
        $user = $access->user();

        if ($user === null) {
            return Response::error('This connection is not signed in as an active user.');
        }

        $donor = app(DraftDonorAction::class)->updateContact($this->about($donor), $contact, $user, $access->connection()->name);
        $presenter = app(RecordPresenter::class);
        $profile = $presenter->donorProfile($donor);

        return Response::structured([
            'review_url' => $presenter->donorUrl($donor->id),
            'name' => $donor->display_name,
            'contact' => $profile['contact'],
            'next' => 'The details are saved, and a note on their timeline says so. Give the person the link to review them.',
        ]);
    }
}
