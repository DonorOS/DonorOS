<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts;

use App\Contracts\Extensions\ContributesToAi;
use App\Contracts\Extensions\ContributesToGift;
use App\Contracts\Extensions\ContributesToReports;
use App\Contracts\Extensions\Data\ExtensionAbility;
use App\Contracts\Extensions\Data\GiftSection;
use App\Contracts\Extensions\Data\ReportCard;
use App\Contracts\Extensions\DeclaresAbilities;
use App\Contracts\Extensions\DonorOSExtension;
use App\Contracts\Extensions\ProvidesDemoData;
use App\Enums\AffiliationRole;
use App\Enums\ConstituentType;
use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Forms\MoneyInput;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\User;
use DonorOS\MatchingGifts\Actions\ExpectMatchAction;
use DonorOS\MatchingGifts\Actions\SeedDemoMatchesAction;
use DonorOS\MatchingGifts\Filament\Pages\MatchingGifts;
use DonorOS\MatchingGifts\Livewire\GiftMatches;
use DonorOS\MatchingGifts\Mcp\ListMatchingGiftsTool;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Matching Gifts: follows an employer's match of a donor's gift from the
 * day it is expected to the day it arrives.
 *
 * It keeps what is awaited in a table of its own. The employer's gift,
 * when it comes, is recorded by the core's own action, with a soft credit
 * to the person whose gift was matched.
 */
final class MatchingGiftsExtension implements ContributesToAi, ContributesToGift, ContributesToReports, DeclaresAbilities, DonorOSExtension, ProvidesDemoData
{
    public const string SLUG = 'matching_gifts';

    public const string VERSION = '1.0.0';

    /**
     * Who may follow a match: expect one, and note that it was submitted
     * or is not coming. Recording the employer's gift asks for
     * `Ability::ManageGifts` as well, as recording any gift does.
     */
    public const string TRACK = 'matching_gifts.track';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Matching Gifts';
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function description(): string
    {
        return 'Follows an employer\'s match of a donor\'s gift, from the day it is expected to the day it arrives.';
    }

    public function settingsUrl(): ?string
    {
        return null;
    }

    public function filamentPlugin(): Plugin
    {
        return new MatchingGiftsPlugin;
    }

    public function abilities(): array
    {
        return [
            new ExtensionAbility(self::TRACK, 'Follow employer matches', [UserRole::Development, UserRole::Finance]),
        ];
    }

    public function giftSections(): array
    {
        return [
            new GiftSection('matches', 'Employer match', GiftMatches::class, extensionAbility: self::TRACK),
        ];
    }

    public function giftActions(Gift $gift): array
    {
        return [
            Action::make('ext_matching_gifts_expect')
                ->label('Expect an employer match')
                ->icon(Heroicon::OutlinedBuildingOffice2)
                ->authorize(self::TRACK)
                ->visible(fn (): bool => $gift->isPosted() && ! $gift->isReversal() && $gift->standingCents() > 0)
                ->modalHeading('Expect an employer match')
                ->modalDescription('Nothing is added to the ledger now. The employer\'s gift is recorded when it arrives.')
                ->modalSubmitActionLabel('Expect the match')
                ->schema([
                    ConstituentSelect::make('employer_id')
                        ->label('Employer')
                        ->only(ConstituentType::Organization)
                        ->excluding($gift->donor_id)
                        ->default(fn (): ?int => $this->employerOf($gift->donor))
                        ->helperText('An organization on file. Add the employer under People & Households first if it is new.')
                        ->required(),
                    MoneyInput::make('amount')
                        ->label('Amount expected')
                        ->default($gift->standingCents())
                        ->required(),
                ])
                ->action(function (array $data, Action $action, ExpectMatchAction $expect, Component $livewire) use ($gift): void {
                    $user = Auth::user();

                    try {
                        $match = $expect->handle(
                            $gift,
                            Constituent::query()->findOrFail((int) $data['employer_id']),
                            is_int($data['amount']) ? $data['amount'] : null,
                            $user instanceof User ? $user : null,
                        );
                    } catch (InvariantViolationException $exception) {
                        Notification::make()->danger()->title(e($exception->getMessage()))->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title(e("A match from {$match->employer?->display_name} is expected"))
                        ->send();

                    $livewire->dispatch('matching-gifts-changed');
                }),
        ];
    }

    /**
     * Where the donor works now, if their profile says so and names one
     * employer. Of two, the person who records the match chooses.
     */
    private function employerOf(Constituent $donor): ?int
    {
        $employers = $donor->affiliations()
            ->whereNull('ended_on')
            ->where('role', AffiliationRole::Employee)
            ->whereRelation('organization', 'archived_at', null)
            ->limit(2)
            ->pluck('organization_id');

        return $employers->count() === 1 ? (int) $employers->sole() : null;
    }

    public function reportCards(): array
    {
        return [
            new ReportCard(
                key: 'matches',
                title: 'Matching Gifts',
                description: 'Employer matches that are expected, submitted, or received.',
                url: MatchingGifts::getUrl(),
                icon: Heroicon::OutlinedBuildingOffice2,
                extensionAbility: self::TRACK,
            ),
        ];
    }

    public function aiTools(): array
    {
        return [ListMatchingGiftsTool::class];
    }

    public function seedDemoData(): void
    {
        app(SeedDemoMatchesAction::class)->handle();
    }
}
