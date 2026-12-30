<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\Data\ImportOptionsData;
use App\Actions\Imports\SaveImportMappingAction;
use App\Actions\Imports\StartImportAction;
use App\Contracts\Payments\PaymentGateway;
use App\Enums\DuplicatePolicy;
use App\Enums\GatewayMode;
use App\Enums\ImportType;
use App\Enums\PaymentMethod;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\ConstituentMatchKey;
use App\Models\EmailAddress;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Models\OrganizationSetting;
use App\Models\PhoneNumber;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Drivers\AssistantDriver;
use App\Services\Constituents\MatchKeyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\PaymentGatewayManager;
use Database\Seeders\DemoNonprofitSeeder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Tests\Fixtures\Assistant\ScriptedAssistant;
use Tests\Fixtures\Extensions\RecordsWrites;
use Tests\Fixtures\FakeGateway;
use Tests\Fixtures\FakeStripe;
use Tests\Fixtures\Mail\RefusingTransport;
use Tests\Fixtures\Payments\NorthwindEvents;
use Tests\Fixtures\StripeEvents;
use Tests\TestCase;

// An official extension keeps its tests beside its code.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', '../extensions/*/tests');

/*
 * Check constraints and ledger triggers exist only on PostgreSQL. Their tests
 * are grouped so that the SQLite run can leave them out, and the PostgreSQL
 * run is expected to finish with none skipped.
 */
pest()->group('pgsql')
    ->beforeEach(function (): void {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Runs on PostgreSQL only.');
        }
    })
    ->in('Feature/Database/Postgres');

/*
 * The export of a pinned view or a Data Health check is a download of its
 * own. This follows the page's Export button as a browser would, with the
 * table searched and sorted as the test left it, and reads the file.
 */
Testable::macro('assertExports', function (string $filename, ?string $content = null): Testable {
    /** @var Testable $this */
    $url = $this->instance()->getAction('export')?->getUrl();

    expect($url)->toBeString();

    $response = test()->get((string) $url)->assertOk()->assertDownload($filename);
    $file = $response->streamedContent();

    if ($content !== null) {
        expect($file)->toBe($content);
    }

    return $this;
});

/**
 * Record a gift through the application's own action. Unless told otherwise
 * it is a posted check, dated 15 March 2026 and designated in full to a new
 * fund. `$details` are `GiftData` arguments by name.
 */
function recordGift(Constituent $donor, int $amountCents, mixed ...$details): Gift
{
    $details['designations'] ??= [new DesignationData(Fund::factory()->create())];

    return app(RecordGiftAction::class)->handle(new GiftData(...[
        'donor' => $donor,
        'giftDate' => '2026-03-15',
        'amountCents' => $amountCents,
        'paymentMethod' => PaymentMethod::Check,
        ...$details,
    ]));
}

/**
 * Do an extension's work and expect every statement that wrote to have
 * written to a table with its prefix, `ext_<slug>_`. What the core does
 * first, such as recording a gift to react to, belongs outside the work.
 *
 * @return list<string> The table of each statement that wrote, in order.
 */
function expectWritesOnlyTo(string $prefix, Closure $work): array
{
    $written = RecordsWrites::during($work);

    expect(array_values(array_unique(array_filter($written, fn (string $table): bool => ! str_starts_with($table, $prefix)))))
        ->toBe([], "An extension writes to no table but its own, and these are not named {$prefix}*.");

    return $written;
}

/**
 * Seed the demo nonprofit as of a fixed moment, so its figures are known.
 */
function seedDemoNonprofit(string $now = '2026-12-12 10:00:00'): void
{
    test()->travelTo($now);
    test()->seed(DemoNonprofitSeeder::class);
}

/**
 * Two people who share a household: its primary member and their spouse.
 *
 * @return array{Constituent, Constituent}
 */
function couple(): array
{
    $primary = Constituent::factory()->create();
    $spouse = Constituent::factory()->inHousehold($primary->household)->create();

    return [$primary, $spouse];
}

/**
 * A person as a record is entered: a name and whatever contact details
 * are given, in a household of their own unless another is named. A
 * factory calls no action, so call `buildMatchKeys()` once the records a
 * test compares are made.
 *
 * @param  array<string, mixed>  $attributes
 */
function personOnFile(string $firstName, string $lastName, ?string $email = null, ?string $phone = null, ?string $street = null, ?string $postalCode = null, array $attributes = []): Constituent
{
    $constituent = Constituent::factory()->create(['first_name' => $firstName, 'last_name' => $lastName, ...$attributes]);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $constituent->id, 'email' => $email]);
    }

    if ($phone !== null) {
        PhoneNumber::factory()->primary()->create(['constituent_id' => $constituent->id, 'number' => $phone]);
    }

    if ($street !== null || $postalCode !== null) {
        Address::factory()->primary()->create(['household_id' => $constituent->household_id, 'line1' => $street ?? '1 Elsewhere Road', 'postal_code' => $postalCode]);
    }

    return $constituent;
}

