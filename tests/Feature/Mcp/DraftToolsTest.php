<?php

declare(strict_types=1);

use App\Actions\Mcp\CreateMcpTokenAction;
use App\Enums\AddressType;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftStatus;
use App\Enums\InteractionType;
use App\Enums\McpOutcome;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Enums\PaymentMethod;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\AddGiftToDraftBatchTool;
use App\Mcp\Tools\CreateDonorTool;
use App\Mcp\Tools\LogDonorNoteTool;
use App\Mcp\Tools\StageDraftBatchTool;
use App\Mcp\Tools\UpdateDonorContactTool;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\Interaction;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\Passport;

/*
 * What the drafting tools write: through the workspace's own actions, as
 * the person the connection acts for, and never anything that posts.
 */

beforeEach(function (): void {
    $this->fund = Fund::factory()->create(['name' => 'Food Pantry']);
    OrganizationSetting::factory()->create(['default_fund_id' => $this->fund->id]);
    $this->user = User::factory()->create();
    Passport::actingAs($this->user, ['mcp:read', 'mcp:write']);
});

/**
 * @return array<string, mixed>
 */
function drafted(TestResponse $response): array
{
    $response->assertOk();

    return (fn (): array => $this->structuredContent() ?? [])->call($response);
}

describe('create_donor', function (): void {
    it('adds a person with a household, and how they are reached', function (): void {
        $result = drafted(DonorOsServer::tool(CreateDonorTool::class, [
            'first_name' => 'Amara',
            'last_name' => 'Osei',
            'email' => 'Amara.Osei@Example.org',
            'phone' => '555-0142',
            'address_line1' => '12 Harbor Lane',
            'city' => 'Portland',
            'region' => 'ME',
            'postal_code' => '04101',
        ]));

        $donor = Constituent::query()->sole();

        expect(array_key_first($result))->toBe('review_url')
            ->and($result['review_url'])->toBe(route('filament.app.resources.people.view', ['record' => $donor]))
            ->and($donor->display_name)->toBe('Amara Osei')
            ->and($donor->household)->not->toBeNull()
            ->and($donor->primaryEmail?->email)->toBe('amara.osei@example.org')
            ->and($donor->primaryPhone?->number)->toBe('555-0142')
            ->and($donor->household?->addresses()->sole())
            ->line1->toBe('12 Harbor Lane')
            ->is_primary->toBeTrue()
            ->type->toBe(AddressType::Home)
            ->and($result['others_with_the_same_name'])->toBe([]);
    });

    it('records the request without the name, email, or address it was given', function (): void {
        DonorOsServer::tool(CreateDonorTool::class, ['first_name' => 'Amara', 'last_name' => 'Osei', 'email' => 'amara@example.org'])->assertOk();

        $entry = McpAuditLog::query()->sole();

        expect($entry->outcome)->toBe(McpOutcome::Succeeded)
            ->and($entry->tier)->toBe(McpTier::Draft)
            ->and($entry->subject_id)->toBe(Constituent::query()->sole()->id)
            ->and($entry->arguments)->toBe([
                'email' => '[text, 17 characters]',
                'first_name' => '[text, 5 characters]',
                'last_name' => '[text, 4 characters]',
            ]);
    });

    it('refuses an email address already on file, in any case, and writes nothing', function (): void {
        $existing = Constituent::factory()->create();
        EmailAddress::factory()->for($existing)->create(['email' => 'pat@example.org']);

        DonorOsServer::tool(CreateDonorTool::class, ['first_name' => 'Pat', 'email' => 'PAT@example.org'])
            ->assertHasErrors(["already on file for constituent {$existing->id}"]);

        expect(Constituent::query()->count())->toBe(1)
            ->and(McpAuditLog::query()->sole())
            ->outcome->toBe(McpOutcome::Refused)
            ->message->not->toContain('pat@example.org');
    });

    it('adds an organization, and needs its name', function (): void {
        drafted(DonorOsServer::tool(CreateDonorTool::class, ['type' => 'organization', 'organization_name' => 'Harbor Rotary', 'address_line1' => '1 Main St']));
        DonorOsServer::tool(CreateDonorTool::class, ['type' => 'organization'])->assertHasErrors(['organization name']);
        DonorOsServer::tool(CreateDonorTool::class, ['email' => 'nobody@example.org'])->assertHasErrors(['Give a first or last name.']);

        expect(Constituent::query()->sole())
            ->display_name->toBe('Harbor Rotary')
            ->household_id->toBeNull()
            ->and(Constituent::query()->sole()->addresses()->sole()->type)->toBe(AddressType::Work);
    });

    it('points out others with the same name', function (): void {
        $other = Constituent::factory()->create(['first_name' => 'Sam', 'last_name' => 'Lee']);

        $result = drafted(DonorOsServer::tool(CreateDonorTool::class, ['first_name' => 'Sam', 'last_name' => 'Lee']));

        expect(array_column($result['others_with_the_same_name'], 'id'))->toBe([$other->id]);
    });
});

