<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Illuminate\Filesystem\Filesystem;

/**
 * Writes an extension into a directory of its own for a test: Event
 * Tickets, which keeps every rule of RFC 002, with whatever files the test
 * adds, replaces, or leaves out.
 */
final class ExtensionOnDisk
{
    /**
     * @var list<string>
     */
    private static array $roots = [];

    /**
     * @param  array<string, string|null>  $files  Each file by its path from the extension's directory. Null leaves one out.
     * @param  string|null  $root  The folder to write the directory into, when several extensions share one.
     * @return string The extension's directory, named for its slug.
     */
    public static function write(array $files = [], string $slug = 'tickets', ?string $root = null): string
    {
        $root ??= self::root();
        $directory = $root.'/'.$slug;
        $filesystem = new Filesystem;

        foreach ([...self::tickets(), ...$files] as $path => $contents) {
            if ($contents === null) {
                continue;
            }

            $filesystem->ensureDirectoryExists(dirname($directory.'/'.$path));
            $filesystem->put($directory.'/'.$path, $contents);
        }

        return $directory;
    }

    /**
     * Writes a small extension of the given slug, with classes of its own:
     * `Example\<Slug>\<Slug>Extension` and its provider, which leaves
     * `<slug>.registered` and `<slug>.booted` in the container for each
     * stage it was allowed to run.
     *
     * PHP keeps a class for the life of the run, so each test that changes
     * what the classes do gives its extension a slug no other test uses.
     *
     * What `$with` may hold: `requires`, the DonorOS the package asks for;
     * `answers`, the slug the class returns; `register` and `boot`, PHP
     * for those stages to run; `extends`, another parent for the provider;
     * and `files`, to add, replace, or (with null) leave out.
     *
     * @param  array{requires?: string, answers?: string, register?: string, boot?: string, extends?: string, files?: array<string, string|null>}  $with
     * @return string The extension's directory.
     */
    public static function named(string $slug, array $with = [], ?string $root = null): string
    {
        $root ??= self::root();
        $directory = $root.'/'.$slug;
        $studly = str_replace('_', '', ucwords($slug, '_'));
        $namespace = 'Example\\'.$studly;
        $answers = $with['answers'] ?? $slug;
        $register = $with['register'] ?? '';
        $boot = $with['boot'] ?? '';

        $provider = ($with['extends'] ?? null) === null
            ? <<<PHP
                <?php

                declare(strict_types=1);

                namespace Example\\{$studly};

                use App\Contracts\Extensions\DonorOSExtension;
                use App\Providers\ExtensionServiceProvider;

                final class {$studly}ServiceProvider extends ExtensionServiceProvider
                {
                    protected function makeExtension(): DonorOSExtension
                    {
                        return new {$studly}Extension;
                    }

                    protected function migrations(): string
                    {
                        return __DIR__.'/../database/migrations';
                    }

                    protected function registerExtension(): void
                    {
                        {$register}
                        \$this->app->instance('{$slug}.registered', true);
                    }

                    protected function bootExtension(): void
                    {
                        {$boot}
                        \$this->app->instance('{$slug}.booted', true);
                    }
                }

                PHP
            : <<<PHP
                <?php

                declare(strict_types=1);

                namespace Example\\{$studly};

                final class {$studly}ServiceProvider extends {$with['extends']}
                {
                    public function register(): void
                    {
                        \$this->app->instance('{$slug}.registered', true);
                    }
                }

                PHP;

        $files = [
            'composer.json' => (string) json_encode([
                'name' => 'example/donoros-'.str_replace('_', '-', $slug),
                'autoload' => ['psr-4' => [$namespace.'\\' => 'src/']],
                'extra' => [
                    'laravel' => ['providers' => [$namespace.'\\'.$studly.'ServiceProvider']],
                    ...(isset($with['requires']) ? ['donoros' => ['requires' => $with['requires']]] : []),
                ],
            ]),
            "src/{$studly}ServiceProvider.php" => $provider,
            "src/{$studly}Extension.php" => <<<PHP
                <?php

                declare(strict_types=1);

                namespace Example\\{$studly};

                use App\Contracts\Extensions\DonorOSExtension;
                use Filament\Contracts\Plugin;

                final class {$studly}Extension implements DonorOSExtension
                {
                    public function slug(): string
                    {
                        return '{$answers}';
                    }

                    public function name(): string
                    {
                        return '{$studly}';
                    }

                    public function version(): string
                    {
                        return '0.1.0';
                    }

                    public function description(): string
                    {
                        return 'An extension written for a test.';
                    }

                    public function settingsUrl(): ?string
                    {
                        return null;
                    }

                    public function filamentPlugin(): ?Plugin
                    {
                        return null;
                    }
                }

                PHP,
            ...($with['files'] ?? []),
        ];

        $filesystem = new Filesystem;

        foreach ($files as $path => $contents) {
            if ($contents !== null) {
                $filesystem->ensureDirectoryExists(dirname($directory.'/'.$path));
                $filesystem->put($directory.'/'.$path, $contents);
            }
        }

        return $directory;
    }

    /**
     * A new, empty folder for extensions: what `donoros.extensions.path`
     * names in an installation.
     */
    public static function root(): string
    {
        $root = sys_get_temp_dir().'/donoros-extensions-'.bin2hex(random_bytes(6));

        (new Filesystem)->ensureDirectoryExists($root);

        return self::$roots[] = $root;
    }

    /**
     * Remove everything that was written. Call it after each test.
     */
    public static function remove(): void
    {
        foreach (self::$roots as $root) {
            (new Filesystem)->deleteDirectory($root);
        }

        self::$roots = [];
    }

