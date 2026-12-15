<?php

declare(strict_types=1);

use App\Enums\ExtensionRule;
use App\Services\Extensions\Data\InspectionFinding;
use App\Services\Extensions\ExtensionInspector;
use Tests\Fixtures\Extensions\ExtensionOnDisk;

/*
 * The check reads an extension's files and reports each rule of RFC 002
 * they can be seen to break. Each case here is Event Tickets, an extension
 * that keeps every rule, with one file that does not.
 */

afterEach(fn () => ExtensionOnDisk::remove());

/**
 * A class of Event Tickets with the given body.
 */
function ticketsClass(string $body): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Example\\Tickets;\n\n{$body}\n";
}

/**
 * A migration of Event Tickets that runs the given statements.
 */
function ticketsMigration(string $statements): string
{
    return <<<PHP
        <?php

        declare(strict_types=1);

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                {$statements}
            }
        };

        PHP;
}

/**
 * What the check finds, as plain values.
 *
 * @param  list<InspectionFinding>  $findings
 * @return list<array{rule: string, file: string, line: int|null, message: string}>
 */
function found(array $findings): array
{
    return array_map(fn (InspectionFinding $finding): array => $finding->toArray(), $findings);
}

it('finds nothing in an extension that keeps every rule', function () {
    $directory = ExtensionOnDisk::write();

    expect(found((new ExtensionInspector)->inspect($directory)))->toBe([]);
});

