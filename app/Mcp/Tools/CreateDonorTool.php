<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Constituents\Data\ConstituentData;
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

#[Name('create_donor')]
#[Title('Create donor')]
#[Description(<<<'TEXT'
    Adds a person, with a household of their own, or an organization, with an email address, phone number, and mailing address if given. Search first with search_donors: this refuses an email address already on file, giving the id of the constituent who has it, and lists anyone with the same name. Returns the new record's link for a person to review.
    TEXT)]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class CreateDonorTool extends DonorOsTool implements ProposesDraft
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
        return ['type', 'country'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['individual', 'organization'])->description('individual (the default) or organization.'),
            'first_name' => $schema->string()->max(255)->description('A person\'s first name.'),
            'last_name' => $schema->string()->max(255)->description('A person\'s last name.'),
            'organization_name' => $schema->string()->max(255)->description('An organization\'s name.'),
            ...$this->contactSchema($schema),
        ];
    }

    public function proposal(Request $request): DraftProposal
    {
        [$data, $contact] = $this->donorFrom($request);

        $isOrganization = $data->type === ConstituentType::Organization;
        $name = $isOrganization ? $data->organizationName : trim("{$data->firstName} {$data->lastName}");

        return DraftProposal::to("Add {$name}", $isOrganization ? 'Add the organization' : 'Add the donor', [
            'Added as' => $isOrganization ? 'An organization' : 'A person, with a household of their own',
            ...$this->contactDetails($contact),
        ]);
    }

    /**
     * @return array{ConstituentData, DraftContactData}
     *
     * @throws InvariantViolationException When a person has no name.
     */
    private function donorFrom(Request $request): array
    {
        $input = $request->validate([
            'type' => ['nullable', 'in:individual,organization'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'organization_name' => ['nullable', 'string', 'max:255', 'required_if:type,organization'],
            ...$this->contactRules(),
        ]);

        $isOrganization = ($input['type'] ?? 'individual') === 'organization';
        $firstName = filled($input['first_name'] ?? null) ? trim((string) $input['first_name']) : null;
        $lastName = filled($input['last_name'] ?? null) ? trim((string) $input['last_name']) : null;

        if (! $isOrganization && $firstName === null && $lastName === null) {
            throw new InvariantViolationException('Give a first or last name.');
        }

        return [
            $isOrganization
                ? ConstituentData::organization(trim((string) $input['organization_name']))
                : ConstituentData::individual($firstName, $lastName),
            $this->contactFrom($input, $isOrganization ? AddressType::Work : AddressType::Home),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        [$data, $contact] = $this->donorFrom($request);

        $donor = $this->about(app(DraftDonorAction::class)->create($data, $contact));

        $presenter = app(RecordPresenter::class);
        $sameName = Constituent::query()
            ->active()
            ->whereKeyNot($donor->id)
            ->where('display_name', $donor->display_name)
            ->limit(10)
            ->pluck('id');

        return Response::structured([
            'review_url' => $presenter->donorUrl($donor->id),
            'created' => $presenter->donorRow($donor->load(['household', 'primaryEmail', 'primaryPhone'])),
            'others_with_the_same_name' => $sameName->map(fn (mixed $id): array => ['id' => (int) $id, 'url' => $presenter->donorUrl((int) $id)])->all(),
            'next' => $sameName->isEmpty()
                ? 'The constituent is in DonorOS. Give the person the link to review them.'
                : 'Others have the same name. Give the person both links, so they can merge them in DonorOS if they are one.',
        ]);
    }
}
