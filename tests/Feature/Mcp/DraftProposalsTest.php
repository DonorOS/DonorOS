<?php

declare(strict_types=1);

use App\Actions\Assistant\Data\ToolResult;
use App\Actions\Assistant\RunAssistantToolAction;
use App\Mcp\Tools\AddGiftToDraftBatchTool;
use App\Mcp\Tools\CreateDonorTool;
use App\Mcp\Tools\LogDonorNoteTool;
use App\Mcp\Tools\StageDraftBatchTool;
use App\Mcp\Tools\UpdateDonorContactTool;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\Interaction;
use App\Models\McpAuditLog;
use App\Models\User;
use App\Services\Mcp\Data\DraftProposal;

/*
 * What a person reads before a draft is saved: the whole of it, in words,
 * and nothing is written to show it.
 */

beforeEach(function (): void {
    scriptAssistant();
    $this->user = User::factory()->create();
    $this->elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $this->fund = Fund::factory()->create(['name' => 'Food Pantry']);
});

/**
 * @param  class-string  $tool
 * @param  array<string, mixed>  $arguments
 */
function proposed(string $tool, array $arguments): DraftProposal|ToolResult
{
    return app(RunAssistantToolAction::class)->propose(test()->user, app($tool), $arguments);
}

it('shows a new donor', function (): void {
    $proposal = proposed(CreateDonorTool::class, ['first_name' => 'Amara', 'last_name' => 'Osei', 'email' => 'amara@example.org', 'address_line1' => '12 Harbor Lane', 'city' => 'Portland', 'region' => 'ME', 'postal_code' => '04101']);

    expect($proposal)->title->toBe('Add Amara Osei')
        ->and(implode("\n", $proposal->details))->toContain('A person, with a household of their own', 'amara@example.org', '12 Harbor Lane', 'Portland', '04101')
        ->and(Constituent::query()->count())->toBe(1);
});

it('shows a change of contact details, and whom an address changes for', function (): void {
    $proposal = proposed(UpdateDonorContactTool::class, ['donor_id' => $this->elena->id, 'phone' => '555-0142', 'address_line1' => '12 Harbor Lane', 'city' => 'Portland', 'region' => 'ME', 'postal_code' => '04101']);

    expect($proposal)->title->toBe('Change how Elena Morales is reached')
        ->and(implode("\n", $proposal->details))->toContain('555-0142', '12 Harbor Lane', 'everyone in the household')
        ->and($this->elena->refresh()->primaryPhone)->toBeNull();
});

it('shows a task', function (): void {
    $proposal = proposed(LogDonorNoteTool::class, ['donor_id' => $this->elena->id, 'type' => 'task', 'subject' => 'Call about the gala', 'due_on' => '2027-01-15']);

    expect($proposal)
        ->title->toBe('Add a task about Elena Morales')
        ->confirm->toBe('Add the task')
        ->details->toBe(['Subject' => 'Call about the gala', 'Due' => 'Jan 15, 2027'])
        ->and(Interaction::query()->count())->toBe(0);
});

it('shows a batch and a draft gift, with amounts as money', function (): void {
    $batch = proposed(StageDraftBatchTool::class, ['name' => 'Checks, Dec 12', 'default_fund_id' => $this->fund->id, 'expected_count' => 3, 'expected_total_cents' => 125_000]);

    expect($batch)->details->toMatchArray(['Name' => 'Checks, Dec 12', 'Fund' => 'Food Pantry', 'Gifts expected' => '3', 'Total expected' => '$1,250.00'])
        ->and(GiftBatch::query()->count())->toBe(0);

    $open = GiftBatch::factory()->create(['name' => 'Morning mail', 'default_fund_id' => $this->fund->id]);
    $gift = proposed(AddGiftToDraftBatchTool::class, ['batch_id' => $open->id, 'donor_id' => $this->elena->id, 'amount_cents' => 25_000, 'check_number' => '1041']);

    expect($gift)->title->toBe('Add a draft gift of $250.00 from Elena Morales')
        ->details->toMatchArray(['Batch' => 'Morning mail', 'Check number' => '1041', 'Fund' => 'Food Pantry'])
        ->and(Gift::query()->count())->toBe(0);
});

it('refuses here what the tool would refuse, in the same words', function (string $tool, array $arguments): void {
    $refusal = proposed($tool, $arguments);
    $answer = app(RunAssistantToolAction::class)->handle($this->user, app($tool), $arguments);

    expect($refusal)->toBeInstanceOf(ToolResult::class)
        ->isError->toBeTrue()
        ->and($answer->isError)->toBeTrue()
        ->and($answer->answer)->toBe($refusal->answer);
})->with([
    'no such donor' => [LogDonorNoteTool::class, ['donor_id' => 999_999, 'type' => 'note', 'body' => 'Hello']],
    'an empty note' => [LogDonorNoteTool::class, fn () => ['donor_id' => test()->elena->id, 'type' => 'note']],
    'no contact detail' => [UpdateDonorContactTool::class, fn () => ['donor_id' => test()->elena->id]],
    'a donor with no name' => [CreateDonorTool::class, ['email' => 'someone@example.org']],
    'no such batch' => [AddGiftToDraftBatchTool::class, fn () => ['batch_id' => 999_999, 'donor_id' => test()->elena->id, 'amount_cents' => 100]],
    'no such fund' => [StageDraftBatchTool::class, ['default_fund_id' => 999_999]],
]);

it('leaves showing a draft out of the activity log, because nothing was done', function (): void {
    proposed(LogDonorNoteTool::class, ['donor_id' => $this->elena->id, 'type' => 'note', 'body' => 'Kind']);

    expect(McpAuditLog::query()->count())->toBe(0);
});