    /**
     * @return array<string, string>
     */
    private static function tickets(): array
    {
        return [
            'composer.json' => <<<'JSON'
                {
                    "name": "example/donoros-tickets",
                    "description": "Event tickets for DonorOS.",
                    "type": "library",
                    "license": "MIT",
                    "version": "0.3.0",
                    "require": {
                        "php": "^8.4"
                    },
                    "autoload": {
                        "psr-4": {
                            "Example\\Tickets\\": "src/"
                        }
                    },
                    "extra": {
                        "laravel": {
                            "providers": [
                                "Example\\Tickets\\TicketsServiceProvider"
                            ]
                        }
                    }
                }

                JSON,
            'src/TicketsExtension.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace Example\Tickets;

                use App\Contracts\Extensions\DonorOSExtension;
                use Filament\Contracts\Plugin;

                final class TicketsExtension implements DonorOSExtension
                {
                    public function slug(): string
                    {
                        return 'tickets';
                    }

                    public function name(): string
                    {
                        return 'Event Tickets';
                    }

                    public function version(): string
                    {
                        return '0.3.0';
                    }

                    public function description(): string
                    {
                        return 'Sells seats at events and thanks the people who came.';
                    }

                    public function settingsUrl(): ?string
                    {
                        return null;
                    }

                    public function filamentPlugin(): ?Plugin
                    {
                        return null;
                    }
                }

                PHP,
            'src/TicketsServiceProvider.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace Example\Tickets;

                use App\Contracts\Extensions\DonorOSExtension;
                use App\Providers\ExtensionServiceProvider;

                final class TicketsServiceProvider extends ExtensionServiceProvider
                {
                    protected function makeExtension(): DonorOSExtension
                    {
                        return new TicketsExtension;
                    }

                    protected function migrations(): string
                    {
                        return __DIR__.'/../database/migrations';
                    }

                    protected function registerExtension(): void
                    {
                        $this->app->instance('tickets.registered', true);
                    }

                    protected function bootExtension(): void
                    {
                        $this->app->instance('tickets.booted', true);
                    }
                }

                PHP,
            'src/Services/SeatService.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace Example\Tickets\Services;

                use App\Actions\Interactions\LogInteractionAction;
                use App\Enums\Ability;
                use App\Events\GiftPosted;
                use App\Exceptions\InvariantViolationException;
                use App\Filament\Concerns\{ReportsInvariantViolations, RequiresAbility as Gate};
                use App\Models\Constituent;
                use App\Services\Giving\GivingSummaryService;
                use App\Services\Money\MoneyService;
                use Illuminate\Support\Facades\DB;

                final class SeatService
                {
                    use ReportsInvariantViolations;

                    public function __construct(
                        private readonly GivingSummaryService $giving,
                        private readonly MoneyService $money,
                    ) {}

                    public function sell(Constituent $buyer, int $amountCents): void
                    {
                        if ($amountCents < 1) {
                            throw new InvariantViolationException('A seat has a price.');
                        }

                        // Reading the core's tables is allowed, and writing to its own.
                        $given = DB::table('gifts')->where('constituent_id', $buyer->id)->count();

                        DB::transaction(function () use ($buyer, $amountCents, $given): void {
                            DB::table('ext_tickets_orders')->insert([
                                'constituent_id' => $buyer->id,
                                'amount_cents' => $amountCents,
                                'currency' => 'USD',
                                'memo' => "Gift {$given} on file, update the seating plan",
                            ]);
                        });
                    }

                    /**
                     * @return list<class-string>
                     */
                    public function builtOn(): array
                    {
                        return [Ability::class, GiftPosted::class, Gate::class, LogInteractionAction::class, \App\Models\Gift::class, 'App\Models\Household'];
                    }
                }

                PHP,
            'database/migrations/2026_01_05_000000_create_ext_tickets_tables.php' => <<<'PHP'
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
                        Schema::create('ext_tickets_orders', function (Blueprint $table) {
                            $table->id();
                            $table->foreignId('constituent_id')->nullable()->constrained('constituents')->nullOnDelete();
                            $table->foreignId('gift_id')->nullable()->constrained()->cascadeOnDelete();
                            $table->integer('amount_cents');
                            $table->char('currency', 3);
                            $table->string('memo')->nullable();
                            $table->timestampsTz();
                        });

                        Schema::create('ext_tickets_seats', function (Blueprint $table) {
                            $table->id();
                            $table->foreignId('order_id')->constrained('ext_tickets_orders');
                            $table->string('label');
                        });

                        DB::statement('create index ext_tickets_orders_recent on ext_tickets_orders (created_at)');
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('ext_tickets_seats');
                        Schema::dropIfExists('ext_tickets_orders');
                    }
                };

                PHP,
            'resources/views/orders.blade.php' => <<<'BLADE'
                <p class="text-ink tabular-nums">{{ app(\App\Services\Money\MoneyService::class)->format($amountCents) }}</p>

                BLADE,
            'tests/GuardrailsTest.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                use App\Models\Constituent;
                use App\Services\Demo\DemoMode;
                use Example\Tickets\Services\SeatService;

                it('writes to no table but its own', function () {
                    $buyer = Constituent::factory()->create();

                    $written = expectWritesOnlyTo('ext_tickets_', fn () => app(SeatService::class)->sell($buyer, 2_500));

                    expect($written)->toBe(['ext_tickets_orders'])
                        ->and(app(DemoMode::class)->isEnabled())->toBeFalse();
                });

                PHP,
        ];
    }
}
