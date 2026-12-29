<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;

/**
 * Where a person turns two-step sign-in on or off for their own account.
 * It is reached from the user menu, by every role, and shows nothing of
 * anyone else.
 *
 * Each step is turned on and off by the provider's own actions, which ask
 * for the person's password or a code first. Where the organization asks
 * two-step sign-in of everyone, `RequireTwoStepSignIn` brings a person here
 * until they have set one up.
 */
final class SignInSecurity extends Page
{
    use RestrictsFileUploadsToSchemaComponents;

    protected static ?string $title = 'Sign-in security';

    protected static ?string $slug = 'account/sign-in-security';

    protected static bool $shouldRegisterNavigation = false;

    protected Width|string|null $maxContentWidth = Width::ThreeExtraLarge;

    public function mount(): void
    {
        abort_unless(app(TwoStepSignIn::class)->isOffered(), 404);
    }

    /**
     * While a person owes a step, the page stands alone: no sidebar, no
     * search, and no Quick Gift, which the workspace's own layout would
     * draw and Livewire would then serve from this page's address.
     */
    #[Unexposed]
    public function getLayout(): string
    {
        return $this->mustSetUp() ? 'filament-panels::components.layout.simple' : parent::getLayout();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getLayoutData(): array
    {
        return $this->mustSetUp() ? ['maxContentWidth' => $this->maxContentWidth] : parent::getLayoutData();
    }

    public function getSubheading(): string
    {
        return 'A second step when you sign in keeps your account yours, even if someone learns your password.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->noticeComponent(),
            $this->stepsComponent(),
            $this->continueComponent(),
        ]);
    }

    /**
     * Says why the person was brought here, while they have a step to set up.
     */
    private function noticeComponent(): Component
    {
        return Section::make()
            ->compact()
            ->visible(fn (): bool => $this->mustSetUp())
            ->schema([
                Text::make(fn (): string => app(OrganizationSettingsService::class)->current()->name.' asks everyone to use two-step sign-in.')
                    ->weight(FontWeight::SemiBold)
                    ->color('neutral'),
                Text::make('Set up one of the two below to go on. It takes about a minute.'),
            ]);
    }

    private function stepsComponent(): Component
    {
        $user = $this->user();

        return Section::make('Two-step sign-in')
            ->description('After your password, DonorOS asks for a six-digit code. Choose where the code comes from. An authenticator app works without email, and is the stronger of the two.')
            ->divided()
            ->schema(collect(Filament::getMultiFactorAuthenticationProviders())
                ->sortBy(fn (MultiFactorAuthenticationProvider $provider): int => $provider->isEnabled($user) ? 0 : 1)
                ->map(fn (MultiFactorAuthenticationProvider $provider): Component => Group::make(array_map(
                    fn (Component|Action|ActionGroup $part): Component|Action|ActionGroup => $part instanceof Component ? $part->key($provider->getId()) : $part,
                    $provider->getManagementSchemaComponents(),
                ))->statePath($provider->getId()))
                ->values()
                ->all());
    }

    /**
     * The way on for someone who was brought here and has now set a step up.
     */
    private function continueComponent(): Component
    {
        return Actions::make([
            Action::make('continue')
                ->label('Go on to DonorOS')
                ->action(fn () => redirect()->intended(Filament::getUrl())),
        ])
            ->key('continue')
            ->visible(fn (): bool => app(TwoStepSignIn::class)->isRequired() && ! $this->mustSetUp() && session()->has('url.intended'));
    }

    private function mustSetUp(): bool
    {
        return app(TwoStepSignIn::class)->mustSetUp($this->user());
    }

    private function user(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
