<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Extensions\Data\InspectionFinding;
use App\Services\Extensions\ExtensionInspector;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * Holds an extension's files against the rules of RFC 002: the seams it
 * may build on, the tables it may touch, and the tests it keeps. It reads
 * the files and runs none of them.
 */
#[Signature('donoros:extension:check
    {slug? : The extension to check. Left out, every extension under extensions/ is checked}
    {--json : Print the findings as JSON}')]
#[Description('Check an extension against the rules every extension keeps')]
final class CheckExtensionCommand extends Command
{
    public function handle(ExtensionInspector $inspector, Repository $config): int
    {
        $root = rtrim((string) $config->get('donoros.extensions.path'), '/\\');
        $slug = $this->argument('slug');

        if (is_string($slug) && (preg_match(ExtensionRegistry::SLUG, $slug) !== 1 || ! is_dir("{$root}/{$slug}"))) {
            $this->components->error("No extension has a directory named [{$slug}] under extensions/.");

            return self::FAILURE;
        }

        // An image built for production carries no tests, the application's or an extension's.
        $withTests = is_dir($this->laravel->basePath('tests'));

        $directories = is_string($slug) ? ["{$root}/{$slug}"] : (glob("{$root}/*", GLOB_ONLYDIR) ?: []);
        $checked = [];

        foreach ($directories as $directory) {
            $checked[basename($directory)] = $inspector->inspect($directory, $withTests);
        }

        $count = array_sum(array_map(count(...), $checked));

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'passed' => $count === 0,
                'tests_checked' => $withTests,
                'extensions' => array_map(
                    fn (array $findings): array => array_map(fn (InspectionFinding $finding): array => $finding->toArray(), $findings),
                    $checked,
                ),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $count === 0 ? self::SUCCESS : self::FAILURE;
        }

        if ($checked === []) {
            $this->components->info('No extension has a directory under extensions/.');

            return self::SUCCESS;
        }

        foreach ($checked as $extension => $findings) {
            $this->components->twoColumnDetail($extension, match (count($findings)) {
                0 => '<fg=green>passes</>',
                1 => '<fg=red>1 finding</>',
                default => '<fg=red>'.count($findings).' findings</>',
            });

            foreach ($findings as $finding) {
                $this->line("  <fg=gray>{$finding->location()}</>");
                $this->line("    {$finding->message}");
            }
        }

        if (! $withTests) {
            $this->components->warn('Tests were not checked: this installation carries none.');
        }

        if ($count === 0) {
            $this->components->info(count($checked) === 1 ? 'The extension keeps every rule the check can see.' : 'Every extension keeps every rule the check can see.');

            return self::SUCCESS;
        }

        $this->components->error(sprintf(
            '%d %s in %d %s. Each rule is explained in docs/rfcs/002-extensions.md.',
            $count,
            $count === 1 ? 'finding' : 'findings',
            count(array_filter($checked)),
            count(array_filter($checked)) === 1 ? 'extension' : 'extensions',
        ));

        return self::FAILURE;
    }
}
