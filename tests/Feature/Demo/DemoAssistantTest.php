<?php

declare(strict_types=1);

use App\Actions\Assistant\TestAssistantAction;
use App\Actions\Assistant\UpdateAssistantSettingsAction;
use App\Enums\AssistantArea;
use App\Enums\AssistantStarter;
use App\Exceptions\InvariantViolationException;
use App\Filament\Pages\AiConnections;
use App\Livewire\Assistant;
use App\Models\AssistantMessage;
use App\Models\AssistantUsage;
use App\Models\GiftBatch;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Assistant\Drivers\DemoDriver;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;
use Tests\Fixtures\SampleLedger;

/*
 * The assistant on a public demo: it answers set questions from the sample
 * data with the tools a model would use, and asks no AI.
 */

uses(BootsInDemoMode::class);

beforeEach(function (): void {
    OrganizationSetting::factory()->create();
    $this->ledger = SampleLedger::create();
    $this->actingAs($this->user = User::factory()->create());
});

/**
 * Ask on a screen, and give what the panel shows.
 */
function askTheDemo(AssistantScreen $screen, AssistantStarter|string $question): string
{
    $panel = Livewire::test(Assistant::class, ['on' => $screen])->call('open');

    $question instanceof AssistantStarter
        ? $panel->call('start', $question->value)
        : $panel->set('question', $question)->call('ask');

    for ($step = 0; $step < 5 && $panel->get('status') === 'working'; $step++) {
        $panel->call('step');
    }

    $panel->assertSet('status', 'ready');

    return AssistantMessage::query()->latest('id')->firstOrFail()->content['text'];
}

it('is on for every visitor, with no provider behind it', function (): void {
    expect(app(AssistantDrivers::class)->current())->toBeInstanceOf(DemoDriver::class)
        ->and(app(AssistantService::class)->isAvailableTo($this->user))->toBeTrue();
});

it('answers every question it offers from the sample data', function (AssistantStarter $starter): void {
    $gift = recordGift($this->ledger->elena, 12_500);
    $batch = GiftBatch::factory()->create();

    $screen = match ($starter->tool()) {
        'get_donor_profile' => new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', $this->ledger->elena->id),
        'get_gift_detail' => new AssistantScreen(AssistantArea::Gifts, 'Gift', 'gift', $gift->id),
        'get_batch_detail' => new AssistantScreen(AssistantArea::Gifts, 'Batch entry', 'gift_batch', $batch->id),
        default => new AssistantScreen(AssistantArea::Overview, 'Home'),
    };

    // A question belongs to the area whose tools answer it.
    foreach (AssistantArea::cases() as $area) {
        if ($screen->recordId === null && in_array($starter, AssistantStarter::on(new AssistantScreen($area, 'A page')), true)) {
            $screen = new AssistantScreen($area, 'A page');
            break;
        }
    }

    $answer = askTheDemo($screen, $starter);

    expect($answer)->not->toBe('')
        ->not->toContain('no longer here')
        ->not->toContain('This demo answers')
        ->not->toContain('untrusted_text')
        ->and(AssistantUsage::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with(AssistantStarter::cases());

it('answers with the figures of the record on the screen', function (): void {
    $answer = askTheDemo(new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', $this->ledger->elena->id), AssistantStarter::AboutDonor);

    expect($answer)->toStartWith('Elena Morales has given **$');
});

it('says plainly that it answers nothing else', function (): void {
    expect(askTheDemo(new AssistantScreen(AssistantArea::Overview, 'Home'), 'What is the weather?'))->toStartWith('This demo answers the questions offered below');
});

it('says so when the record is gone', function (): void {
    expect(askTheDemo(new AssistantScreen(AssistantArea::Gifts, 'Gift', 'gift', 999_999), AssistantStarter::AboutGift))->toContain('no longer here');
});

it('cannot be turned off, limited, or made to ask a provider', function (): void {
    expect(fn () => app(UpdateAssistantSettingsAction::class)->handle(false, null))->toThrow(InvariantViolationException::class)
        ->and(fn () => app(TestAssistantAction::class)->handle($this->user))->toThrow(InvariantViolationException::class);

    Livewire::test(AiConnections::class, ['tab' => 'assistant'])
        ->assertActionHidden('assistant')
        ->assertActionHidden('testAssistant')
        ->assertSeeHtml('data-assistant-status="demo"')
        ->assertDontSeeHtml('data-assistant-provider');
});
