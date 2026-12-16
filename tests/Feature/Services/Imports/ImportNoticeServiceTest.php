<?php

declare(strict_types=1);

use App\Contracts\Events\DomainEvent;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Events\ConstituentCreated;
use App\Events\GiftPosted;
use App\Events\GiftReversed;
use App\Events\ReceiptIssued;
use App\Models\ImportRun;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportNoticeService;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\Extensions\OtherExtension;
use Tests\Fixtures\Extensions\SampleExtension;
use Tests\Fixtures\Extensions\SampleListener;

/*
 * An imported record raises the event any such record raises. Before an
 * import starts, a person is told which enabled extensions act on each.
 */

/**
 * Install the sample extension, whose listeners are in its namespace, and
 * enable the extensions named.
 *
 * @param  list<string>  $enabled
 */
function installSampleExtension(array $enabled = ['sample']): void
{
    config(['donoros.extensions.enabled' => $enabled]);
    app(ExtensionRegistry::class)->register(new SampleExtension);
}

it('names the enabled extension that listens for every domain event', function () {
    // Outbound Webhooks is enabled for the suite, and listens for every event.
    $notices = app(ImportNoticeService::class);

    expect($notices->listening(ImportType::Gifts))->toBe(['Outbound Webhooks'])
        ->and($notices->listening(ImportType::Constituents))->toBe(['Outbound Webhooks']);
});

it('names no extension for records that raise no event', function (ImportType $type) {
    expect(app(ImportNoticeService::class)->listening($type))->toBe([]);
})->with([ImportType::Funds, ImportType::Campaigns, ImportType::Notes]);

it('names an extension that listens only for the reversal a refund in a file of gifts raises', function () {
    installSampleExtension();
    Event::listen(GiftReversed::class, SampleListener::class);

    expect(app(ImportNoticeService::class)->listening(ImportType::Gifts))->toBe(['Sample Extension'])
        ->and(app(ImportNoticeService::class)->listening(ImportType::Constituents))->toBe([]);
});

it('names an extension that listens for an event the import raises, however it listens', function (Closure $listener) {
    installSampleExtension();
    Event::listen(GiftPosted::class, $listener());

    $notices = app(ImportNoticeService::class);

    expect($notices->listening(ImportType::Gifts))->toBe(['Sample Extension'])
        ->and($notices->listening(ImportType::Constituents))->toBe([]);
})->with([
    'by a class' => [fn () => SampleListener::class],
    'by a class and its method' => [fn () => SampleListener::class.'@handle'],
    'by a class and a method, as a pair' => [fn () => [SampleListener::class, 'handle']],
    'by an object and a method' => [fn () => [new SampleListener, 'handle']],
    'by a closure written in the extension' => [fn () => SampleListener::closure()],
]);

it('names each extension once, in the order of their names', function () {
    installSampleExtension(['sample', 'webhooks']);
    Event::listen(GiftPosted::class, SampleListener::class);
    Event::listen(DomainEvent::class, [SampleListener::class, 'handle']);

    expect(app(ImportNoticeService::class)->listening(ImportType::Gifts))->toBe(['Outbound Webhooks', 'Sample Extension']);
});

it('names no extension that is not enabled, and none for a listener that is not its own', function () {
    installSampleExtension(enabled: []);
    app(ExtensionRegistry::class)->register(new OtherExtension);
    Event::listen(GiftPosted::class, SampleListener::class);
    Event::listen(ConstituentCreated::class, fn () => null);

    $notices = app(ImportNoticeService::class);

    expect($notices->listening(ImportType::Gifts))->toBe([])
        ->and($notices->listening(ImportType::Constituents))->toBe([]);
});

it('names no extension that listens only for something an import does not raise', function () {
    installSampleExtension();
    Event::listen(ReceiptIssued::class, SampleListener::class);

    expect(app(ImportNoticeService::class)->listening(ImportType::Gifts))->toBe([]);
});

it('says how many records a checked run may write, and who will hear of each', function () {
    $run = ImportRun::factory()->create(['type' => ImportType::Gifts]);
    $run->forceFill(['status' => ImportRunStatus::Ready, 'new_count' => 40, 'match_count' => 2, 'issue_count' => 5])->save();

    $notice = app(ImportNoticeService::class)->forRun($run);

    expect($notice?->records)->toBe(42)
        ->and($notice?->extensions)->toBe(['Outbound Webhooks']);
});

it('says nothing of a run that would write no record, or that no extension hears of', function (ImportType $type, int $new) {
    $run = ImportRun::factory()->create(['type' => $type]);
    $run->forceFill(['status' => ImportRunStatus::Ready, 'new_count' => $new, 'issue_count' => 3])->save();

    expect(app(ImportNoticeService::class)->forRun($run))->toBeNull();
})->with([
    'gifts that all have a problem' => [ImportType::Gifts, 0],
    'funds' => [ImportType::Funds, 4],
]);
