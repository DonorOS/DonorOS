<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Writes a new extension into `extensions/<slug>`: a package that keeps
 * every rule of RFC 002 as it stands, with its tests, for someone to
 * build on. It writes inside that directory and nowhere else.
 */
final class ExtensionScaffold
{
    /**
     * The longest slug written, so that the names of the extension's
     * tables and indexes fit PostgreSQL's 63 characters.
     */
    public const int LONGEST_SLUG = 24;

    /**
     * Each stub, and the file it becomes.
     *
     * @var array<string, string>
     */
    private const array FILES = [
        'composer.json.stub' => 'composer.json',
        'README.md.stub' => 'README.md',
        'AGENTS.md.stub' => 'AGENTS.md',
        'CLAUDE.md.stub' => 'CLAUDE.md',
        'src/Extension.php.stub' => 'src/{{ class }}Extension.php',
        'src/ServiceProvider.php.stub' => 'src/{{ class }}ServiceProvider.php',
        'src/Plugin.php.stub' => 'src/{{ class }}Plugin.php',
        'src/Actions/AddEntryAction.php.stub' => 'src/Actions/AddEntryAction.php',
        'src/Models/Entry.php.stub' => 'src/Models/Entry.php',
        'src/Filament/Pages/Settings.php.stub' => 'src/Filament/Pages/{{ class }}Settings.php',
        'resources/views/settings.blade.php.stub' => 'resources/views/settings.blade.php',
        'database/migrations/create_entries_table.php.stub' => 'database/migrations/{{ date }}_create_ext_{{ slug }}_entries_table.php',
        'tests/GuardrailsTest.php.stub' => 'tests/GuardrailsTest.php',
        'tests/DisabledTest.php.stub' => 'tests/DisabledTest.php',
        'tests/SettingsPageTest.php.stub' => 'tests/SettingsPageTest.php',
    ];

    /**
     * Namespaces that are the application's own.
     *
     * @var list<string>
     */
    private const array TAKEN = ['App', 'Database', 'Tests'];

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly Filesystem $files,
        private readonly ExtensionRegistry $registry,
        private readonly ExtensionCompatibility $compatibility,
    ) {}

    /**
     * Write the extension.
     *
     * @param  string|null  $name  What people call it. Left out, it is the slug in words.
     * @param  string|null  $namespace  The namespace of its classes. Left out, `Extensions\<Slug>`.
     * @return list<string> The files written, from the extension's directory.
     *
     * @throws InvalidArgumentException When it cannot be written as asked, with a reason that is safe to show.
     */
    public function write(string $slug, ?string $name = null, ?string $namespace = null): array
    {
        $name = trim($name ?? Str::headline($slug));
        $namespace = trim($namespace ?? 'Extensions\\'.Str::studly($slug), '\\ ');
        $directory = $this->directory($slug);

        $this->check($slug, $name, $namespace, $directory);

        $tokens = $this->tokens($slug, $name, $namespace);
        $written = [];

        foreach (self::FILES as $stub => $file) {
            $file = strtr($file, $tokens);
            $contents = strtr($this->files->get($this->app->basePath("stubs/extension/{$stub}")), $tokens);

            $this->files->ensureDirectoryExists(dirname("{$directory}/{$file}"));
            $this->files->put("{$directory}/{$file}", str_ends_with($file, '.php') ? $this->withImportsInOrder($contents) : $contents);

            $written[] = $file;
        }

        return $written;
    }

    /**
     * Where an extension of the given slug is kept.
     */
    public function directory(string $slug): string
    {
        return rtrim((string) $this->config->get('donoros.extensions.path'), '/\\').'/'.$slug;
    }

    private function check(string $slug, string $name, string $namespace, string $directory): void
    {
        $refusal = match (true) {
            preg_match(ExtensionRegistry::SLUG, $slug) !== 1 => "[{$slug}] cannot be a slug. A slug is lowercase letters, digits, and underscores, starting with a letter, because it begins the name of each of the extension's tables.",
            strlen($slug) > self::LONGEST_SLUG => "[{$slug}] is too long for a slug. Keep it to ".self::LONGEST_SLUG.' characters, so that the names of its tables fit the database.',
            $this->registry->find($slug) !== null => "An extension with the slug [{$slug}] is already installed.",
            $this->files->exists($directory) => "There is already a directory named [{$slug}] under extensions/.",
            preg_match('/^[\p{L}\p{N}][\p{L}\p{N} &\'.,\-]{0,59}$/u', $name) !== 1 => "[{$name}] cannot be a name. A name is up to 60 letters, digits, and spaces.",
            preg_match('/^[A-Z][A-Za-z0-9]*(?:\\\\[A-Z][A-Za-z0-9]*)*$/', $namespace) !== 1 => "[{$namespace}] cannot be a namespace. Write one such as Acme\\Tickets.",
            in_array(explode('\\', $namespace)[0], self::TAKEN, true) => "[{$namespace}] is in a namespace of DonorOS's own. Choose another, such as Extensions\\".Str::studly($slug).'.',
            ! $this->files->isWritable(dirname($directory)) => 'The extensions/ directory cannot be written to here. Run make:extension in a copy of the code, not in a running container.',
            default => null,
        };

        if ($refusal !== null) {
            throw new InvalidArgumentException($refusal);
        }
    }

    /**
     * What each placeholder in a stub stands for.
     *
     * @return array<string, string>
     */
    private function tokens(string $slug, string $name, string $namespace): array
    {
        $vendor = strtolower(explode('\\', $namespace)[0]);
        $hyphenated = str_replace('_', '-', $slug);
        [$major, $minor] = [...explode('.', $this->compatibility->version()), '0'];

        return [
            '{{ slug }}' => $slug,
            '{{ name }}' => $name,
            '{{ nameLiteral }}' => "'".addcslashes($name, "'\\")."'",
            '{{ nameJson }}' => substr((string) json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
            '{{ namespace }}' => $namespace,
            '{{ namespaceJson }}' => str_replace('\\', '\\\\', $namespace),
            '{{ class }}' => Str::studly($slug),
            '{{ package }}' => $vendor === 'donoros' ? "donoros/extension-{$hyphenated}" : "{$vendor}/donoros-{$hyphenated}",
            '{{ views }}' => "ext_{$slug}",
            '{{ donoros }}' => "{$major}.{$minor}",
            '{{ date }}' => now()->format('Y_m_d_His'),
        ];
    }

    /**
     * Put each run of imports in the order the project's formatter keeps,
     * wherever the extension's namespace falls in it.
     */
    private function withImportsInOrder(string $php): string
    {
        return (string) preg_replace_callback('/(?:^use [^;\n]+;\n)+/m', function (array $imports): string {
            $lines = explode("\n", rtrim($imports[0], "\n"));

            usort($lines, fn (string $first, string $second): int => strcasecmp(
                str_replace('\\', ' ', rtrim($first, ';')),
                str_replace('\\', ' ', rtrim($second, ';')),
            ));

            return implode("\n", $lines)."\n";
        }, $php);
    }
}
