<?php

declare(strict_types=1);

use App\Contracts\Extensions\Data\ExtensionAbility;
use App\Contracts\Extensions\DeclaresAbilities;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\Ability;
use App\Enums\UserRole;
use App\Filament\Pages\Extensions;
use App\Models\User;
use App\Services\Extensions\ExtensionAbilities;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Filament\Contracts\Plugin;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\SampleExtension;
use Tests\Fixtures\Extensions\SampleSeatingPage;

/*
 * An ability an extension declares (RFC 002, section 3): held by the roles
 * the extension names and by Admin, checked under its name like an ability
 * of the core, and held by nobody while the extension is off.
 */

beforeEach(function () {
    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['sample']]);
});

/**
 * An extension that declares one ability, under the name it is given.
 */
function extensionDeclaring(string $ability): DonorOSExtension
{
    return new class($ability) implements DeclaresAbilities, DonorOSExtension
    {
        public function __construct(private readonly string $ability) {}

        public function slug(): string
        {
            return 'raffle';
        }

        public function name(): string
        {
            return 'Raffle';
        }

        public function version(): string
        {
            return '1.0.0';
        }

        public function description(): string
        {
            return 'Draws a winner.';
        }

        public function settingsUrl(): ?string
        {
            return null;
        }

        public function filamentPlugin(): ?Plugin
        {
            return null;
        }

        public function abilities(): array
        {
            return [new ExtensionAbility($this->ability, 'Draw the winner', [UserRole::Viewer])];
        }
    };
}

it('is held by the roles the extension names, and by an admin', function (UserRole $role, bool $held) {
    $user = User::factory()->role($role)->create();

    expect($user->can(SampleExtension::SEATING))->toBe($held)
        ->and(Gate::forUser($user)->allows(SampleExtension::SEATING))->toBe($held)
        ->and(app(ExtensionAbilities::class)->allows($user, SampleExtension::SEATING))->toBe($held);
})->with([
    'admin, who holds every ability' => [UserRole::Admin, true],
    'development, whom the extension names' => [UserRole::Development, true],
    'finance' => [UserRole::Finance, false],
    'viewer' => [UserRole::Viewer, false],
]);

it('is held by nobody who is deactivated', function () {
    expect(User::factory()->deactivated()->create()->can(SampleExtension::SEATING))->toBeFalse();
});

it('is held by nobody while the extension is turned off', function () {
    config(['donoros.extensions.enabled' => []]);

    expect(User::factory()->create()->can(SampleExtension::SEATING))->toBeFalse()
        ->and(app(ExtensionAbilities::class)->declared())->toBe([]);
});

it('is held by nobody once the extension has been set aside', function () {
    app(ExtensionProblems::class)->failed('sample', new RuntimeException('The hall is closed.'));

    expect(User::factory()->create()->can(SampleExtension::SEATING))->toBeFalse();
});

it('answers for no ability the extension did not declare', function (string $ability) {
    expect(User::factory()->create()->can($ability))->toBeFalse();
})->with([
    'another of the same extension' => ['sample.sell-tickets'],
    'one of an extension that is not installed' => ['raffle.draw'],
]);

it('leaves the abilities of the core to the roles of the core', function () {
    expect(User::factory()->finance()->create())
        ->can(Ability::ManageGifts)->toBeTrue()
        ->can(Ability::ManageSettings)->toBeFalse()
        ->and(app(ExtensionAbilities::class)->names(Ability::ManageGifts->value))->toBeFalse();
});

it('sets aside an extension that declares an ability under a name that is not its own', function (string $ability) {
    app(ExtensionRegistry::class)->register(extensionDeclaring($ability));
    config(['donoros.extensions.enabled' => ['sample', 'raffle']]);

    $viewer = User::factory()->viewer()->create();

    expect(app(ExtensionAbilities::class)->declared())->toHaveKeys([SampleExtension::SEATING])->toHaveCount(1)
        ->and($viewer->can($ability))->toBeFalse()
        ->and(app(ExtensionRegistry::class)->isEnabled('raffle'))->toBeFalse()
        ->and(app(ExtensionProblems::class)->failures())->toHaveKey('raffle')
        ->and(app(ExtensionRegistry::class)->isEnabled('sample'))->toBeTrue();
})->with([
    'another extension\'s' => ['sample.use-seating'],
    'an ability of the core' => ['manage-settings'],
    'one with no name after the slug' => ['raffle.'],
    'one in capitals' => ['raffle.Draw'],
]);

it('gives an ability named as it should be to the roles the extension names', function () {
    app(ExtensionRegistry::class)->register(extensionDeclaring('raffle.draw-winner'));
    config(['donoros.extensions.enabled' => ['sample', 'raffle']]);

    expect(User::factory()->viewer()->create()->can('raffle.draw-winner'))->toBeTrue()
        ->and(User::factory()->finance()->create()->can('raffle.draw-winner'))->toBeFalse();
});

it('opens a page of the extension only to those who hold its ability', function (UserRole $role, bool $open) {
    $this->actingAs(User::factory()->role($role)->create());

    expect(SampleSeatingPage::canAccess())->toBe($open);
})->with([
    'admin' => [UserRole::Admin, true],
    'development' => [UserRole::Development, true],
    'finance' => [UserRole::Finance, false],
]);

it('says under Settings who may use what an extension adds', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(Extensions::class)
        ->assertOk()
        ->assertSeeHtml('data-extension-abilities')
        ->assertSeeInOrder(['Use the seating chart:', 'Admin, Development staff']);
});
