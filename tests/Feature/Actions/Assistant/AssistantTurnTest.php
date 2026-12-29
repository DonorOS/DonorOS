<?php

declare(strict_types=1);

use App\Actions\Assistant\AskAssistantAction;
use App\Actions\Assistant\ClearAssistantConversationAction;
use App\Actions\Assistant\ContinueAssistantAction;
use App\Actions\Assistant\DecideAssistantDraftAction;
use App\Actions\Assistant\StopAssistantAction;
use App\Enums\AssistantArea;
use App\Enums\AssistantDecision;
use App\Enums\AssistantMessageKind;
use App\Enums\AssistantStatus;
use App\Enums\McpOutcome;
use App\Enums\McpTransport;
use App\Exceptions\AssistantUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantUsage;
use App\Models\Constituent;
use App\Models\Interaction;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Assistant\Data\AssistantSaid;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Data\PersonSaid;
use App\Services\Assistant\Data\ToolAnswered;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\Assistant\ScriptedAssistant;

/*
 * A question to the assistant from beginning to end: what the provider is
 * asked, what its answer may do, and what waits for the person.
 */

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $this->profile = new AssistantScreen(AssistantArea::People, 'Elena Morales', 'constituent', $this->elena->id);
});

function askAssistant(User $user, string $question, AssistantScreen $screen, string $session = 'session-1'): AssistantConversation
{
    return app(AskAssistantAction::class)->handle($user, $session, $question, $screen);
}

/**
 * Take the question as far as it goes without the person, as the page does.
 */
function letAssistantAnswer(AssistantConversation $conversation): AssistantConversation
{
    for ($step = 0; $step < 20 && $conversation->refresh()->status === AssistantStatus::Working; $step++) {
        app(ContinueAssistantAction::class)->handle($conversation->user, $conversation);
    }

    return $conversation->refresh();
}

function pendingDraft(AssistantConversation $conversation): AssistantMessage
{
    return $conversation->messages()->where('decision', AssistantDecision::Pending)->firstOrFail();
}

it('looks up the record on the screen and answers', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id]]),
        ScriptedAssistant::says('Elena has not given yet.'),
    );

    $conversation = letAssistantAnswer(askAssistant($this->user, '  Who is this donor? ', $this->profile));
    $messages = $conversation->messages()->get();

    expect($conversation->status)->toBe(AssistantStatus::Ready)
        ->and($messages->pluck('kind')->all())->toBe([AssistantMessageKind::Question, AssistantMessageKind::Reply, AssistantMessageKind::Lookup, AssistantMessageKind::Reply])
        ->and($messages[0]->content['text'])->toBe('Who is this donor?')
        ->and($messages[2]->content['answer'])->toContain('Elena Morales')
        ->and($messages[3]->content['text'])->toBe('Elena has not given yet.');

    $question = $ai->asked[0]->transcript[0];

    expect($question)->toBeInstanceOf(PersonSaid::class)
        ->and($question->context)->toContain("constituent (donor) with id {$this->elena->id}")
        ->not->toContain($this->user->name)
        ->and($ai->asked[0]->instructions)->toContain('How DonorOS records giving')->not->toContain('Elena')
        ->and($ai->asked[1]->transcript[2])->toBeInstanceOf(ToolAnswered::class);
});

it('records each lookup in the activity log, as the assistant\'s and the person\'s', function (): void {
    scriptAssistant(ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id]]), ScriptedAssistant::says('Done.'));

    letAssistantAnswer(askAssistant($this->user, 'Who is this?', $this->profile));

    expect(McpAuditLog::query()->sole())
        ->user_id->toBe($this->user->id)
        ->connection_name->toBe('DonorOS Assistant')
        ->transport->toBe(McpTransport::App)
        ->name->toBe('get_donor_profile')
        ->outcome->toBe(McpOutcome::Succeeded);
});

it('keeps what was said encrypted', function (): void {
    scriptAssistant(ScriptedAssistant::says('Elena is a loyal donor.'));

    letAssistantAnswer(askAssistant($this->user, 'Tell me about Elena', $this->profile));

    expect(DB::table('assistant_messages')->pluck('content')->implode(' '))->not->toContain('Elena')
        ->and(DB::table('assistant_conversations')->value('session_key'))->not->toContain('session-1');
});

