<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Concerns;

use App\Actions\Affiliations\ManageAffiliationsAction;
use App\Actions\Connections\ManageConnectionsAction;
use App\Enums\Ability;
use App\Enums\ConnectionRole;
use App\Enums\ConstituentType;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Resources\Constituents\Schemas\AffiliationForm;
use App\Filament\Resources\Constituents\Schemas\AffiliationFormState;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Services\Profiles\ConstituentProfileService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;

/**
 * The organizations a person belongs to, the people of an organization, and
 * the people a person is connected to, each kept from the profile that
 * lists them.
 */
trait ManagesRelationships
{
    public int $affiliationLimit = ConstituentProfileService::LISTED;

    public int $connectionLimit = ConstituentProfileService::LISTED;

    abstract private function constituent(): Constituent;

    abstract private function reloadRecord(string $message): void;

    public function showMoreAffiliations(): void
    {
        $this->affiliationLimit += self::PAGE_SIZE;
    }

    public function showMoreConnections(): void
    {
        $this->connectionLimit += self::PAGE_SIZE;
    }

    public function addAffiliationAction(): Action
    {
        return Action::make('addAffiliation')
            ->authorize(Ability::ManageConstituents)
            ->label(fn (): string => $this->constituent()->isOrganization() ? 'Add a person' : 'Add an organization')
            ->link()
            ->size('sm')
            ->modalWidth(Width::ExtraLarge)
            ->modalHeading(fn (): string => $this->constituent()->isOrganization()
                ? "Add a person at {$this->constituent()->display_name}"
                : "Add an organization for {$this->constituent()->display_name}")
            ->modalSubmitActionLabel('Add')
            ->schema(fn (): array => [
                ConstituentSelect::make('other_id')
                    ->label($this->constituent()->isOrganization() ? 'Person' : 'Organization')
                    ->only($this->constituent()->isOrganization() ? ConstituentType::Individual : ConstituentType::Organization)
                    ->helperText('Someone new is added under People & Households first.')
                    ->required(),
                ...AffiliationForm::components(),
            ])
            ->action(function (array $data, Action $action, ManageAffiliationsAction $affiliations): void {
                $constituent = $this->constituent();
                $other = Constituent::query()->whereKey($data['other_id'])->firstOrFail();
                [$person, $organization] = $constituent->isOrganization() ? [$other, $constituent] : [$constituent, $other];

                $this->attempt($action, fn () => $affiliations->add($person, $organization, AffiliationFormState::toData($data)));

                $this->reloadRecord("{$other->display_name} added");
            });
    }

    public function editAffiliationAction(): Action
    {
        return Action::make('editAffiliation')
            ->authorize(Ability::ManageConstituents)
            ->label('Edit')
            ->link()
            ->size('sm')
            ->color('gray')
            ->modalWidth(Width::ExtraLarge)
            ->modalHeading(fn (array $arguments): string => "{$this->affiliation($arguments)->constituent->display_name} at {$this->affiliation($arguments)->organization->display_name}")
            ->modalSubmitActionLabel('Save')
            ->schema(AffiliationForm::components())
            ->fillForm(fn (array $arguments): array => AffiliationFormState::fromAffiliation($this->affiliation($arguments)))
            ->action(function (array $data, array $arguments, Action $action, ManageAffiliationsAction $affiliations): void {
                $this->attempt($action, fn () => $affiliations->update($this->affiliation($arguments), AffiliationFormState::toData($data)));

                $this->reloadRecord('Role saved');
            });
    }

    public function removeAffiliationAction(): Action
    {
        return Action::make('removeAffiliation')
            ->authorize(Ability::ManageConstituents)
            ->label('Remove')
            ->link()
            ->size('sm')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Remove this role?')
            ->modalDescription('For a role that is over, edit it and enter the day it ended. It then stays as history.')
            ->action(function (array $arguments, ManageAffiliationsAction $affiliations): void {
                $affiliations->remove($this->affiliation($arguments));

                $this->reloadRecord('Role removed');
            });
    }

