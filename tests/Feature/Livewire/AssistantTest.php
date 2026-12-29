<?php

declare(strict_types=1);

use App\Enums\AssistantArea;
use App\Enums\AssistantDecision;
use App\Enums\AssistantStarter;
use App\Enums\AssistantStatus;
use App\Enums\UserRole;
use App\Exceptions\AssistantUnavailableException;
use App\Livewire\Assistant;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Constituent;
use App\Models\Interaction;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Assistant\Data\AssistantScreen;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\Assistant\ScriptedAssistant;

/*
 * The panel beside each page: what a person sees of a question, and that
 * the browser can only ask for what is offered.
 */

beforeEach(function (): void {
    organizationReadyForReceipts();
    $this->elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $this->actingAs($this->user = User::factory()->create());
});

/**
 * The panel as it is on a page, opened.
 */
function openPanel(?AssistantScreen $screen = null): Testable
{
    return Livewire::test(Assistant::class, ['on' => $screen])->call('open');
}

/**
 * Take the answer as far as it goes, as the panel's script does.
 */
function answerIn(Testable $panel): Testable
{
    for ($step = 0; $step < 20 && $panel->get('status') === 'working'; $step++) {
        $panel->call('step');
    }

    return $panel;
}

it('stands on every page once it is on, and on none while it is off', function (): void {
    $this->get('/')->assertOk()->assertDontSeeHtml('data-assistant-button')->assertDontSeeHtml('id="assistant"');

    scriptAssistant();

    foreach (['/', "/people/{$this->elena->id}", '/gifts', '/ai', '/reports'] as $page) {
        $this->get($page)->assertOk()->assertSeeHtml('data-assistant-button')->assertSeeHtml('id="assistant"');
    }
});

it('leaves every page standing when the server names a provider that is not there', function (): void {
    scriptAssistant();
    config(['donoros.assistant.provider' => 'nobody']);

    $this->get('/')->assertOk()->assertDontSeeHtml('data-assistant-button');
});

it('knows the page it is on', function (): void {
    scriptAssistant();

    $page = $this->get("/people/{$this->elena->id}")->assertOk()->getContent();

    expect(html_entity_decode((string) $page))
        ->toContain('"area":"people"')
        ->toContain('"record_type":"constituent"')
        ->toContain("\"record_id\":{$this->elena->id}");
});

it('asks, looks up, and answers', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id]]),
        ScriptedAssistant::says("Elena has **not** given yet.\n\n- [Her profile](".route('filament.app.resources.people.view', ['record' => $this->elena]).')'),
    );

    $panel = openPanel(new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', $this->elena->id))
        ->assertSee('Looking at: Donor profile')
        ->set('question', 'Has she given?')
        ->call('ask')
        ->assertSet('question', '')
        ->assertSet('status', 'working')
        ->assertSeeHtml('data-assistant-working');

    answerIn($panel)
        ->assertSet('status', 'ready')
        ->assertSee('Has she given?')
        ->assertSee('Looked at donor profile')
        ->assertSeeHtml('<strong>not</strong>')
        ->assertSeeHtml("/people/{$this->elena->id}\">Her profile</a>");

    expect($ai->asked)->toHaveCount(2);
});

it('offers questions that suit the page, and only those the person\'s role can have answered', function (UserRole $role, AssistantScreen $screen, array $offered): void {
    scriptAssistant();
    $this->actingAs(User::factory()->role($role)->create());

    $panel = openPanel($screen);

    foreach (AssistantStarter::cases() as $starter) {
        in_array($starter, $offered, true)
            ? $panel->assertSee($starter->getLabel())
            : $panel->assertDontSee($starter->getLabel());
    }
})->with([
    'an admin on a profile' => [UserRole::Admin, fn () => new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', 1), [AssistantStarter::AboutDonor, AssistantStarter::ThankDonor]],
    'finance on Gifts' => [UserRole::Finance, fn () => new AssistantScreen(AssistantArea::Gifts, 'Gifts'), [AssistantStarter::GiftsToAcknowledge, AssistantStarter::OpenBatches]],
    'a viewer on Gifts' => [UserRole::Viewer, fn () => new AssistantScreen(AssistantArea::Gifts, 'Gifts'), []],
]);

it('asks an offered question, and ignores one that is not', function (): void {
    scriptAssistant(ScriptedAssistant::says('Nobody.'));

    openPanel()->call('start', 'anything else')->assertSet('status', 'ready');
    expect(AssistantConversation::query()->count())->toBe(0);

    answerIn(openPanel()->call('start', AssistantStarter::WhoToReach->value))
        ->assertSee(AssistantStarter::WhoToReach->getLabel())
        ->assertSee('Nobody.');
});

it('shows a draft in words, and saves it only when the person says so', function (): void {
    scriptAssistant(
        ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'call', 'subject' => 'Spring gala']]),
        ScriptedAssistant::says('Logged.'),
    );

    $panel = answerIn(openPanel(new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', $this->elena->id))->set('question', 'Log my call')->call('ask'))
        ->assertSet('status', AssistantStatus::AwaitingApproval->value)
        ->assertSee('Log a call with Elena Morales')
        ->assertSee('Spring gala')
        ->assertSee('Save it');

    expect(Interaction::query()->count())->toBe(0);

    $draft = AssistantMessage::query()->where('decision', AssistantDecision::Pending)->sole();

    answerIn($panel->call('saveDraft', $draft->id))->assertSee('Saved.')->assertSee('Review it')->assertSee('Logged.');

    expect(Interaction::query()->sole()->subject)->toBe('Spring gala');
});