/**
 * The match keys on file for a constituent, as `kind: key`, in order.
 *
 * @return list<string>
 */
function matchKeysOf(Constituent $constituent): array
{
    return ConstituentMatchKey::query()
        ->where('constituent_id', $constituent->id)
        ->get()
        ->map(fn (ConstituentMatchKey $key): string => "{$key->kind->value}: {$key->key}")
        ->sort()
        ->values()
        ->all();
}

/**
 * Build the match keys of every constituent on file. A factory writes a
 * record as it is told and calls no action, so its keys are built here.
 */
function buildMatchKeys(): void
{
    Constituent::query()->orderBy('id')->get()->each(fn (Constituent $constituent) => app(MatchKeyService::class)->refresh($constituent));
}

/**
 * Acknowledge a gift with a receipt that is in force.
 */
function acknowledge(Gift $gift): Receipt
{
    $receipt = Receipt::factory()->create(['constituent_id' => $gift->donor_id]);
    $receipt->gifts()->attach($gift);

    return $receipt;
}

/**
 * Give the organization what a receipt needs: Riverbend Community Fund,
 * Inc., EIN 12-3456789, at 200 Mill Street, signed by Jordan Ellis.
 */
function organizationReadyForReceipts(mixed ...$attributes): OrganizationSetting
{
    $settings = OrganizationSetting::factory()->readyForReceipts()->create(['name' => 'Riverbend Community Fund', ...$attributes]);

    app(OrganizationSettingsService::class)->forget();

    return $settings;
}

/**
 * Give the installation a mail provider, as MAIL_MAILER=smtp does. The suite
 * runs without one, as a new installation does. Fake mail before a message
 * is sent.
 */
function emailIsSetUp(): void
{
    config(['mail.default' => 'smtp']);
}

/**
 * Give the installation a mail provider that accepts every message, and
 * keeps it where a test can read it. Do not fake mail: the message is sent
 * for real, so a test sees what is recorded once the provider has taken it.
 */
function emailProviderAccepts(): void
{
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
    Mail::purge('smtp');
}

/**
 * Give the installation a mail provider that refuses every message. The
 * suite's queue is `sync`, so the refusal reaches whoever asked: expect a
 * `TransportException` around the call.
 */
function emailProviderRefuses(): void
{
    Mail::extend('refusing', fn (): RefusingTransport => new RefusingTransport);
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'refusing']]);
    Mail::purge('smtp');
}

/**
 * Expect the database to refuse a statement, optionally with a message that
 * names the constraint or quotes the trigger. The statement runs in a
 * savepoint, so the refusal does not end the transaction the test runs in.
 *
 * @param  class-string<Throwable>  $exception
 */
function expectDatabaseToRefuse(Closure $statement, ?string $because = null, string $exception = QueryException::class): void
{
    expect(fn () => DB::transaction($statement))->toThrow($exception, $because);
}

/**
 * The words on the pages of a PDF that dompdf made, line after line, which
 * is enough to say whether a sentence was printed. dompdf writes the text
 * of an embedded font as UTF-16.
 */
function pdfText(string $pdf): string
{
    // dompdf ends a stream with one line feed. A carriage return before it is the stream's own last byte.
    preg_match_all('~/Filter\s*/FlateDecode.*?>>\s*stream\n(.*?)\nendstream~s', $pdf, $streams);

    $lines = [];

    foreach ($streams[1] as $stream) {
        preg_match_all('~\[\(((?:\\\\.|[^\\\\)])*)\)\] TJ~s', (string) gzuncompress($stream), $shown);

        foreach ($shown[1] as $line) {
            $line = strtr($line, ['\\\\' => '\\', '\\(' => '(', '\\)' => ')', '\\r' => "\r"]);

            $lines[] = trim(str_contains($line, "\0") ? mb_convert_encoding($line, 'UTF-8', 'UTF-16BE') : $line);
        }
    }

    return implode(' ', $lines);
}

/**
 * Connect Stripe in test mode, with the signing secret the test events are
 * signed with. The stand-in for Stripe's API is returned, so that a test
 * can prepare what Stripe answers.
 */
function connectStripe(string $secret = 'sk_test_donoros', ?string $webhookSecret = StripeEvents::SECRET): FakeStripe
{
    config(['services.stripe.secret' => $secret, 'services.stripe.webhook_secret' => $webhookSecret]);

    return FakeStripe::install();
}

/**
 * Connect Stripe with subscription sub_1 on file. The driver reads the
 * subscription for the card it charges, when a card charge of it is paid and
 * when it changes.
 *
 * @param  array<string, mixed>  $subscription  Fields of the subscription, such as its `default_payment_method`.
 */
function connectStripeWithSubscription(array $subscription = []): FakeStripe
{
    return connectStripe()->respond('GET /v1/subscriptions/sub_1', StripeEvents::subscription($subscription));
}

/**
 * Choose Northwind Pay, a gateway from outside the core, as the one in use,
 * as an installation does with DONOROS_PAYMENT_GATEWAY.
 */