it('shows a draft to the person and saves nothing until they agree', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'call', 'subject' => 'Spring gala', 'body' => 'She will come.']]),
        ScriptedAssistant::says('Saved.'),
    );

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Log my call with her', $this->profile));
    $draft = pendingDraft($conversation);

    expect($conversation->status)->toBe(AssistantStatus::AwaitingApproval)
        ->and($draft->content['proposal'])->toBe([
            'title' => 'Log a call with Elena Morales',
            'confirm' => 'Save it',
            'details' => ['Subject' => 'Spring gala', 'What happened' => 'She will come.', 'When' => 'Today'],
        ])
        ->and(Interaction::query()->count())->toBe(0)
        ->and($ai->asked)->toHaveCount(1);

    app(DecideAssistantDraftAction::class)->handle($this->user, $conversation, $draft->id, save: true);

    expect(Interaction::query()->sole())
        ->subject->toBe('Spring gala')
        ->created_by->toBe($this->user->id)
        ->created_via->toBe('DonorOS Assistant')
        ->and($draft->refresh())->decision->toBe(AssistantDecision::Saved)
        ->and($draft->content['review_url'])->toContain("/people/{$this->elena->id}");

    letAssistantAnswer($conversation);

    expect($ai->asked)->toHaveCount(2)
        ->and($ai->lastAsked()->transcript[2]->content)->toContain('review_url');
});

it('saves nothing the person declines, and does not ask the provider about it', function (): void {
    $ai = scriptAssistant(ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'note', 'body' => 'x']]));

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Add a note', $this->profile));
    app(DecideAssistantDraftAction::class)->handle($this->user, $conversation, pendingDraft($conversation)->id, save: false);

    expect($conversation->refresh()->status)->toBe(AssistantStatus::Ready)
        ->and(Interaction::query()->count())->toBe(0)
        ->and($ai->asked)->toHaveCount(1);

    $ai->answer(ScriptedAssistant::says('Of course.'));
    letAssistantAnswer(askAssistant($this->user, 'Something else', $this->profile));

    $transcript = $ai->lastAsked()->transcript;

    // The call was answered, and the earlier question is closed before the next.
    expect($transcript[2]->content)->toContain('chose not to save')
        ->and($transcript[3])->toBeInstanceOf(AssistantSaid::class)
        ->and($transcript[4])->toBeInstanceOf(PersonSaid::class);
});

it('takes a new question as a no to a draft that was left', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'note', 'body' => 'x']]),
        ScriptedAssistant::says('Sure.'),
    );

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Add a note', $this->profile));
    $draft = pendingDraft($conversation);
    letAssistantAnswer(askAssistant($this->user, 'Never mind', $this->profile));

    expect($draft->refresh()->decision)->toBe(AssistantDecision::Declined)
        ->and(fn () => app(DecideAssistantDraftAction::class)->handle($this->user, $conversation, $draft->id, save: true))
        ->toThrow(InvariantViolationException::class, 'already been decided')
        ->and(Interaction::query()->count())->toBe(0);
});

it('waits until every draft is decided', function (): void {
    $note = fn (string $body): ModelReply => ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'note', 'body' => $body]]);
    $both = new ModelReply('', [...$note('One')->calls, ...$note('Two')->calls], $note('')->usage);

    scriptAssistant($both, ScriptedAssistant::says('One was saved.'));

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Two notes', $this->profile));
    app(DecideAssistantDraftAction::class)->handle($this->user, $conversation, pendingDraft($conversation)->id, save: true);

    expect($conversation->refresh()->status)->toBe(AssistantStatus::AwaitingApproval);

    app(DecideAssistantDraftAction::class)->handle($this->user, $conversation, pendingDraft($conversation)->id, save: false);

    expect($conversation->refresh()->status)->toBe(AssistantStatus::Working)
        ->and(Interaction::query()->pluck('body')->all())->toBe(['One']);
});

it('does not show a person a draft that could not be saved', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => 999_999, 'type' => 'call']]),
        ScriptedAssistant::uses(['log_donor_note' => ['type' => 'call']]),
        ScriptedAssistant::says('I could not find them.'),
    );

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Log a call', $this->profile));
    $refused = array_values(array_filter($ai->lastAsked()->transcript, fn (object $entry): bool => $entry instanceof ToolAnswered));

    expect($conversation->messages()->whereNotNull('decision')->exists())->toBeFalse()
        ->and($refused[0])->isError->toBeTrue()->content->toContain('No constituent has the id 999999')
        ->and($refused[1])->isError->toBeTrue()->content->toContain('donor id');
});

