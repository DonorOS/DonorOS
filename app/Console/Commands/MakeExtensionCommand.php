<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Extensions\ExtensionScaffold;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Starts a new extension in `extensions/<slug>`: a package that keeps
 * every rule as it stands, with its tests. No file outside that directory
 * is written or changed.
 */
#[Signature('make:extension
    {slug : Lowercase letters, digits, and underscores. It names the directory and begins the name of each table}
    {--name= : What people call the extension. Left out, the slug in words}
    {--namespace= : The namespace of its classes, such as Acme\Tickets. Left out, one under Extensions}')]
#[Description('Start a new extension in extensions/<slug>')]
final class MakeExtensionCommand extends Command
{
    public function handle(ExtensionScaffold $scaffold): int
    {
        $slug = (string) $this->argument('slug');
        $name = $this->option('name');
        $namespace = $this->option('namespace');

        try {
            $written = $scaffold->write($slug, is_string($name) ? $name : null, is_string($namespace) ? $namespace : null);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("The extension is in extensions/{$slug}.");

        foreach ($written as $file) {
            $this->components->twoColumnDetail($file);
        }

        $this->newLine();
        $this->components->bulletList([
            "Turn it on by adding <comment>{$slug}</comment> to DONOROS_ENABLED_EXTENSIONS in .env",
            'Create its table with <comment>php artisan migrate</comment>, then open Extensions under Settings',
            "Check it with <comment>php artisan donoros:extension:check {$slug}</comment>",
            "Test it with <comment>vendor/bin/pest extensions/{$slug}/tests</comment>",
            "Its rules are in extensions/{$slug}/AGENTS.md",
        ]);

        return self::SUCCESS;
    }
}
