<?php

declare(strict_types=1);

use App\Services\Extensions\PublicSeams;
use Tests\Fixtures\Extensions\SeamSurface;

/*
 * The public seams are a promise to every extension: within a major
 * version a seam gains, and is never renamed or removed (RFC 002, section
 * 3). What was promised is on record beside this test's fixtures.
 */

/**
 * What the seams offered when they were last recorded.
 *
 * @return array<string, list<string>>
 */
function promisedSeams(): array
{
    return require base_path('tests/Fixtures/Extensions/public-seams.php');
}

it('still offers everything it has promised', function () {
    $current = SeamSurface::current();
    $broken = [];

    foreach (promisedSeams() as $class => $promised) {
        foreach (array_diff($promised, $current[$class] ?? []) as $line) {
            $broken[] = "{$class}: {$line}";
        }
    }

    expect($broken)->toBe([], 'A public seam is not renamed or removed within a major version. If a method only gained an optional parameter at its end, update its line in tests/Fixtures/Extensions/public-seams.php.');
});

it('has everything a seam offers on record', function () {
    $promised = promisedSeams();
    $unrecorded = [];

    foreach (SeamSurface::current() as $class => $offered) {
        foreach (array_diff($offered, $promised[$class] ?? []) as $line) {
            $unrecorded[] = "{$class}: {$line}";
        }
    }

    expect($unrecorded)->toBe([], 'A seam gained something. Add it to tests/Fixtures/Extensions/public-seams.php, so that it is promised from here on.');
});

it('lets an extension use a seam, and nothing else of the core', function (string $name, bool $allowed) {
    expect(PublicSeams::allows($name))->toBe($allowed);
})->with([
    'a contract' => ['App\Contracts\Payments\PaymentGateway', true],
    'a value a contract passes' => ['App\Contracts\Payments\Data\FeeSchedule', true],
    'a domain event' => ['App\Events\GiftPosted', true],
    'a model, to read' => ['App\Models\Gift', true],
    'an action, to write through' => ['App\Actions\Gifts\RecordGiftAction', true],
    'an enum of the schema' => ['App\Enums\GiftStatus', true],
    'a read service' => ['App\Services\Giving\RevenueService', true],
    'a value a read service returns' => ['App\Services\Giving\Data\Period', true],
    'the money service' => ['App\Services\Money\MoneyService', true],
    'the money input' => ['App\Filament\Forms\MoneyInput', true],
    'the constituent picker' => ['App\Filament\Forms\ConstituentSelect', true],
    'a page concern' => ['App\Filament\Concerns\RequiresAbility', true],
    'the exception a broken rule throws' => ['\App\Exceptions\InvariantViolationException', true],
    'a namespace of seams, imported whole' => ['App\Models', true],
    'another service' => ['App\Services\Imports\ImportMatcher', false],
    'the services, imported whole' => ['App\Services', false],
    'a service whose name begins as a seam does' => ['App\Services\GivingPages\GivingPageService', false],
    'the CSV export' => ['App\Services\Export\CsvExportService', false],
    'what draws an extension\'s parts' => ['App\Filament\Extensions\ExtensionParts', false],
    'a page of the workspace' => ['App\Filament\Pages\Home', false],
    'a controller' => ['App\Http\Controllers\GivingPageController', false],
    'the MCP server' => ['App\Mcp\Servers\DonorOsServer', false],
    'the tool an extension adds to AI connections' => ['App\Mcp\Tools\ExtensionTool', true],
    'a tool of the core, which may draft' => ['App\Mcp\Tools\DonorOsTool', false],
    'the page concern for an ability of its own' => ['App\Filament\Concerns\RequiresExtensionAbility', true],
    'what answers for those abilities' => ['App\Services\Extensions\ExtensionAbilities', false],
    'a job' => ['App\Jobs\ProcessImportRun', false],
    'the application provider' => ['App\Providers\AppServiceProvider', false],
]);