it('says so when a rule refuses a draft the person agreed to', function (): void {
    scriptAssistant(
        ScriptedAssistant::uses(['update_donor_contact' => ['donor_id' => $this->elena->id, 'email' => 'elena@example.org']]),
        ScriptedAssistant::says('She is archived.'),
    );

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Set her email', $this->profile));
    $draft = pendingDraft($conversation);
    $this->elena->forceFill(['archived_at' => now()])->save();

    app(DecideAssistantDraftAction::class)->handle($this->user, $conversation, $draft->id, save: true);

    expect($draft->refresh())->decision->toBe(AssistantDecision::Refused)
        ->and($draft->content['answer'])->toContain('archived')
        ->and($conversation->refresh()->status)->toBe(AssistantStatus::Working);
});

it('saves a draft only for the person it was shown to, and only while their role allows it', function (): void {
    scriptAssistant(ScriptedAssistant::uses(['log_donor_note' => ['donor_id' => $this->elena->id, 'type' => 'note', 'body' => 'x']]));

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Add a note', $this->profile));
    $draft = pendingDraft($conversation);
    $decide = fn (User $user) => app(DecideAssistantDraftAction::class)->handle($user, $conversation, $draft->id, save: true);

    expect(fn () => $decide(User::factory()->create()))->toThrow(InvariantViolationException::class, 'no longer here');

    $this->user->forceFill(['role' => 'viewer'])->save();

    expect(fn () => $decide($this->user->refresh()))->toThrow(InvariantViolationException::class, 'Your role')
        ->and(Interaction::query()->count())->toBe(0);
});

it('never runs a tool the person\'s role does not have', function (): void {
    $viewer = User::factory()->viewer()->create();
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id], 'post_gift_batch' => ['batch_id' => 1]]),
        ScriptedAssistant::says('I cannot see that.'),
    );

    letAssistantAnswer(askAssistant($viewer, 'Who is this?', $this->profile));

    expect($ai->asked[0]->tools)->each(fn ($tool) => $tool->name->not->toBe('get_donor_profile'))
        ->and($ai->lastAsked()->transcript[2])->content->toBe('There is no such tool here.')
        ->and(McpAuditLog::query()->count())->toBe(0);
});

it('opens another area\'s tools part of the way through a question', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['open_area' => ['area' => 'reports']]),
        ScriptedAssistant::uses(['find_lapsed_donors' => []]),
        ScriptedAssistant::says('Nobody has lapsed.'),
    );

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Who lapsed?', $this->profile));

    expect(array_column($ai->asked[0]->tools, 'name'))->toContain('open_area')->not->toContain('find_lapsed_donors')
        ->and(array_column($ai->asked[1]->tools, 'name'))->toContain('find_lapsed_donors')
        ->and($conversation->status)->toBe(AssistantStatus::Ready);

    // Reasoning written with fewer tools is not sent with more. The question
    // is put again, and the call it was in the middle of is closed first.
    [$question, $opening, $opened, $closed, $again] = $ai->asked[1]->transcript;

    expect($opening->payload)->toBeNull()
        ->and($opened->content)->toContain('Views & Reports are open')
        ->and($closed)->toBeInstanceOf(AssistantSaid::class)
        ->and($again)->toBeInstanceOf(PersonSaid::class)->context->toBe($question->context)
        ->and($ai->asked[2]->transcript[5]->payload)->toBe('[{"type":"thinking"}]')
        ->and(array_slice($ai->asked[2]->transcript, 0, 5))->toEqual($ai->asked[1]->transcript);
});

it('gives a provider its own answers back only while it is answering them', function (): void {
    $ai = scriptAssistant(
        ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id]]),
        ScriptedAssistant::says('That is Elena.'),
        ScriptedAssistant::says('Yes.'),
    );

    letAssistantAnswer(askAssistant($this->user, 'Who is this?', $this->profile));
    letAssistantAnswer(askAssistant($this->user, 'Are you sure?', $this->profile));

    expect($ai->asked[1]->transcript[1]->payload)->not->toBeNull()
        ->and($ai->asked[2]->transcript[1]->payload)->toBeNull()
        ->and($ai->asked[2]->transcript)->toHaveCount(5);
});