describe('update_donor_contact', function (): void {
    it('makes the new email and phone primary, and keeps the old ones', function (): void {
        $donor = Constituent::factory()->create();
        EmailAddress::factory()->for($donor)->create(['email' => 'old@example.org', 'is_primary' => true]);

        $result = drafted(DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id, 'email' => 'new@example.org', 'phone' => '555-0199']));

        expect($result['contact'])->toMatchArray(['email' => 'new@example.org', 'phone' => '555-0199'])
            ->and($donor->emailAddresses()->orderBy('email')->pluck('is_primary', 'email')->all())->toBe(['new@example.org' => true, 'old@example.org' => false]);
    });

    it('leaves a note on the timeline that says what was set and through which connection, and holds none of it', function (): void {
        $donor = Constituent::factory()->create();

        drafted(DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id, 'email' => 'new@example.org', 'address_line1' => '9 Elm St', 'city' => 'Salem', 'postal_code' => '01970', 'region' => 'MA']));

        $note = $donor->interactions()->sole();

        expect($note->type)->toBe(InteractionType::Note)
            ->and($note->subject)->toBe('Contact details changed through an AI connection')
            ->and($note->body)->toBe('A new primary email address and primary mailing address were set. What was on file before is kept, and is no longer primary.')
            ->and($note->created_via)->not->toBeNull()
            ->and($note->created_by)->toBe(auth()->id());

        drafted(DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id, 'phone' => '555-0199']));

        expect($donor->interactions()->latest('id')->first()?->body)->toBe('A new primary phone number was set. What was on file before is kept, and is no longer primary.');
    });

    it('leaves no note when the change is refused', function (): void {
        $donor = Constituent::factory()->create();
        EmailAddress::factory()->for(Constituent::factory())->create(['email' => 'taken@example.org']);

        DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id, 'email' => 'taken@example.org', 'phone' => '555-0100'])->assertHasErrors(['already on file']);

        expect($donor->interactions()->count())->toBe(0)
            ->and($donor->phoneNumbers()->count())->toBe(0);
    });

    it('moves a person\'s household to a new primary address', function (): void {
        [$primary, $spouse] = couple();

        drafted(DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $spouse->id, 'address_line1' => '9 Elm St', 'city' => 'Salem', 'postal_code' => '01970', 'region' => 'MA']));

        expect($primary->household?->addresses()->where('is_primary', true)->sole()->line1)->toBe('9 Elm St')
            ->and($spouse->addresses()->count())->toBe(0);
    });

    it('refuses nothing to set, an archived constituent, and another\'s email', function (): void {
        $donor = Constituent::factory()->create();
        $archived = Constituent::factory()->create(['archived_at' => now()]);
        $other = Constituent::factory()->create();
        EmailAddress::factory()->for($other)->create(['email' => 'taken@example.org']);

        DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id])->assertHasErrors(['Give an email address, a phone number, or a mailing address']);
        DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $archived->id, 'phone' => '555-0100'])->assertHasErrors(['is archived']);
        DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id, 'email' => 'taken@example.org'])->assertHasErrors(["already on file for constituent {$other->id}"]);
        DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => 999_999, 'phone' => '555-0100'])->assertHasErrors(['No constituent has the id 999999']);

        expect($donor->emailAddresses()->count())->toBe(0);
    });

    it('takes no field but contact details', function (): void {
        $donor = Constituent::factory()->create(['first_name' => 'Ruth']);

        drafted(DonorOsServer::tool(UpdateDonorContactTool::class, ['donor_id' => $donor->id, 'phone' => '555-0100', 'first_name' => 'Changed', 'do_not_email' => true]));

        expect($donor->refresh())
            ->first_name->toBe('Ruth')
            ->do_not_email->toBeFalse();
    });
});

