<?php

declare(strict_types=1);

use App\Actions\Gifts\PostGiftBatchAction;
use App\Actions\Receipts\ProcessReceiptRunAction;
use App\Actions\Receipts\StartReceiptRunAction;
use App\Enums\DeliveryMethod;
use App\Enums\ReceiptChannel;
use App\Enums\ReceiptRunRecipientStatus;
use App\Enums\ReceiptRunStatus;
use App\Enums\ReceiptRunType;
use App\Enums\ReceiptType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\ProcessReceiptRun;
use App\Mail\ReceiptMail;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\OrganizationSetting;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\ReceiptRunRecipient;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptPreflightService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\SampleLedger;

/**
 * A donor for a run, by first name, reached the way the test says.
 *
 * @param  array<string, mixed>  $consent
 */
function runDonor(string $firstName, ?string $email = null, bool $hasAddress = false, array $consent = []): Constituent
{
    $donor = Constituent::factory()->create(['first_name' => $firstName, 'last_name' => 'Nakamura', ...$consent]);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => $email]);
    }

    if ($hasAddress) {
        Address::factory()->primary()->create(['household_id' => $donor->household_id]);
    }

    return $donor;
}

/**
 * Work a run of the given kind through to the end.
 */
function workRun(ReceiptRunType $type, ?GiftBatch $batch = null, ?int $taxYear = null): ReceiptRun
{
    $run = ReceiptRun::factory()->create([
        'type' => $type,
        'gift_batch_id' => $batch?->id,
        'tax_year' => $taxYear,
    ]);

    return app(ProcessReceiptRunAction::class)->handle($run);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    emailIsSetUp();
    Mail::fake();
});

it('saves a run and hands it to the queue', function () {
    Queue::fake();
    $staff = User::factory()->create();

    $run = app(StartReceiptRunAction::class)->handle(ReceiptRunType::AnnualStatements, taxYear: 2025, startedBy: $staff);

    $this->assertDatabaseHas('receipt_runs', [
        'id' => $run->id,
        'type' => 'annual_statements',
        'tax_year' => 2025,
        'gift_batch_id' => null,
        'status' => 'queued',
        'created_by' => $staff->id,
    ]);
    Queue::assertPushed(ProcessReceiptRun::class, fn (ProcessReceiptRun $job): bool => $job->run->is($run));
});

it('refuses to start a run that could not issue a valid receipt', function (Closure $start, string $message) {
    Queue::fake();

    expect($start)->toThrow(InvariantViolationException::class, $message);

    $this->assertDatabaseCount('receipt_runs', 0);
    Queue::assertNothingPushed();
})->with([
    'no legal name or EIN yet' => [
        function () {
            OrganizationSetting::query()->update(['ein' => null]);
            app(OrganizationSettingsService::class)->forget();

            app(StartReceiptRunAction::class)->handle(ReceiptRunType::Unacknowledged);
        },
        'Add the organization\'s legal name and EIN in Settings before issuing receipts.',
    ],
    'a batch that is not posted' => [
        fn () => app(StartReceiptRunAction::class)->handle(ReceiptRunType::Batch, GiftBatch::factory()->create()),
        'Receipts are issued for a batch once it is posted.',
    ],
    'a batch run with no batch' => [
        fn () => app(StartReceiptRunAction::class)->handle(ReceiptRunType::Batch),
        'Receipts are issued for a batch once it is posted.',
    ],
    'a year that has not begun' => [
        fn () => app(StartReceiptRunAction::class)->handle(ReceiptRunType::AnnualStatements, taxYear: 2027),
        'Choose a tax year up to this one.',
    ],
    'statements with no year' => [
        fn () => app(StartReceiptRunAction::class)->handle(ReceiptRunType::AnnualStatements),
        'Choose a tax year up to this one.',
    ],
]);

