<?php

declare(strict_types=1);

use App\Actions\Assistant\PruneAssistantAction;
use App\Actions\Assistant\TestAssistantAction;
use App\Actions\Assistant\UpdateAssistantSettingsAction;
use App\Exceptions\AssistantUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantUsage;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Assistant\AssistantUsageService;
use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Data\MonthlyUse;
use App\Services\Assistant\Data\TokenPrice;
use App\Services\Assistant\Data\TokenUsage;
use Carbon\CarbonImmutable;
use Tests\Fixtures\Assistant\ScriptedAssistant;

/*
 * What the assistant uses and costs, who may turn it on, and how long
 * anything of it is kept.
 */

it('works out a cost without a float, rounding up', function (): void {
    $price = new TokenPrice(400, 2_000, 20);

    // $4 and $20 for a million tokens: 1,000 in is 4,000 millionths of a dollar.
    expect($price->estimate(new TokenUsage(input: 1_000, output: 100, cacheRead: 10_000)))->toBe(4_000 + 2_000 + 2_000)
        ->and(new MonthlyUse(1, 1, 1, 0, null)->costCents())->toBe(1)
        ->and(new MonthlyUse(0, 0, 0, 0, null)->costCents())->toBe(0);
});

it('adds up this month and leaves out the last', function (): void {
    $this->travelTo('2026-12-15 12:00');
    OrganizationSetting::factory()->create(['assistant_monthly_limit_cents' => 10]);

    AssistantUsage::factory()->create(['input_tokens' => 100, 'output_tokens' => 10, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'cost_micros' => 25_000]);
    AssistantUsage::factory()->create(['input_tokens' => 5, 'output_tokens' => 5, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'cost_micros' => null]);
    AssistantUsage::factory()->create(['cost_micros' => 9_000_000, 'created_at' => '2026-11-30 23:59:59']);

    $month = app(AssistantUsageService::class)->thisMonth();

    expect($month)
        ->requests->toBe(2)
        ->tokens->toBe(120)
        ->unpriced->toBe(1)
        ->and($month->costCents())->toBe(3)
        ->and($month->leftCents())->toBe(7)
        ->and($month->percent())->toBe(25)
        ->and($month->hasReachedLimit())->toBeFalse()
        ->and($month->isPriced())->toBeFalse();
});

it('is turned on only once a provider is connected', function (): void {
    $ai = scriptAssistant();
    OrganizationSetting::query()->update(['assistant_enabled' => false]);
    $ai->connected = false;
    $update = app(UpdateAssistantSettingsAction::class);

    expect(fn () => $update->handle(true, null))->toThrow(InvariantViolationException::class, 'Connect Scripted AI on the server');

    $ai->connected = true;
    expect($update->handle(true, 5_000))->assistant_enabled->toBeTrue()->assistant_monthly_limit_cents->toBe(5_000);
});

it('takes no limit it could not keep', function (): void {
    $ai = scriptAssistant();
    $update = app(UpdateAssistantSettingsAction::class);

    expect(fn () => $update->handle(true, 0))->toThrow(InvariantViolationException::class);

    $ai->price = null;
    expect(fn () => $update->handle(true, 5_000))->toThrow(InvariantViolationException::class, 'does not know what this model costs')
        ->and($update->handle(true, null)->assistant_enabled)->toBeTrue();
});

it('can be turned off whatever the server says of its provider', function (): void {
    scriptAssistant();
    config(['donoros.assistant.provider' => 'nobody']);
    $update = app(UpdateAssistantSettingsAction::class);

    expect(fn () => $update->handle(true, null))->toThrow(InvariantViolationException::class, 'DONOROS_ASSISTANT_PROVIDER')
        ->and($update->handle(false, null)->assistant_enabled)->toBeFalse();
});

it('tests a connection with nothing of the organization\'s in it, and counts the cost', function (): void {
    $ai = scriptAssistant(ScriptedAssistant::says('Ready'));
    OrganizationSetting::query()->update(['assistant_enabled' => false, 'name' => 'Riverside Food Bank']);

    app(TestAssistantAction::class)->handle($user = User::factory()->create());

    expect(json_encode($ai->lastAsked()))->not->toContain('Riverside')->not->toContain($user->name)
        ->and(AssistantUsage::query()->sole()->user_id)->toBe($user->id);
});

it('says why a connection failed', function (ModelReply|Throwable $answer, string $words): void {
    scriptAssistant($answer);

    expect(fn () => app(TestAssistantAction::class)->handle(User::factory()->create()))->toThrow(InvariantViolationException::class, $words);
})->with([
    'refused' => [fn () => new AssistantUnavailableException('Scripted AI did not accept the key.'), 'did not accept the key'],
    'silent' => [fn () => new ModelReply('', [], new TokenUsage), 'answered with nothing'],
]);

it('lets go of a conversation a day after it was last used, and of old use', function (): void {
    $this->travelTo('2026-12-15 12:00');

    $old = AssistantConversation::factory()->create(['last_used_at' => CarbonImmutable::now()->subHours(25)]);
    AssistantMessage::factory()->create(['conversation_id' => $old->id]);
    $recent = AssistantConversation::factory()->create(['last_used_at' => CarbonImmutable::now()->subHours(23)]);
    AssistantUsage::factory()->create(['created_at' => CarbonImmutable::now()->subDays(AssistantUsage::RETENTION_DAYS + 1)]);
    $kept = AssistantUsage::factory()->create();

    expect(app(PruneAssistantAction::class)->handle())->toBe(['conversations' => 1, 'usage' => 1])
        ->and(AssistantConversation::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(AssistantMessage::query()->count())->toBe(0)
        ->and(AssistantUsage::query()->pluck('id')->all())->toBe([$kept->id]);

    $this->artisan('donoros:assistant-prune')->assertSuccessful();
});