function chooseNorthwind(GatewayMode $mode = GatewayMode::Test, bool $hasSigningSecret = true): FakeGateway
{
    $northwind = new FakeGateway(mode: $mode, hasSigningSecret: $hasSigningSecret);

    app(PaymentGatewayManager::class)->extend(FakeGateway::PROVIDER, fn (): PaymentGateway => $northwind);
    config(['donoros.payments.gateway' => FakeGateway::PROVIDER]);

    return $northwind;
}

/**
 * Turn the assistant on, with a provider that answers from a script and
 * reaches nothing.
 */
function scriptAssistant(ModelReply|Throwable|Closure ...$answers): ScriptedAssistant
{
    $settings = OrganizationSetting::query()->find(OrganizationSetting::SINGLETON_ID) ?? OrganizationSetting::factory()->create();
    $settings->forceFill(['assistant_enabled' => true])->save();
    app(OrganizationSettingsService::class)->forget();

    $script = new ScriptedAssistant(array_values($answers));

    app(AssistantDrivers::class)->extend(ScriptedAssistant::PROVIDER, fn (): AssistantDriver => $script);
    config(['donoros.assistant.provider' => ScriptedAssistant::PROVIDER]);

    return $script;
}

/**
 * Deliver an event to the webhook endpoint as Stripe does, signed just now.
 *
 * @param  array<string, mixed>  $object
 */
function stripeSends(string $type, array $object, string $id = 'evt_1'): TestResponse
{
    $payload = (string) json_encode(StripeEvents::event($type, $object, $id));

    return test()->call('POST', '/webhooks/stripe', content: $payload, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => StripeEvents::signature($payload),
    ]);
}

/**
 * Deliver an event to the webhook endpoint as Northwind Pay does. Give a
 * signature to send one that Northwind Pay did not make.
 *
 * @param  array<string, mixed>  $data
 */
function northwindSends(string $type, array $data, string $id = 'nwe_1', ?string $signature = null, string $created = NorthwindEvents::OCCURRED_AT): TestResponse
{
    $payload = NorthwindEvents::event($type, $data, $id, $created);

    return test()->call('POST', '/webhooks/northwind', content: $payload, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_NORTHWIND_SIGNATURE' => $signature ?? FakeGateway::sign($payload),
    ]);
}

/**
 * Make a fund the organization's default, which a gateway payment goes to
 * when it names no fund.
 */
function defaultFund(string $name = 'General Fund'): Fund
{
    $fund = Fund::factory()->create(['name' => $name]);

    OrganizationSetting::factory()->create(['default_fund_id' => $fund->id]);
    app(OrganizationSettingsService::class)->forget();

    return $fund;
}

/**
 * A constituent an earlier import brought in, with a legacy ID and, when
 * one is given, an email address.
 *
 * @param  array<string, mixed>  $attributes
 */
function importedDonor(string $legacyId, ?string $email = null, array $attributes = [], string $source = 'legacy_import'): Constituent
{
    $donor = Constituent::factory()->create($attributes);
    $donor->externalReferences()->create(['source' => $source, 'external_id' => $legacyId]);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => $email]);
    }

    return $donor;
}

/**
 * Upload a CSV file and have it checked, with its columns matched as the
 * importer suggests. The check runs at once, as the queue does in tests.
 * `$referenceSource` is the name the file's legacy IDs are kept under.
 */
function checkImport(ImportType $type, string $csv, ?ImportOptionsData $options = null, ?User $by = null, string $referenceSource = 'legacy_import'): ImportRun
{
    $run = app(StartImportAction::class)->handle($type, 'import.csv', $csv, $by ?? User::factory()->create(), $referenceSource);

    return app(SaveImportMappingAction::class)
        ->handle($run, $run->mapping, $options ?? ImportOptionsData::fromArray($run->options))
        ->refresh();
}

/**
 * Import the rows of a checked file that passed the check.
 */
function runImport(ImportRun $run, DuplicatePolicy $policy = DuplicatePolicy::Skip): ImportRun
{
    return app(ConfirmImportAction::class)->handle($run, $policy)->refresh();
}

/**
 * What became of each row of an import, by row number: its status, and
 * what was said about it.
 *
 * @return array<int, array{string, string|null}>
 */
function importRows(ImportRun $run): array
{
    return $run->rows()->orderBy('row_number')->get()
        ->mapWithKeys(fn (ImportRunRow $row): array => [$row->row_number => [$row->status->value, $row->message]])
        ->all();
}

/**
 * The notice shown when a task is completed: the task's subject and whom it
 * concerns, and an Undo that reopens it.
 */
function taskCompletedNotice(Interaction $task, string $description): Notification
{
    return Notification::make()
        ->success()
        ->title('Task completed')
        ->body($description)
        ->seconds(10)
        ->actions([
            Action::make('undoCompleteTask')
                ->label('Undo')
                ->link()
                ->dispatch('undo-complete-task', ['task' => $task->id])
                ->close(),
        ]);
}