it('issues, emails, and holds back according to what each donor allows', function () {
    $emailed = recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, giftDate: '2026-03-01');
    $printed = recordGift(runDonor('Botan', 'botan@example.org', hasAddress: true, consent: ['do_not_email' => true]), 20_000, giftDate: '2026-03-02');
    $noAddress = recordGift(runDonor('Chiyo'), 30_000, giftDate: '2026-03-03');
    $noConsent = recordGift(runDonor('Daiki', hasAddress: true, consent: ['do_not_mail' => true]), 40_000, giftDate: '2026-03-04');

    $run = workRun(ReceiptRunType::Unacknowledged);

    expect($run->status)->toBe(ReceiptRunStatus::Finished)
        ->and($run->only(['recipient_count', 'issued_count', 'emailed_count', 'print_count', 'held_count', 'failed_count']))->toBe([
            'recipient_count' => 4,
            'issued_count' => 2,
            'emailed_count' => 1,
            'print_count' => 1,
            'held_count' => 2,
            'failed_count' => 0,
        ])
        ->and($run->exceptions)->toBe([
            ['name' => 'Chiyo Nakamura', 'reason' => 'No email address, and no mailing address.'],
            ['name' => 'Daiki Nakamura', 'reason' => 'No email address, and Do Not Mail.'],
        ])
        ->and($run->finished_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');

    $this->assertDatabaseHas('receipts', [
        'receipt_run_id' => $run->id,
        'constituent_id' => $emailed->donor_id,
        'delivery_method' => DeliveryMethod::Email->value,
        'email_queued_at' => now(),
        'emailed_to' => null,
    ]);
    $this->assertDatabaseHas('receipts', [
        'receipt_run_id' => $run->id,
        'constituent_id' => $printed->donor_id,
        'delivery_method' => DeliveryMethod::PdfPrint->value,
        'email_queued_at' => null,
        'emailed_to' => null,
    ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('aiko@example.org'));
    Mail::assertQueuedCount(1);
    expect(Gift::query()->unacknowledged()->orderBy('gifts.id')->pluck('gifts.id')->all())->toBe([$noAddress->id, $noConsent->id]);
});

it('prints what it would have emailed until the installation sends email, and emails what is left once it does', function () {
    config(['mail.default' => 'log']);
    recordGift(runDonor('Aiko', 'aiko@example.org', hasAddress: true), 10_000, giftDate: '2026-03-01');
    recordGift(runDonor('Botan', 'botan@example.org'), 20_000, giftDate: '2026-03-02');

    $run = workRun(ReceiptRunType::Unacknowledged);

    expect($run->only(['issued_count', 'emailed_count', 'print_count', 'held_count']))->toBe(['issued_count' => 1, 'emailed_count' => 0, 'print_count' => 1, 'held_count' => 1])
        ->and($run->exceptions)->toBe([['name' => 'Botan Nakamura', 'reason' => 'DonorOS is not set up to send email, and no mailing address.']])
        ->and(Receipt::query()->sole()->only(['emailed_to', 'emailed_at', 'email_queued_at']))->toBe(['emailed_to' => null, 'emailed_at' => null, 'email_queued_at' => null]);
    Mail::assertNothingQueued();

    emailIsSetUp();
    $later = workRun(ReceiptRunType::Unacknowledged);

    expect($later->only(['issued_count', 'emailed_count', 'print_count', 'held_count']))->toBe(['issued_count' => 1, 'emailed_count' => 1, 'print_count' => 0, 'held_count' => 0]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('botan@example.org'));
    Mail::assertQueuedCount(1);
});

it('never emails a donor marked Do Not Email, whatever the run', function () {
    recordGift(runDonor('Botan', 'botan@example.org', hasAddress: true, consent: ['do_not_email' => true]), 20_000);

    workRun(ReceiptRunType::Unacknowledged);
    workRun(ReceiptRunType::AnnualStatements, taxYear: 2026);

    Mail::assertNothingQueued();
    $this->assertDatabaseCount('receipts', 2);
    expect(Receipt::query()->whereNotNull('email_queued_at')->orWhereNotNull('emailed_at')->count())->toBe(0);
});

it('issues only what is still waiting when a run is started again', function () {
    recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000);
    $held = runDonor('Chiyo');
    recordGift($held, 30_000);
    workRun(ReceiptRunType::Unacknowledged);

    Address::factory()->primary()->create(['household_id' => $held->household_id]);
    $second = workRun(ReceiptRunType::Unacknowledged);

    expect($second->only(['recipient_count', 'issued_count', 'emailed_count', 'print_count', 'held_count']))->toBe([
        'recipient_count' => 1,
        'issued_count' => 1,
        'emailed_count' => 0,
        'print_count' => 1,
        'held_count' => 0,
    ]);
    $this->assertDatabaseCount('receipts', 2);
    Mail::assertQueuedCount(1);
});

