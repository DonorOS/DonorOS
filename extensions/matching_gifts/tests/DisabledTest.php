<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Filament\Pages\ViewsAndReports;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Mcp\Servers\DonorOsServer;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\MatchingGiftsExtension;
use DonorOS\MatchingGifts\Mcp\ListMatchingGiftsTool;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\BootsWithExtensionsDisabled;

uses(BootsWithExtensionsDisabled::class);

/*
 * Installed and not enabled: the extension is listed, and does nothing.
 */

it('is found with DonorOS and left off', function () {
    $registry = app(ExtensionRegistry::class);

    expect($registry->find('matching_gifts')?->name())->toBe('Matching Gifts')
        ->and($registry->isEnabled('matching_gifts'))->toBeFalse();
});

it('adds no route, no card, no section, no action, and no AI tool', function () {
    organizationReadyForReceipts();
    $gift = recordGift(Constituent::factory()->create(), 5_000);
    $this->actingAs(User::factory()->create());

    expect(collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'matching-gifts')))->toBeEmpty()
        ->and(DonorOsServer::everyTool())->not->toContain(ListMatchingGiftsTool::class);

    $this->get('/reports/matching-gifts')->assertNotFound();

    Livewire::test(ViewsAndReports::class)->assertOk()->assertDontSee('Matching Gifts');

    Livewire::test(ViewGift::class, ['record' => $gift->id])
        ->assertOk()
        ->assertDontSee('Employer match')
        ->assertActionDoesNotExist('ext_matching_gifts_expect');
});

it('gives its ability to no one, an admin included', function () {
    expect(Gate::forUser(User::factory()->create())->allows(MatchingGiftsExtension::TRACK))->toBeFalse();
});

it('follows nothing that happens to a gift', function () {
    $match = GiftMatch::factory()->create(['gift_id' => recordGift(Constituent::factory()->create(), 5_000)->id]);

    app(ReverseGiftAction::class)->handle($match->gift, ReversalReason::Refund);

    expect($match->refresh()->status)->toBe(MatchStatus::Expected);
});

it('keeps its table, so that turning it on needs no further step', function () {
    expect(Schema::hasTable('ext_matching_gifts_matches'))->toBeTrue();
});