describe('log_donor_note', function (): void {
    it('logs a note as the person, marked with the connection', function (): void {
        $donor = Constituent::factory()->create();

        $result = drafted(DonorOsServer::tool(LogDonorNoteTool::class, ['donor_id' => $donor->id, 'type' => 'call', 'subject' => 'Thank-you call', 'body' => 'Thanked her for the spring gift.', 'occurred_on' => '2026-12-01']));

        expect(Interaction::query()->sole())
            ->type->toBe(InteractionType::Call)
            ->created_by->toBe($this->user->id)
            ->created_via->toBe('AI connection')
            ->occurred_at->toDateString()->toBe('2026-12-01')
            ->and($result['logged']['created_via'])->toBe('AI connection')
            ->and($result['review_url'])->toBe(route('filament.app.resources.people.view', ['record' => $donor]));
    });

    it('logs a task with a due date, and refuses a due date on anything else', function (): void {
        $donor = Constituent::factory()->create();

        drafted(DonorOsServer::tool(LogDonorNoteTool::class, ['donor_id' => $donor->id, 'type' => 'task', 'subject' => 'Send the annual report', 'due_on' => '2027-01-15']));
        DonorOsServer::tool(LogDonorNoteTool::class, ['donor_id' => $donor->id, 'type' => 'note', 'body' => 'x', 'due_on' => '2027-01-15'])
            ->assertHasErrors(['Only a task has a due date.']);
        DonorOsServer::tool(LogDonorNoteTool::class, ['donor_id' => $donor->id, 'type' => 'note'])
            ->assertHasErrors(['Write a subject or a note.']);

        expect(Interaction::query()->sole())
            ->type->toBe(InteractionType::Task)
            ->due_on->toDateString()->toBe('2027-01-15')
            ->assigned_to->toBe($this->user->id);
    });

    it('names the connection by its token when one made it', function (): void {
        $donor = Constituent::factory()->create();
        $token = app(CreateMcpTokenAction::class)->handle($this->user, 'Claude Code on my laptop', McpTier::Draft, McpTokenLifetime::Quarter)->accessToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeaders(['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
                'name' => 'log_donor_note',
                'arguments' => ['donor_id' => $donor->id, 'type' => 'note', 'body' => 'Prefers a call to email.'],
            ]])
            ->assertOk()
            ->assertJsonPath('result.isError', false);

        expect(Interaction::query()->sole()->created_via)->toBe('Claude Code on my laptop');
    });
});

describe('stage_draft_batch', function (): void {
    it('opens a batch with its tally, marked with the connection', function (): void {
        $result = drafted(DonorOsServer::tool(StageDraftBatchTool::class, [
            'name' => 'Checks, Dec 12',
            'deposit_date' => '2026-12-12',
            'default_fund_id' => $this->fund->id,
            'expected_count' => 2,
            'expected_total_cents' => 35_000,
        ]));

        $batch = GiftBatch::query()->sole();

        expect($batch)
            ->status->toBe(GiftBatchStatus::Open)
            ->created_by->toBe($this->user->id)
            ->created_via->toBe('AI connection')
            ->default_payment_method->toBe(PaymentMethod::Check)
            ->expected_total_cents->toBe(35_000)
            ->and($result['review_url'])->toBe(route('filament.app.resources.gift-batches.enter', ['record' => $batch]))
            ->and($result['batch']['created_via'])->toBe('AI connection');
    });

    it('refuses an archived fund or one that does not exist', function (): void {
        $archived = Fund::factory()->create(['archived_at' => now()]);

        DonorOsServer::tool(StageDraftBatchTool::class, ['default_fund_id' => $archived->id])->assertHasErrors(["Fund {$archived->id} is archived"]);
        DonorOsServer::tool(StageDraftBatchTool::class, ['default_fund_id' => 999_999])->assertHasErrors(['No fund has the id 999999']);

        expect(GiftBatch::query()->count())->toBe(0);
    });
});