it('issues the receipts of one posted batch and leaves other gifts waiting', function () {
    $batch = GiftBatch::factory()->create();
    $inBatch = recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, batch: $batch);
    app(PostGiftBatchAction::class)->handle($batch);
    $elsewhere = recordGift(runDonor('Botan', 'botan@example.org'), 20_000);

    $run = workRun(ReceiptRunType::Batch, $batch);

    expect($run->issued_count)->toBe(1)
        ->and($inBatch->refresh()->receiptInForce()?->receipt_run_id)->toBe($run->id)
        ->and(Gift::query()->unacknowledged()->pluck('gifts.id')->all())->toBe([$elsewhere->id]);
});

it('issues a joint statement to a household and an individual one to everyone else', function () {
    $ledger = SampleLedger::create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->elena->id, 'email' => 'elena@example.org']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->sam->id, 'email' => 'sam@example.org']);
    Address::factory()->ownedBy($ledger->employer)->primary()->create();

    $run = workRun(ReceiptRunType::AnnualStatements, taxYear: 2026);

    expect($run->only(['recipient_count', 'issued_count', 'emailed_count', 'print_count', 'held_count']))->toBe([
        'recipient_count' => 4,
        'issued_count' => 3,
        'emailed_count' => 2,
        'print_count' => 1,
        'held_count' => 1,
    ])->and($run->exceptions)->toBe([
        ['name' => 'Lakeshore Charitable Fund', 'reason' => 'No email address, and no mailing address.'],
    ]);

    $this->assertDatabaseHas('receipts', [
        'type' => ReceiptType::AnnualStatement->value,
        'household_id' => $ledger->household->id,
        'constituent_id' => null,
        'total_amount_cents' => 145_000,
        'total_tax_deductible_cents' => 137_000,
        'email_queued_at' => now(),
    ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('elena@example.org'));
    $this->assertDatabaseHas('receipts', [
        'type' => ReceiptType::AnnualStatement->value,
        'constituent_id' => $ledger->sam->id,
        'total_amount_cents' => 30_000,
        'email_queued_at' => now(),
    ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('sam@example.org'));
    $this->assertDatabaseMissing('receipts', ['constituent_id' => $ledger->elena->id]);
    $this->assertDatabaseMissing('receipts', ['constituent_id' => $ledger->david->id]);
});

it('lists a run\'s recipients when it begins, and holds back at once those it cannot reach', function () {
    $aiko = recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, giftDate: '2026-03-01');
    $chiyo = recordGift(runDonor('Chiyo'), 30_000, giftDate: '2026-03-03');

    $run = workRun(ReceiptRunType::Unacknowledged);

    expect($run->recipients()->orderBy('position')->get()->map->only(['position', 'name', 'gift_id', 'channel', 'status', 'reason'])->all())->toBe([
        ['position' => 1, 'name' => 'Aiko Nakamura', 'gift_id' => $aiko->id, 'channel' => ReceiptChannel::Email, 'status' => ReceiptRunRecipientStatus::Issued, 'reason' => null],
        ['position' => 2, 'name' => 'Chiyo Nakamura', 'gift_id' => $chiyo->id, 'channel' => ReceiptChannel::MissingAddress, 'status' => ReceiptRunRecipientStatus::Held, 'reason' => 'No email address, and no mailing address.'],
    ])->and($run->recipients()->where('position', 1)->sole()->receipt_id)->toBe($aiko->receiptInForce()?->id);
});