it('ends a question after its last step, whatever the model asks for', function (): void {
    $ai = scriptAssistant(...array_fill(0, ContinueAssistantAction::MOST_STEPS, fn (): ModelReply => ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id]])));

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Go round and round', $this->profile));

    expect($conversation->status)->toBe(AssistantStatus::Ready)
        ->and($ai->asked)->toHaveCount(ContinueAssistantAction::MOST_STEPS)
        ->and($ai->lastAsked()->mayUseTools)->toBeFalse()
        ->and($ai->asked[8]->mayUseTools)->toBeTrue();
});

it('says why it stopped when the provider cannot answer, and goes on when it is tried again', function (): void {
    scriptAssistant(new AssistantUnavailableException('Scripted AI is not answering just now.'), ScriptedAssistant::says('Here now.'));

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));

    expect($conversation)->status->toBe(AssistantStatus::Stalled)->problem->toBe('Scripted AI is not answering just now.')->claim->toBeNull();

    app(ContinueAssistantAction::class)->handle($this->user, $conversation);
    expect($conversation->refresh()->status)->toBe(AssistantStatus::Stalled);

    app(ContinueAssistantAction::class)->handle($this->user, $conversation, again: true);
    expect($conversation->refresh())->status->toBe(AssistantStatus::Ready)->problem->toBeNull();
});

it('reports a fault of its own without showing it', function (): void {
    Exceptions::fake();
    scriptAssistant(new RuntimeException('column "secret" does not exist'));

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));

    Exceptions::assertReported(RuntimeException::class);
    expect($conversation)->status->toBe(AssistantStatus::Stalled)->problem->not->toContain('secret');
});

it('lets go of an answer that comes after the person stopped it, and still counts its cost', function (): void {
    scriptAssistant(function (): ModelReply {
        app(StopAssistantAction::class)->handle($this->user, AssistantConversation::query()->sole());

        return ScriptedAssistant::uses(['get_donor_profile' => ['donor_id' => $this->elena->id]]);
    });

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Who is this?', $this->profile));

    expect($conversation->status)->toBe(AssistantStatus::Ready)
        ->and($conversation->messages()->count())->toBe(1)
        ->and(McpAuditLog::query()->count())->toBe(0)
        ->and(AssistantUsage::query()->count())->toBe(1);
});

it('is asked once however many pages wait for it', function (): void {
    $ai = scriptAssistant(function (): ModelReply {
        $conversation = AssistantConversation::query()->sole();
        app(ContinueAssistantAction::class)->handle($this->user, $conversation);

        expect(fn () => askAssistant($this->user, 'Again', $this->profile))->toThrow(InvariantViolationException::class, 'still answering');

        return ScriptedAssistant::says('Once.');
    });

    letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));

    expect($ai->asked)->toHaveCount(1);
});

it('leaves room for the rest of the workspace when many ask at once', function (): void {
    $ai = scriptAssistant(ScriptedAssistant::says('My turn.'));
    $busy = AssistantConversation::factory()->count(ContinueAssistantAction::AT_ONCE)->create(['status' => AssistantStatus::Working, 'claim' => 'held', 'claimed_until' => now()->addMinute()]);
    $conversation = askAssistant($this->user, 'Hello?', $this->profile);

    app(ContinueAssistantAction::class)->handle($this->user, $conversation);

    expect($conversation->refresh())->status->toBe(AssistantStatus::Working)->steps->toBe(0)->and($ai->asked)->toBe([]);

    // A claim nobody let go of lapses.
    $busy->first()->update(['claimed_until' => now()->subSecond()]);
    app(ContinueAssistantAction::class)->handle($this->user, $conversation);

    expect($conversation->refresh()->status)->toBe(AssistantStatus::Ready);
});

it('counts what each request used, by person and area', function (): void {
    scriptAssistant(ScriptedAssistant::says('Hi.'));

    letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));

    // 1,000 tokens read at $4 a million, and 100 written at $20.
    expect(AssistantUsage::query()->sole())
        ->user_id->toBe($this->user->id)
        ->area->toBe(AssistantArea::People)
        ->model->toBe('script-1')
        ->input_tokens->toBe(1_000)
        ->cost_micros->toBe(6_000);
});