describe('add_gift_to_draft_batch', function (): void {
    it('keys a draft gift with the batch\'s defaults, and shows the batch against its tally', function (): void {
        $donor = Constituent::factory()->create();
        $batch = GiftBatch::factory()->expecting(2, 35_000)->create(['deposit_date' => '2026-12-12', 'default_payment_method' => PaymentMethod::Check]);

        $result = drafted(DonorOsServer::tool(AddGiftToDraftBatchTool::class, ['batch_id' => $batch->id, 'donor_id' => $donor->id, 'amount_cents' => 25_000, 'check_number' => '4411']));

        $gift = Gift::query()->sole();

        expect($gift)
            ->status->toBe(GiftStatus::Draft)
            ->batch_id->toBe($batch->id)
            ->amount_cents->toBe(25_000)
            ->payment_method->toBe(PaymentMethod::Check)
            ->check_number->toBe('4411')
            ->gift_date->toDateString()->toBe('2026-12-12')
            ->and($gift->designations()->sole()->fund_id)->toBe($this->fund->id)
            ->and($result['batch'])->toMatchArray(['gift_count' => 1, 'total_cents' => 25_000, 'count_difference' => -1, 'total_difference_cents' => -10_000, 'balanced' => false])
            ->and(app(RevenueService::class)->total(Period::allTime())->all())->toBe([]);
    });

    it('refuses a batch that is closed or posted', function (string $state): void {
        $donor = Constituent::factory()->create();
        $batch = GiftBatch::factory()->{$state}()->create();

        DonorOsServer::tool(AddGiftToDraftBatchTool::class, ['batch_id' => $batch->id, 'donor_id' => $donor->id, 'amount_cents' => 1_000])
            ->assertHasErrors(["Batch {$batch->id} is not open"]);

        expect(Gift::query()->count())->toBe(0);
    })->with(['closed', 'posted']);

    it('refuses an archived donor', function (): void {
        $donor = Constituent::factory()->create(['archived_at' => now()]);
        $batch = GiftBatch::factory()->create();

        DonorOsServer::tool(AddGiftToDraftBatchTool::class, ['batch_id' => $batch->id, 'donor_id' => $donor->id, 'amount_cents' => 1_000])
            ->assertHasErrors(["Constituent {$donor->id} is archived"]);
    });

    it('stops at a check that may already be keyed, until the person confirms', function (): void {
        $donor = Constituent::factory()->create();
        $batch = GiftBatch::factory()->create();
        $arguments = ['batch_id' => $batch->id, 'donor_id' => $donor->id, 'amount_cents' => 5_000, 'check_number' => '1093'];

        drafted(DonorOsServer::tool(AddGiftToDraftBatchTool::class, $arguments));
        DonorOsServer::tool(AddGiftToDraftBatchTool::class, $arguments)->assertHasErrors(['has the same donor and check number']);
        drafted(DonorOsServer::tool(AddGiftToDraftBatchTool::class, [...$arguments, 'allow_possible_duplicate' => true]));

        expect(Gift::query()->count())->toBe(2);
    });

    it('takes no negative amount', function (): void {
        $donor = Constituent::factory()->create();
        $batch = GiftBatch::factory()->create();

        DonorOsServer::tool(AddGiftToDraftBatchTool::class, ['batch_id' => $batch->id, 'donor_id' => $donor->id, 'amount_cents' => -5_000])
            ->assertHasErrors();

        expect(Gift::query()->count())->toBe(0);
    });
});