it('works a long run a slice at a time, each job queueing the next', function () {
    foreach (['Aiko', 'Botan', 'Chiyo'] as $day => $name) {
        recordGift(runDonor($name, mb_strtolower($name).'@example.org'), 10_000, giftDate: '2026-03-0'.($day + 1));
    }
    Queue::fake();
    $run = app(StartReceiptRunAction::class)->handle(ReceiptRunType::Unacknowledged);

    (new ProcessReceiptRun($run, 2))->handle(app(ProcessReceiptRunAction::class));

    expect($run->refresh()->only(['status', 'recipient_count', 'issued_count', 'emailed_count']))->toBe([
        'status' => ReceiptRunStatus::Running,
        'recipient_count' => 3,
        'issued_count' => 2,
        'emailed_count' => 2,
    ])->and($run->recipients()->orderBy('position')->pluck('status')->all())->toBe([
        ReceiptRunRecipientStatus::Issued, ReceiptRunRecipientStatus::Issued, ReceiptRunRecipientStatus::Pending,
    ]);
    Queue::assertPushed(ProcessReceiptRun::class, 2);
    Queue::assertPushed(ProcessReceiptRun::class, fn (ProcessReceiptRun $job): bool => $job->run->is($run) && $job->recipients === 2);

    (new ProcessReceiptRun($run, 2))->handle(app(ProcessReceiptRunAction::class));

    expect($run->refresh()->only(['status', 'issued_count', 'emailed_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'issued_count' => 3, 'emailed_count' => 3]);
    Queue::assertPushed(ProcessReceiptRun::class, 2);
    $this->assertDatabaseCount('receipts', 3);
    Mail::assertQueuedCount(3);
});

/**
 * The action as it is on a slow server with a long list: a page holds two
 * records, and a call's time is up as soon as it has done one thing.
 */
function processWithShortSlices(): ProcessReceiptRunAction
{
    app()->when(ReceiptPreflightService::class)->needs('$slice')->give(2);
    app()->when(ProcessReceiptRunAction::class)->needs('$sliceSeconds')->give(0);

    return app(ProcessReceiptRunAction::class);
}

it('lists a long run over several jobs, and issues nothing until the last recipient is listed', function () {
    $gifts = [];

    foreach (['Aiko', 'Botan', 'Chiyo', 'Daichi', 'Emi'] as $day => $name) {
        $gifts[] = recordGift(runDonor($name, mb_strtolower($name).'@example.org'), 10_000, giftDate: '2026-03-0'.($day + 1))->id;
    }
    Queue::fake();
    $run = app(StartReceiptRunAction::class)->handle(ReceiptRunType::Unacknowledged);
    $process = processWithShortSlices();
    $listed = [];

    // Three pages, a job each, and a fourth that finds no more to list.
    foreach (range(1, 3) as $job) {
        (new ProcessReceiptRun($run))->handle($process);
        $listed[] = [$run->refresh()->status, $run->recipient_count, $run->listing_cursor !== null, Receipt::query()->count()];
    }

    expect($listed)->toBe([
        [ReceiptRunStatus::Running, 2, true, 0],
        [ReceiptRunStatus::Running, 4, true, 0],
        [ReceiptRunStatus::Running, 5, true, 0],
    ]);
    Queue::assertPushed(ProcessReceiptRun::class, 4);

    (new ProcessReceiptRun($run))->handle($process);

    expect($run->refresh()->listing_cursor)->toBeNull()
        ->and($run->issued_count)->toBe(1)
        ->and($run->recipients()->orderBy('position')->get()->map->only(['position', 'gift_id'])->all())->toBe(
            array_map(fn (int $index): array => ['position' => $index + 1, 'gift_id' => $gifts[$index]], array_keys($gifts)),
        );

    while ($run->refresh()->status === ReceiptRunStatus::Running) {
        (new ProcessReceiptRun($run))->handle($process);
    }

    expect($run->only(['status', 'recipient_count', 'issued_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'recipient_count' => 5, 'issued_count' => 5]);
    $this->assertDatabaseCount('receipt_run_recipients', 5);
    $this->assertDatabaseCount('receipts', 5);
});

it('carries a listing on from where it stopped, with nobody listed twice', function () {
    foreach (['Aiko', 'Botan', 'Chiyo', 'Daichi', 'Emi'] as $day => $name) {
        recordGift(runDonor($name, mb_strtolower($name).'@example.org'), 10_000, giftDate: '2026-03-0'.($day + 1));
    }
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);
    app()->when(ReceiptPreflightService::class)->needs('$slice')->give(2);
    $process = app(ProcessReceiptRunAction::class);

    // The job is cut short while it saves its second page.
    $pages = 0;
    ReceiptRun::updating(function (ReceiptRun $saved) use (&$pages): void {
        if ($saved->isDirty('listing_cursor') && ($saved->listing_cursor['after'] ?? null) !== null && ++$pages === 2) {
            throw new RuntimeException('The worker was stopped.');
        }
    });

    expect(fn () => $process->handle($run))->toThrow(RuntimeException::class, 'The worker was stopped.')
        ->and($run->refresh()->only(['status', 'recipient_count']))->toBe(['status' => ReceiptRunStatus::Running, 'recipient_count' => 2])
        ->and($run->listing_cursor)->toBe(['after' => ['2026-03-02', $run->recipients()->where('position', 2)->sole()->gift_id]]);
    $this->assertDatabaseCount('receipt_run_recipients', 2);

    $run = $process->handle($run);

    expect($run->only(['status', 'recipient_count', 'issued_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'recipient_count' => 5, 'issued_count' => 5])
        ->and($run->recipients()->orderBy('position')->pluck('name')->all())->toBe([
            'Aiko Nakamura', 'Botan Nakamura', 'Chiyo Nakamura', 'Daichi Nakamura', 'Emi Nakamura',
        ]);
    $this->assertDatabaseCount('receipts', 5);
});

it('writes one joint statement to a household whose members are listed by different jobs', function () {
    SampleLedger::create();
    $first = runDonor('Aaron', 'aaron@example.org');
    $last = Constituent::factory()->inHousehold($first->household)->create(['first_name' => 'Zed', 'last_name' => 'Zimmer']);
    recordGift($first, 10_000, giftDate: '2026-02-01');
    recordGift($last, 20_000, giftDate: '2026-02-02');
    $whole = app(ReceiptPreflightService::class)->forYear(2026);
    $run = ReceiptRun::factory()->forYear(2026)->create();
    $process = processWithShortSlices();

    while ($run->refresh()->status->isPending()) {
        $process->handle($run);
    }

    $listed = $run->recipients()->orderBy('position')->get();

    expect($listed->pluck('name')->all())->toBe(array_map(fn ($recipient): string => $recipient->name, $whole->recipients))
        ->and($listed->where('household_id', $first->household_id))->toHaveCount(1)
        ->and(count($whole->recipients))->toBeGreaterThan(2)
        ->and(Receipt::query()->where('household_id', $first->household_id)->count())->toBe(1);
});

it('lets a second worker that reads the same page save none of it', function () {
    foreach (['Aiko', 'Botan', 'Chiyo'] as $day => $name) {
        recordGift(runDonor($name, mb_strtolower($name).'@example.org'), 10_000, giftDate: '2026-03-0'.($day + 1));
    }
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);
    $process = processWithShortSlices();

    // While this worker reads the first page, another lists the whole run.
    $taken = false;
    Gift::retrieved(function () use ($run, &$taken): void {
        if (! $taken) {
            $taken = true;
            app()->when(ProcessReceiptRunAction::class)->needs('$sliceSeconds')->give(ProcessReceiptRunAction::SLICE_SECONDS);
            app(ProcessReceiptRunAction::class)->handle($run);
        }
    });

    $process->handle($run);

    expect($run->refresh()->only(['status', 'recipient_count', 'issued_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'recipient_count' => 3, 'issued_count' => 3]);
    $this->assertDatabaseCount('receipt_run_recipients', 3);
    $this->assertDatabaseCount('receipts', 3);
});

it('carries on issuing for a run that was under way before a listing kept its place', function () {
    $gift = recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, giftDate: '2026-03-01');
    recordGift(runDonor('Botan', 'botan@example.org'), 10_000, giftDate: '2026-03-02');
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged, 'status' => ReceiptRunStatus::Running, 'recipient_count' => 1]);
    ReceiptRunRecipient::query()->insert([
        'receipt_run_id' => $run->id, 'position' => 1, 'name' => 'Aiko Nakamura', 'gift_id' => $gift->id,
        'constituent_id' => $gift->donor_id, 'channel' => 'email', 'status' => 'pending',
    ]);

    $run = app(ProcessReceiptRunAction::class)->handle($run);

    expect($run->only(['status', 'recipient_count', 'issued_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'recipient_count' => 1, 'issued_count' => 1]);
    $this->assertDatabaseCount('receipt_run_recipients', 1);
});

it('receipts nobody twice when a slice is worked again', function () {
    recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, giftDate: '2026-03-01');
    recordGift(runDonor('Botan', 'botan@example.org'), 20_000, giftDate: '2026-03-02');
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);
    $process = app(ProcessReceiptRunAction::class);

    $process->handle($run, 1);
    $process->handle($run, 1);
    $run = $process->handle($run, 1);
    $process->handle($run, 1);

    expect($run->only(['status', 'recipient_count', 'issued_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'recipient_count' => 2, 'issued_count' => 2]);
    $this->assertDatabaseCount('receipt_run_recipients', 2);
    $this->assertDatabaseCount('receipts', 2);
    Mail::assertQueuedCount(2);
});

it('passes over a recipient that another worker receipted in the meantime', function () {
    recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, giftDate: '2026-03-01');
    $second = recordGift(runDonor('Botan', 'botan@example.org'), 20_000, giftDate: '2026-03-02');
    recordGift(runDonor('Chiyo', 'chiyo@example.org'), 30_000, giftDate: '2026-03-03');
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);

    // While the first receipt is issued here, another worker takes the second recipient.
    $taken = false;
    Receipt::created(function () use ($run, &$taken): void {
        if (! $taken) {
            $taken = true;
            $run->recipients()->where('position', 2)->update(['status' => 'issued']);
        }
    });

    $run = app(ProcessReceiptRunAction::class)->handle($run);

    expect($run->only(['status', 'issued_count']))->toBe(['status' => ReceiptRunStatus::Finished, 'issued_count' => 3])
        ->and($second->receiptInForce())->toBeNull();
    $this->assertDatabaseCount('receipts', 2);
    Mail::assertQueuedCount(2);
});

it('keeps a receipt only when what became of its recipient is saved with it', function () {
    recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000, giftDate: '2026-03-01');
    $second = recordGift(runDonor('Botan', 'botan@example.org'), 20_000, giftDate: '2026-03-02');
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);

    // The second receipt is issued, and its recipient cannot be saved.
    ReceiptRunRecipient::saving(function (ReceiptRunRecipient $recipient): void {
        if ($recipient->position === 2) {
            throw new RuntimeException('The recipient could not be saved.');
        }
    });

    expect(fn () => app(ProcessReceiptRunAction::class)->handle($run))->toThrow(RuntimeException::class, 'The recipient could not be saved.');

    expect($second->receiptInForce())->toBeNull()
        ->and($run->recipients()->orderBy('position')->pluck('status')->all())->toBe([ReceiptRunRecipientStatus::Issued, ReceiptRunRecipientStatus::Pending]);
    $this->assertDatabaseCount('receipts', 1);

    (new ProcessReceiptRun($run))->failed(null);

    expect($run->refresh()->only(['status', 'issued_count', 'exceptions']))->toBe([
        'status' => ReceiptRunStatus::Failed,
        'issued_count' => 1,
        'exceptions' => [['name' => 'This run', 'reason' => 'The run stopped before it finished. Receipts already issued are kept. Start a new run to issue the rest.']],
    ]);
});

it('gives the reason when a gift was receipted by another run first', function () {
    $gift = recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000);
    $first = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);
    $second = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged]);
    $process = app(ProcessReceiptRunAction::class);

    // Both runs list the gift before either has issued its receipt.
    $process->handle($first, 1);
    $second->recipients()->create(['position' => 1, 'name' => 'Aiko Nakamura', 'gift_id' => $gift->id, 'constituent_id' => $gift->donor_id, 'channel' => ReceiptChannel::Email]);
    $second->forceFill(['status' => ReceiptRunStatus::Running, 'recipient_count' => 1])->save();
    $second = $process->handle($second);

    $number = $gift->receiptInForce()?->formattedNumber();

    expect($second->only(['status', 'issued_count', 'failed_count', 'exceptions']))->toBe([
        'status' => ReceiptRunStatus::Finished,
        'issued_count' => 0,
        'failed_count' => 1,
        'exceptions' => [['name' => 'Aiko Nakamura', 'reason' => "This gift already has receipt {$number}. Void that receipt to issue another."]],
    ]);
    $this->assertDatabaseCount('receipts', 1);
    Mail::assertQueuedCount(1);
});

it('does nothing to a run that has already finished', function () {
    recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000);
    $run = ReceiptRun::factory()->finished()->create(['type' => ReceiptRunType::Unacknowledged]);

    app(ProcessReceiptRunAction::class)->handle($run);

    $this->assertDatabaseCount('receipts', 0);
    Mail::assertNothingQueued();
});

it('marks an interrupted run as stopped and keeps what it issued', function () {
    recordGift(runDonor('Aiko', 'aiko@example.org'), 10_000);
    $run = ReceiptRun::factory()->create(['type' => ReceiptRunType::Unacknowledged, 'status' => ReceiptRunStatus::Running]);
    Receipt::factory()->create(['receipt_run_id' => $run->id]);

    $stopped = app(ProcessReceiptRunAction::class)->fail($run, 'The run stopped before it finished.');

    expect($stopped->status)->toBe(ReceiptRunStatus::Failed)
        ->and($stopped->exceptions)->toBe([['name' => 'This run', 'reason' => 'The run stopped before it finished.']])
        ->and($stopped->finished_at)->not->toBeNull();
    $this->assertDatabaseCount('receipts', 1);
});

it('leaves a finished run finished when its job reports a failure late', function () {
    $run = ReceiptRun::factory()->finished()->create(['type' => ReceiptRunType::Unacknowledged]);

    (new ProcessReceiptRun($run))->failed(null);

    expect($run->refresh()->status)->toBe(ReceiptRunStatus::Finished)
        ->and($run->exceptions)->toBe([]);
});