    public function addConnectionAction(): Action
    {
        return Action::make('addConnection')
            ->authorize(Ability::ManageConstituents)
            ->visible(fn (): bool => $this->constituent()->isIndividual())
            ->label('Add a person')
            ->link()
            ->size('sm')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (): string => "Connect someone to {$this->constituent()->display_name}")
            ->modalDescription('Family in another household, a friend, or an introduction. A couple shares a household instead: choose Add household member under More.')
            ->modalSubmitActionLabel('Connect')
            ->schema(fn (): array => [
                ConstituentSelect::make('other_id')
                    ->label('Person')
                    ->only(ConstituentType::Individual)
                    ->excluding($this->constituent()->id)
                    ->helperText('Someone new is added under People & Households first.')
                    ->required(),
                ...$this->connectionFields(),
            ])
            ->action(function (array $data, Action $action, ManageConnectionsAction $connections): void {
                $other = Constituent::query()->whereKey($data['other_id'])->firstOrFail();

                $this->attempt($action, fn () => $connections->add($this->constituent(), $other, $this->connectionRole($data), $data['description'] ?? null));

                $this->reloadRecord("{$other->display_name} connected");
            });
    }

    public function editConnectionAction(): Action
    {
        return Action::make('editConnection')
            ->authorize(Ability::ManageConstituents)
            ->label('Edit')
            ->link()
            ->size('sm')
            ->color('gray')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (array $arguments): string => "{$this->connection($arguments)->other($this->constituent())->display_name} and {$this->constituent()->display_name}")
            ->modalSubmitActionLabel('Save')
            ->schema(fn (): array => $this->connectionFields())
            ->fillForm(fn (array $arguments): array => [
                'role' => $this->connection($arguments)->roleFor($this->constituent()),
                'description' => $this->connection($arguments)->description,
            ])
            ->action(function (array $data, array $arguments, Action $action, ManageConnectionsAction $connections): void {
                $this->attempt($action, fn () => $connections->update($this->connection($arguments), $this->constituent(), $this->connectionRole($data), $data['description'] ?? null));

                $this->reloadRecord('Connection saved');
            });
    }

    public function removeConnectionAction(): Action
    {
        return Action::make('removeConnection')
            ->authorize(Ability::ManageConstituents)
            ->label('Remove')
            ->link()
            ->size('sm')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Remove this connection?')
            ->modalDescription('Both people stay on file, and nothing else about them changes.')
            ->action(function (array $arguments, ManageConnectionsAction $connections): void {
                $connections->remove($this->connection($arguments));

                $this->reloadRecord('Connection removed');
            });
    }

    /**
     * @return list<Component>
     */
    private function connectionFields(): array
    {
        return [
            Select::make('role')
                ->label('Who they are')
                ->options(ConnectionRole::class)
                ->required(),
            TextInput::make('description')
                ->label('In a few words')
                ->placeholder('Optional')
                ->maxLength(255),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function connectionRole(array $data): ConnectionRole
    {
        return $data['role'] instanceof ConnectionRole ? $data['role'] : ConnectionRole::from((string) $data['role']);
    }

    /**
     * The affiliation an action was called for: one of this constituent's.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function affiliation(array $arguments): Affiliation
    {
        return Affiliation::query()
            ->where($this->constituent()->isOrganization() ? 'organization_id' : 'constituent_id', $this->constituent()->id)
            ->whereKey($arguments['affiliation'] ?? null)
            ->with(['constituent', 'organization'])
            ->firstOrFail();
    }

    /**
     * The connection an action was called for: one of this person's.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function connection(array $arguments): ConstituentConnection
    {
        return ConstituentConnection::query()
            ->involving($this->constituent()->id)
            ->whereKey($arguments['connection'] ?? null)
            ->with(['from', 'to'])
            ->firstOrFail();
    }
}