it('lets the person turn a draft down', function (): void {
    scriptAssistant(ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'note', 'body' => 'Kind']]));

    $panel = answerIn(openPanel(new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', $this->elena->id))->set('question', 'Note it')->call('ask'));
    $draft = AssistantMessage::query()->where('decision', AssistantDecision::Pending)->sole();

    $panel->call('declineDraft', $draft->id)->assertSee('Not saved.')->assertSet('status', 'ready');

    expect(Interaction::query()->count())->toBe(0);
});

it('says what is wrong in the panel, and keeps what was typed', function (): void {
    scriptAssistant();

    openPanel()->set('question', '   ')->call('ask')->assertSeeHtml('data-assistant-notice')->assertSet('status', 'ready');

    $long = str_repeat('a', 4_001);
    openPanel()->set('question', $long)->call('ask')->assertSeeHtml('data-assistant-notice')->assertSet('question', $long);
});

it('says why it stopped, and carries on when asked to try again', function (): void {
    scriptAssistant(new AssistantUnavailableException('Scripted AI is busy. Try again in a minute.'), ScriptedAssistant::says('Here it is.'));

    $panel = answerIn(openPanel()->set('question', 'How are we doing?')->call('ask'))
        ->assertSet('status', 'stalled')
        ->assertSee('Scripted AI is busy. Try again in a minute.');

    $panel->call('step', true)->assertSet('status', 'ready')->assertSee('Here it is.');
});

it('stops, and starts over', function (): void {
    scriptAssistant();

    $panel = openPanel()->set('question', 'How are we doing?')->call('ask')->call('stop')->assertSet('status', 'ready');
    $panel->call('startOver')->assertDontSee('How are we doing?');

    expect(AssistantConversation::query()->count())->toBe(0);
});

it('takes twenty questions a minute from one person', function (): void {
    scriptAssistant();
    $panel = openPanel();

    foreach (range(1, 20) as $question) {
        $panel->set('question', "Question {$question}")->call('ask')->call('stop')->assertDontSeeHtml('data-assistant-notice');
    }

    $panel->set('question', 'One more')->call('ask')->assertSee('That is a lot of questions at once.');
});

it('shows no markup and no link of someone else\'s that a model wrote', function (): void {
    scriptAssistant(ScriptedAssistant::says('<img src=x onerror=alert(1)> [Click](https://evil.example/?d=1) ![](https://evil.example/pixel.png) done'));

    answerIn(openPanel()->set('question', 'Hello')->call('ask'))
        ->assertSee('done')
        ->assertDontSeeHtml('evil.example')
        ->assertDontSeeHtml('onerror');
});

it('refuses a screen the browser made up', function (): void {
    scriptAssistant();

    expect(fn () => Livewire::test(Assistant::class)->set('screen', ['area' => 'gifts']))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('reads nothing while it is closed', function (): void {
    scriptAssistant();
    AssistantConversation::factory()->for($this->user)->create();

    DB::enableQueryLog();
    Livewire::test(Assistant::class);

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'assistant_')))->toBeEmpty();
});

it('shows this month\'s use to those who manage settings, and to no one else', function (): void {
    scriptAssistant(ScriptedAssistant::says('Fine.'));
    OrganizationSetting::query()->update(['assistant_monthly_limit_cents' => 2_500]);

    answerIn(openPanel()->set('question', 'How are we doing?')->call('ask'))->assertSee('of $25.00 used this month');

    $this->actingAs(User::factory()->role(UserRole::Development)->create());
    openPanel()->assertDontSeeHtml('data-assistant-month');
});