it('stops at the organization\'s monthly limit', function (): void {
    $ai = scriptAssistant(ScriptedAssistant::says('One.'), ScriptedAssistant::says('Two.'));
    OrganizationSetting::query()->sole()->forceFill(['assistant_monthly_limit_cents' => 1])->save();
    app(OrganizationSettingsService::class)->forget();
    AssistantUsage::factory()->create(['cost_micros' => 50_000, 'created_at' => now()->subMonths(2)]);

    foreach (['One', 'Two', 'Three'] as $question) {
        $conversation = letAssistantAnswer(askAssistant($this->user, $question, $this->profile));
    }

    expect($ai->asked)->toHaveCount(2)
        ->and($conversation)->status->toBe(AssistantStatus::Stalled)->problem->toContain('spending limit');
});

it('does not go on under a limit it cannot count toward', function (): void {
    $ai = scriptAssistant();
    $ai->price = null;
    OrganizationSetting::query()->sole()->forceFill(['assistant_monthly_limit_cents' => 1_000])->save();
    app(OrganizationSettingsService::class)->forget();

    $conversation = letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));

    expect($conversation->problem)->toContain('does not know what this model costs')->and($ai->asked)->toBe([]);
});

it('takes no question while it is off, not connected, or not theirs to use', function (): void {
    $ai = scriptAssistant();
    $ask = fn (User $user, string $question = 'Hello?') => fn () => askAssistant($user, $question, $this->profile);

    expect($ask($this->user, '   '))->toThrow(InvariantViolationException::class, 'Write a question')
        ->and($ask($this->user, str_repeat('a', AskAssistantAction::LONGEST + 1)))->toThrow(InvariantViolationException::class, 'under 4,000')
        ->and($ask(User::factory()->deactivated()->create()))->toThrow(InvariantViolationException::class);

    $ai->connected = false;
    expect($ask($this->user))->toThrow(InvariantViolationException::class, 'not connected');

    $ai->connected = true;
    OrganizationSetting::query()->sole()->forceFill(['assistant_enabled' => false])->save();
    app(OrganizationSettingsService::class)->forget();

    expect($ask($this->user))->toThrow(InvariantViolationException::class, 'turned the assistant off')
        ->and(AssistantConversation::query()->count())->toBe(0);
});

it('works while AI connections are off, and drafts nothing while they may only read', function (): void {
    $ai = scriptAssistant(ScriptedAssistant::says('Hi.'), ScriptedAssistant::says('Hi.'));
    OrganizationSetting::query()->sole()->forceFill(['mcp_enabled' => false])->save();
    app(OrganizationSettingsService::class)->forget();

    letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));
    expect($ai->offered())->toContain('log_donor_note');

    OrganizationSetting::query()->sole()->forceFill(['mcp_read_only' => true])->save();
    app(OrganizationSettingsService::class)->forget();

    letAssistantAnswer(askAssistant($this->user, 'Hello?', $this->profile));
    expect($ai->offered())->toContain('get_donor_profile')->not->toContain('log_donor_note')
        ->and($ai->lastAsked()->transcript[2]->context)->toContain('Nothing can be saved');
});

it('keeps each sign-in\'s conversation to itself, until the person begins a new one', function (): void {
    scriptAssistant(ScriptedAssistant::says('A.'), ScriptedAssistant::says('B.'));

    $laptop = letAssistantAnswer(askAssistant($this->user, 'On my laptop', $this->profile));
    $phone = letAssistantAnswer(askAssistant($this->user, 'On my phone', $this->profile, 'session-2'));

    expect($phone->id)->not->toBe($laptop->id);

    app(ClearAssistantConversationAction::class)->handle($this->user, 'session-1');

    expect(AssistantConversation::query()->sole()->id)->toBe($phone->id)
        ->and(AssistantMessage::query()->where('conversation_id', $laptop->id)->exists())->toBeFalse()
        ->and(AssistantUsage::query()->count())->toBe(2);
});

it('sends no more than the last ten questions', function (): void {
    $ai = scriptAssistant(...array_fill(0, 12, ScriptedAssistant::says('Yes.')));

    foreach (range(1, 12) as $number) {
        letAssistantAnswer(askAssistant($this->user, "Question {$number}", $this->profile));
    }

    expect($ai->lastAsked()->transcript)->toHaveCount(19)
        ->and($ai->lastAsked()->transcript[0]->text)->toBe('Question 3');
});