it('reports a file that breaks a rule, and where', function (array $files, ExtensionRule $rule, string $file, ?int $line, string $says) {
    $directory = ExtensionOnDisk::write($files);

    $findings = (new ExtensionInspector)->inspect($directory);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->rule)->toBe($rule)
        ->and($findings[0]->file)->toBe($file)
        ->and($findings[0]->line)->toBe($line)
        ->and($findings[0]->message)->toContain($says);
})->with([
    'a file without strict types' => [
        ['src/Plain.php' => "<?php\n\nnamespace Example\\Tickets;\n\nfinal class Plain {}\n"],
        ExtensionRule::StrictTypes, 'src/Plain.php', 1, 'does not begin with declare(strict_types=1)',
    ],
    'a test without strict types' => [
        ['tests/SeatsTest.php' => "<?php\n\nit('seats a guest', fn () => expect(true)->toBeTrue());\n"],
        ExtensionRule::StrictTypes, 'tests/SeatsTest.php', 1, 'does not begin with declare(strict_types=1)',
    ],
    'an import of an internal class' => [
        ['src/Matching.php' => ticketsClass("use App\\Models\\Constituent;\nuse App\\Services\\Imports\\ImportMatcher;\n\nfinal class Matching {}")],
        ExtensionRule::Seam, 'src/Matching.php', 8, '[App\Services\Imports\ImportMatcher] is not a public seam',
    ],
    'an internal class in a grouped import' => [
        ['src/Receipts.php' => ticketsClass("use App\\Services\\{Money\\MoneyService, Receipts\\ReceiptDeliveryService as Delivery};\n\nfinal class Receipts {}")],
        ExtensionRule::Seam, 'src/Receipts.php', 7, '[App\Services\Receipts\ReceiptDeliveryService] is not a public seam',
    ],
    'an imported function of the core' => [
        ['src/Helpers.php' => ticketsClass("use function App\\Support\\cents;\n\nfinal class Helpers {}")],
        ExtensionRule::Seam, 'src/Helpers.php', 7, '[App\Support\cents] is not a public seam',
    ],
    'an internal class by its full name' => [
        ['src/Pages.php' => ticketsClass("final class Pages\n{\n    public const string HOME = \\App\\Filament\\Pages\\Home::class;\n}")],
        ExtensionRule::Seam, 'src/Pages.php', 9, '[App\Filament\Pages\Home] is not a public seam',
    ],
    'an internal class named as text' => [
        ['src/Resolver.php' => ticketsClass("final class Resolver\n{\n    public function matcher(): object\n    {\n        return app('App\\\\Services\\\\Imports\\\\ImportMatcher');\n    }\n}")],
        ExtensionRule::Seam, 'src/Resolver.php', 11, '[App\Services\Imports\ImportMatcher] is not a public seam',
    ],
    'an internal class in a file without a namespace' => [
        ['config/tickets.php' => "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    'demo' => App\\Services\\Demo\\DemoMode::class,\n    'gift' => App\\Models\\Gift::class,\n];\n"],
        ExtensionRule::Seam, 'config/tickets.php', 6, '[App\Services\Demo\DemoMode] is not a public seam',
    ],
    'an internal class in a view' => [
        ['resources/views/seats.blade.php' => "<div>\n    {{ app(\\App\\Services\\Stewardship\\StewardshipQueueService::class)->count() }}\n</div>\n"],
        ExtensionRule::Seam, 'resources/views/seats.blade.php', 2, '[App\Services\Stewardship\StewardshipQueueService] is not a public seam',
    ],
    'a table without the prefix' => [
        ['database/migrations/2026_02_01_000000_create_seats.php' => ticketsMigration("Schema::create('seats', function (Blueprint \$table) {\n            \$table->id();\n        });")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_create_seats.php', 14, "[seats] is not the extension's table. Every table it creates or changes is named ext_tickets_*",
    ],
    'a column added to a core table' => [
        ['database/migrations/2026_02_01_000000_add_seat_to_gifts.php' => ticketsMigration("Schema::table('gifts', function (Blueprint \$table) {\n            \$table->string('seat')->nullable();\n        });")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_add_seat_to_gifts.php', 14, "[gifts] is not the extension's table",
    ],
    'a table renamed out of the prefix' => [
        ['database/migrations/2026_02_01_000000_rename_orders.php' => ticketsMigration("Schema::rename('ext_tickets_orders', 'orders');")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_rename_orders.php', 14, "[orders] is not the extension's table",
    ],
    'a table that is not named as text' => [
        ['database/migrations/2026_02_01_000000_create_holds.php' => ticketsMigration("Schema::create(config('tickets.table'), function (Blueprint \$table) {\n            \$table->id();\n        });")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_create_holds.php', 14, 'The table is not named as text',
    ],
    'a foreign key that binds a core row' => [
        ['database/migrations/2026_02_01_000000_create_holds.php' => ticketsMigration("Schema::create('ext_tickets_holds', function (Blueprint \$table) {\n            \$table->foreignId('constituent_id')->constrained('constituents');\n        });")],
        ExtensionRule::ForeignKey, 'database/migrations/2026_02_01_000000_create_holds.php', 15, 'A foreign key to [constituents] uses cascadeOnDelete() or nullOnDelete()',
    ],
    'a foreign key that restricts by name' => [
        ['database/migrations/2026_02_01_000000_create_holds.php' => ticketsMigration("Schema::create('ext_tickets_holds', function (Blueprint \$table) {\n            \$table->foreignId('gift_id');\n            \$table->foreign('gift_id')->references('id')->on('gifts')->onDelete('restrict');\n        });")],
        ExtensionRule::ForeignKey, 'database/migrations/2026_02_01_000000_create_holds.php', 16, 'A foreign key to [gifts] uses cascadeOnDelete() or nullOnDelete()',
    ],
    'a foreign key whose table is left to be worked out' => [
        ['database/migrations/2026_02_01_000000_create_holds.php' => ticketsMigration("Schema::create('ext_tickets_holds', function (Blueprint \$table) {\n            \$table->foreignId('household_id')->constrained();\n        });")],
        ExtensionRule::ForeignKey, 'database/migrations/2026_02_01_000000_create_holds.php', 15, 'A foreign key to a table outside ext_tickets_* uses cascadeOnDelete() or nullOnDelete()',
    ],
    'SQL that alters a core table' => [
        ['database/migrations/2026_02_01_000000_alter_gifts.php' => ticketsMigration("DB::statement('ALTER TABLE gifts ADD COLUMN seat varchar(8)');")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_alter_gifts.php', 14, "[gifts] is not the extension's table",
    ],
    'a trigger on a core table' => [
        ['database/migrations/2026_02_01_000000_watch_gifts.php' => ticketsMigration("DB::unprepared(<<<'SQL'\n            CREATE TRIGGER ext_tickets_watch AFTER INSERT OR UPDATE ON gifts\n            FOR EACH ROW EXECUTE FUNCTION ext_tickets_note();\n            SQL);")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_watch_gifts.php', 15, "[gifts] is not the extension's table",
    ],
    'SQL that writes to a core table' => [
        ['database/migrations/2026_02_01_000000_backfill.php' => ticketsMigration("DB::statement(\"update gifts set memo = 'Gala' where id = 1\");")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_backfill.php', 14, "[gifts] is not the extension's table",
    ],
    'SQL whose table is not named as text' => [
        ['database/migrations/2026_02_01_000000_alter_orders.php' => ticketsMigration("\$orders = 'ext_tickets_orders';\n        DB::statement(\"alter table {\$orders} add column note text\");")],
        ExtensionRule::TablePrefix, 'database/migrations/2026_02_01_000000_alter_orders.php', 15, 'The table is not named as text',
    ],
    'a write to a core table through the query builder' => [
        ['src/Seating.php' => ticketsClass("use Illuminate\\Support\\Facades\\DB;\n\nfinal class Seating\n{\n    public function seat(int \$gift): void\n    {\n        DB::table('gifts')\n            ->where('id', \$gift)\n            ->update(['memo' => 'Table 4']);\n    }\n}")],
        ExtensionRule::CoreWrite, 'src/Seating.php', 15, 'This writes to [gifts]',
    ],
    'a row removed from a core table in a migration' => [
        ['database/migrations/2026_02_01_000000_tidy.php' => ticketsMigration("DB::table('tasks')->whereNull('due_on')->delete();")],
        ExtensionRule::CoreWrite, 'database/migrations/2026_02_01_000000_tidy.php', 14, 'This writes to [tasks]',
    ],
    'no tests' => [
        ['tests/GuardrailsTest.php' => null],
        ExtensionRule::Tests, 'tests', null, 'The extension has no tests.',
    ],
    'no test that records what it writes' => [
        ['tests/GuardrailsTest.php' => "<?php\n\ndeclare(strict_types=1);\n\nit('seats a guest', fn () => expect(true)->toBeTrue());\n"],
        ExtensionRule::Tests, 'tests', null, "Keep one that calls expectWritesOnlyTo('ext_tickets_', ...)",
    ],
    'no package file' => [
        ['composer.json' => null],
        ExtensionRule::Manifest, 'composer.json', null, 'The extension has no composer.json.',
    ],
    'a package file that is not JSON' => [
        ['composer.json' => '{"name": "example/donoros-tickets",'],
        ExtensionRule::Manifest, 'composer.json', null, 'composer.json could not be read as JSON.',
    ],
    'no namespace' => [
        ['composer.json' => '{"extra": {"laravel": {"providers": ["Example\\\\Tickets\\\\TicketsServiceProvider"]}}}'],
        ExtensionRule::Manifest, 'composer.json', null, 'composer.json maps no namespace under autoload.psr-4.',
    ],
    'a namespace whose folder is not there' => [
        ['composer.json' => '{"autoload": {"psr-4": {"Example\\\\Tickets\\\\": "src/", "Example\\\\Tickets\\\\Support\\\\": "support"}}, "extra": {"laravel": {"providers": ["Example\\\\Tickets\\\\TicketsServiceProvider"]}}}'],
        ExtensionRule::Manifest, 'composer.json', null, 'composer.json maps [Example\Tickets\Support\] to [support], which is not there.',
    ],
    'no provider' => [
        ['composer.json' => '{"autoload": {"psr-4": {"Example\\\\Tickets\\\\": "src/"}}}'],
        ExtensionRule::Manifest, 'composer.json', null, 'composer.json names no service provider under extra.laravel.providers, so the extension is never loaded.',
    ],
    'a provider that has no file' => [
        ['composer.json' => '{"autoload": {"psr-4": {"Example\\\\Tickets\\\\": "src/"}}, "extra": {"laravel": {"providers": ["Example\\\\Tickets\\\\BoxOfficeServiceProvider"]}}}'],
        ExtensionRule::Manifest, 'composer.json', null, 'The provider [Example\Tickets\BoxOfficeServiceProvider] is in no file under the namespaces composer.json maps.',
    ],
    'a DonorOS it was built for that is not a version' => [
        ['composer.json' => '{"autoload": {"psr-4": {"Example\\\\Tickets\\\\": "src/"}}, "extra": {"laravel": {"providers": ["Example\\\\Tickets\\\\TicketsServiceProvider"]}, "donoros": {"requires": ">=1.2"}}}'],
        ExtensionRule::Manifest, 'composer.json', null, 'extra.donoros.requires is [>=1.2], which is not a version such as 1.2.',
    ],
]);

it('reports a directory whose name is not a slug', function () {
    $directory = ExtensionOnDisk::write(slug: 'Event-Tickets');

    $findings = (new ExtensionInspector)->inspect($directory);

    expect($findings[0]->rule)->toBe(ExtensionRule::Manifest)
        ->and($findings[0]->file)->toBe('.')
        ->and($findings[0]->message)->toContain('[Event-Tickets] is not one.');
});

it('holds a table to the prefix of the directory it is in', function () {
    $directory = ExtensionOnDisk::write(slug: 'box_office');

    $rules = array_unique(array_map(fn (InspectionFinding $finding): string => $finding->rule->value, (new ExtensionInspector)->inspect($directory)));

    expect(array_values($rules))->toBe(['table_prefix', 'foreign_key', 'core_write']);
});

it('reports every finding in a file, not the first alone', function () {
    $directory = ExtensionOnDisk::write([
        'src/Reach.php' => ticketsClass("use App\\Http\\Controllers\\GivingPageController;\nuse App\\Livewire\\QuickGift;\n\nfinal class Reach {}"),
    ]);

    $findings = (new ExtensionInspector)->inspect($directory);

    expect(array_map(fn (InspectionFinding $finding): string => $finding->location(), $findings))->toBe(['src/Reach.php:7', 'src/Reach.php:8']);
});

it('leaves an extension\'s tests and its dependencies out of the seams', function () {
    $directory = ExtensionOnDisk::write([
        'tests/SeatsTest.php' => "<?php\n\ndeclare(strict_types=1);\n\nuse App\\Services\\Imports\\ImportMatcher;\n\nit('seats a guest', fn () => expect(ImportMatcher::class)->toBeString());\n",
        'vendor/acme/tool/src/Tool.php' => "<?php\n\nuse App\\Livewire\\QuickGift;\n",
        'node_modules/tool/index.php' => "<?php\n\nuse App\\Livewire\\QuickGift;\n",
    ]);

    expect((new ExtensionInspector)->inspect($directory))->toBe([]);
});

it('does not ask for tests where the installation carries none', function () {
    $directory = ExtensionOnDisk::write(['tests/GuardrailsTest.php' => null]);

    expect((new ExtensionInspector)->inspect($directory, withTests: false))->toBe([]);
});
