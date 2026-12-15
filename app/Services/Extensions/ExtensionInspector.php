<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Enums\ExtensionRule;
use App\Services\Extensions\Data\ExtensionManifest;
use App\Services\Extensions\Data\InspectionFinding;
use FilesystemIterator;
use PhpToken;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Reads an extension's files and reports each rule of RFC 002 they can be
 * seen to break.
 *
 * It reads source and runs none of it, so it cannot see a name that is
 * built while the application runs. What an extension does when it runs is
 * held to the same rules by its own tests, and on PostgreSQL by the
 * ledger's triggers.
 */
final class ExtensionInspector
{
    /**
     * Schema methods that create or change the table they name.
     */
    private const array SCHEMA_CHANGES = ['create', 'table', 'drop', 'dropifexists', 'dropcolumns', 'rename'];

    /**
     * Query builder methods that write.
     */
    private const array WRITES = [
        'insert', 'insertorignore', 'insertgetid', 'insertusing', 'insertorignoreusing',
        'update', 'updateorinsert', 'updatefrom', 'upsert',
        'delete', 'truncate',
        'increment', 'decrement', 'incrementeach', 'decrementeach',
    ];

    /**
     * SQL that creates or changes a table. Each captures the table's name.
     */
    private const array SQL_CHANGES = [
        '/\balter\s+table\s+(?:if\s+exists\s+)?(?:only\s+)?["`]?(\w+)/i',
        '/\bcreate\s+(?:temporary\s+|temp\s+|unlogged\s+)?table\s+(?:if\s+not\s+exists\s+)?["`]?(\w+)/i',
        '/\bdrop\s+table\s+(?:if\s+exists\s+)?["`]?(\w+)/i',
        '/\bcreate\s+(?:unique\s+)?index\s+(?:concurrently\s+)?(?:if\s+not\s+exists\s+)?["`]?\w+["`]?\s+on\s+(?:only\s+)?["`]?(\w+)/i',
        '/\bcreate\s+(?:or\s+replace\s+)?(?:constraint\s+)?trigger\b.*?\bon\s+["`]?(\w+)/is',
        '/\binsert\s+into\s+["`]?(\w+)/i',
        '/\bupdate\s+["`]?(\w+)["`]?\s+set\b/i',
        '/\bdelete\s+from\s+["`]?(\w+)/i',
        '/\btruncate\s+(?:table\s+)?["`]?(\w+)/i',
    ];

    /**
     * Stands in a statement for a part that is not written as text.
     */
    private const string UNNAMED = '__unnamed__';

    /**
     * Everything the files of one extension break.
     *
     * @param  string  $directory  The extension's own directory, named for its slug.
     * @param  bool  $withTests  Whether its tests are expected to be there. An image built for production carries none.
     * @return list<InspectionFinding>
     */
    public function inspect(string $directory, bool $withTests = true): array
    {
        $directory = rtrim($directory, '/\\');
        $slug = basename($directory);
        $prefix = "ext_{$slug}_";
        $files = $this->files($directory);

        $findings = $this->manifest($directory, $slug);

        foreach ($files as $path => $file) {
            $source = (string) file_get_contents($file);
            $isTest = str_starts_with($path, 'tests/');

            if (str_ends_with($path, '.blade.php')) {
                $findings = [...$findings, ...($isTest ? [] : $this->seamsInTemplate($path, $source))];

                continue;
            }

            $tokens = array_values(array_filter(
                PhpToken::tokenize($source),
                fn (PhpToken $token): bool => ! $token->isIgnorable(),
            ));

            $findings = [...$findings, ...$this->strictTypes($path, $tokens)];

            if ($isTest) {
                continue;
            }

            $findings = [...$findings, ...$this->seams($path, $tokens), ...$this->coreWrites($path, $tokens, $prefix)];

            if (str_contains('/'.$path, '/migrations/')) {
                $findings = [
                    ...$findings,
                    ...$this->schemaChanges($path, $tokens, $prefix),
                    ...$this->foreignKeys($path, $tokens, $prefix),
                    ...$this->sqlChanges($path, $tokens, $prefix),
                ];
            }
        }

        return $withTests ? [...$findings, ...$this->tests($files, $prefix)] : $findings;
    }

    /**
     * The extension's PHP files, by their path from its directory.
     *
     * @return array<string, string>
     */
    private function files(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $entries = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $entry): bool => ! $entry->isDir()
                || ! (in_array($entry->getFilename(), ['vendor', 'node_modules'], true) || str_starts_with($entry->getFilename(), '.')),
        ));

        $files = [];

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($entry->getPathname(), strlen($directory) + 1))] = $entry->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * @return list<InspectionFinding>
     */
    private function manifest(string $directory, string $slug): array
    {
        $findings = [];

        if (preg_match(ExtensionRegistry::SLUG, $slug) !== 1) {
            $findings[] = new InspectionFinding(
                ExtensionRule::Manifest,
                '.',
                null,
                "The directory is named for the extension's slug: lowercase letters, digits, and underscores, starting with a letter. [{$slug}] is not one.",
            );
        }

        try {
            $manifest = ExtensionManifest::read($directory);
        } catch (UnexpectedValueException $exception) {
            return [...$findings, new InspectionFinding(ExtensionRule::Manifest, 'composer.json', null, $exception->getMessage())];
        }

        if ($manifest->namespaces === []) {
            // Without a namespace no provider can be found, which says nothing more.
            return [...$findings, new InspectionFinding(ExtensionRule::Manifest, 'composer.json', null, 'composer.json maps no namespace under autoload.psr-4.')];
        }

        foreach ($manifest->namespaces as $namespace => $folders) {
            foreach ($folders as $folder) {
                if (! is_dir($folder)) {
                    $missing = substr($folder, strlen($directory) + 1);
                    $findings[] = new InspectionFinding(ExtensionRule::Manifest, 'composer.json', null, "composer.json maps [{$namespace}] to [{$missing}], which is not there.");
                }
            }
        }

        if ($manifest->providers === []) {
            $findings[] = new InspectionFinding(
                ExtensionRule::Manifest,
                'composer.json',
                null,
                'composer.json names no service provider under extra.laravel.providers, so the extension is never loaded.',
            );
        }

        if ($manifest->requires !== null && preg_match('/^\^?\d+(?:\.\d+){0,2}$/', $manifest->requires) !== 1) {
            $findings[] = new InspectionFinding(
                ExtensionRule::Manifest,
                'composer.json',
                null,
                "extra.donoros.requires is [{$manifest->requires}], which is not a version such as 1.2.",
            );
        }

        foreach ($manifest->providers as $provider) {
            if ($manifest->fileOf($provider) === null) {
                $findings[] = new InspectionFinding(
                    ExtensionRule::Manifest,
                    'composer.json',
                    null,
                    "The provider [{$provider}] is in no file under the namespaces composer.json maps.",
                );
            }
        }

        return $findings;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return list<InspectionFinding>
     */
    private function strictTypes(string $path, array $tokens): array
    {
        $opening = implode('', array_map(fn (PhpToken $token): string => $token->text, array_slice($tokens, 0, 6)));

        if (strtolower($opening) === 'declare(strict_types=1)') {
            return [];
        }

        return [new InspectionFinding(ExtensionRule::StrictTypes, $path, 1, 'The file does not begin with declare(strict_types=1).')];
    }

    /**
     * Every class of the core the file names, held against the public
     * seams: in an import, by its full name, or as text.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<InspectionFinding>
     */
    private function seams(string $path, array $tokens): array
    {
        $used = [];
        $namespaced = false;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $next = $tokens[$i + 1] ?? null;

            if ($token->is(T_NAMESPACE) && $next?->is([T_STRING, T_NAME_QUALIFIED]) === true) {
                $namespaced = true;

                continue;
            }

            if ($token->is(T_USE) && $next?->text !== '(') {
                [$imported, $i] = $this->imported($tokens, $i);
                $used += $imported;

                continue;
            }

            $name = match (true) {
                $token->is(T_NAME_FULLY_QUALIFIED) => $token->text,
                // A file without a namespace names a class from the root.
                $token->is(T_NAME_QUALIFIED) && ! $namespaced => $token->text,
                $token->is(T_CONSTANT_ENCAPSED_STRING) => $this->classNamedIn($token->text),
                default => null,
            };

            if ($name !== null) {
                $used += [ltrim($name, '\\') => $token->line];
            }
        }

        return $this->outsideSeams($path, $used);
    }

    /**
     * The names one `use` statement brings in, and where the statement ends.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{array<string, int>, int}
     */
    private function imported(array $tokens, int $start): array
    {
        $names = [];
        $group = null;
        $pending = null;
        $aliasing = false;
        $count = count($tokens);

        for ($i = $start + 1; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->text === ';') {
                break;
            }

            if ($token->text === '{') {
                // What came before the brace is the group's namespace, and no import of its own.
                $group = $pending[0] ?? null;
                $pending = null;
            } elseif ($token->text === ',' || $token->text === '}') {
                if ($pending !== null) {
                    $names += [$pending[0] => $pending[1]];
                }

                $pending = null;
                $aliasing = false;
                $group = $token->text === '}' ? null : $group;
            } elseif ($token->is(T_AS)) {
                $aliasing = true;
            } elseif (! $aliasing && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = ltrim($token->text, '\\');
                $pending = [$group === null ? $name : $group.'\\'.$name, $token->line];
            }
        }

        if ($pending !== null) {
            $names += [$pending[0] => $pending[1]];
        }

        return [$names, $i];
    }

    /**
     * The class a piece of text names in full, if it names one of the core's.
     */
    private function classNamedIn(string $literal): ?string
    {
        $text = str_replace('\\\\', '\\', substr($literal, 1, -1));

        return preg_match('/^\\\\?App(?:\\\\[A-Za-z_]\w*)+$/', $text) === 1 ? $text : null;
    }

    /**
     * @return list<InspectionFinding>
     */
    private function seamsInTemplate(string $path, string $source): array
    {
        preg_match_all('/(?<![\w\\\\])\\\\?(App(?:\\\\[A-Za-z_]\w*)+)/', $source, $matches, PREG_OFFSET_CAPTURE);

        $used = [];

        foreach ($matches[1] as [$name, $offset]) {
            $used += [$name => substr_count($source, "\n", 0, $offset) + 1];
        }

        return $this->outsideSeams($path, $used);
    }

    /**
     * @param  array<string, int>  $used  Each name with the line that first has it.
     * @return list<InspectionFinding>
     */
    private function outsideSeams(string $path, array $used): array
    {
        $findings = [];

        foreach ($used as $name => $line) {
            if (str_starts_with($name, 'App\\') && ! PublicSeams::allows($name)) {
                $findings[] = new InspectionFinding(
                    ExtensionRule::Seam,
                    $path,
                    $line,
                    "[{$name}] is not a public seam. An extension builds on the seams RFC 002 lists, and on nothing else in the core.",
                );
            }
        }

        return $findings;
    }

    /**
     * A statement that names a table of the core and then writes to it.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<InspectionFinding>
     */
    private function coreWrites(string $path, array $tokens, string $prefix): array
    {
        $findings = [];

        foreach ($this->statements($tokens) as $statement) {
            $table = null;

            foreach ($statement as $i => $token) {
                if (! $this->isCall($statement, $i, [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                    continue;
                }

                $method = strtolower($token->text);

                if ($table === null && $method === 'table' && ($statement[$i - 2] ?? null)?->text !== 'Schema') {
                    $named = $this->literal($statement[$i + 2] ?? null);
                    $table = $named !== null && ! str_starts_with($named, $prefix) ? $named : null;
                } elseif ($table !== null && in_array($method, self::WRITES, true)) {
                    $findings[] = new InspectionFinding(
                        ExtensionRule::CoreWrite,
                        $path,
                        $token->line,
                        "This writes to [{$table}], which is not the extension's table. A core record changes only through the action in App\\Actions that the workspace calls.",
                    );

                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * The tables a migration creates or changes through the schema builder.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<InspectionFinding>
     */
    private function schemaChanges(string $path, array $tokens, string $prefix): array
    {
        $findings = [];

        foreach ($tokens as $i => $token) {
            $method = strtolower($token->text);

            if (! in_array($method, self::SCHEMA_CHANGES, true)
                || ! $this->isCall($tokens, $i, [T_DOUBLE_COLON])
                || ! str_ends_with($tokens[$i - 2]->text ?? '', 'Schema')) {
                continue;
            }

            foreach ($this->arguments($tokens, $i + 1) as $position => $argument) {
                if ($position > 0 && $method !== 'rename') {
                    break;
                }

                $table = count($argument) === 1 ? $this->literal($argument[0]) : null;

                if ($table === null) {
                    $findings[] = new InspectionFinding(
                        ExtensionRule::TablePrefix,
                        $path,
                        $token->line,
                        "The table is not named as text, so its prefix cannot be checked. Name it in full, beginning {$prefix}.",
                    );
                } elseif (! str_starts_with($table, $prefix)) {
                    $findings[] = $this->foreignTable($path, $token->line, $table, $prefix);
                }
            }
        }

        return $findings;
    }

    /**
     * A foreign key to a table that is not the extension's must let the
     * row it points to be removed.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<InspectionFinding>
     */
    private function foreignKeys(string $path, array $tokens, string $prefix): array
    {
        $findings = [];

        foreach ($this->statements($tokens) as $statement) {
            $references = [];
            $releases = false;

            foreach ($statement as $i => $token) {
                if (! $this->isCall($statement, $i, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                    continue;
                }

                $argument = $this->literal($statement[$i + 2] ?? null);

                match (strtolower($token->text)) {
                    'constrained', 'on' => $references[] = [$argument, $token->line],
                    'cascadeondelete', 'nullondelete' => $releases = true,
                    'ondelete' => $releases = $releases || in_array(strtolower((string) $argument), ['cascade', 'set null'], true),
                    default => null,
                };
            }

            foreach ($references as [$table, $line]) {
                if ($releases || ($table !== null && str_starts_with($table, $prefix))) {
                    continue;
                }

                $findings[] = new InspectionFinding(
                    ExtensionRule::ForeignKey,
                    $path,
                    $line,
                    $table === null
                        ? "A foreign key to a table outside {$prefix}* uses cascadeOnDelete() or nullOnDelete(), so that it never stops the core from removing a row. Name the table in constrained() when it is the extension's own."
                        : "A foreign key to [{$table}] uses cascadeOnDelete() or nullOnDelete(), so that it never stops the core from removing a row.",
                );
            }
        }

        return $findings;
    }

    /**
     * The tables a migration creates or changes in SQL of its own.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<InspectionFinding>
     */
    private function sqlChanges(string $path, array $tokens, string $prefix): array
    {
        $findings = [];

        foreach ($this->statements($tokens) as $statement) {
            $sql = '';
            $line = 0;

            foreach ($statement as $token) {
                $text = match (true) {
                    $token->is(T_CONSTANT_ENCAPSED_STRING) => substr($token->text, 1, -1),
                    $token->is(T_ENCAPSED_AND_WHITESPACE) => $token->text,
                    // A variable inside or between pieces of text.
                    $token->is(T_VARIABLE) && $sql !== '' => self::UNNAMED,
                    default => null,
                };

                if ($text !== null) {
                    $line = $sql === '' ? $token->line : $line;
                    $sql .= $text;
                }
            }

            foreach (self::SQL_CHANGES as $pattern) {
                preg_match_all($pattern, $sql, $matches);

                foreach (array_unique($matches[1]) as $table) {
                    $table = strtolower($table);

                    if (str_starts_with($table, $prefix)) {
                        continue;
                    }

                    $findings[] = str_contains($table, self::UNNAMED)
                        ? new InspectionFinding(
                            ExtensionRule::TablePrefix,
                            $path,
                            $line,
                            "The table is not named as text, so its prefix cannot be checked. Name it in full, beginning {$prefix}.",
                        )
                        : $this->foreignTable($path, $line, $table, $prefix);
                }
            }
        }

        return $findings;
    }

    /**
     * @param  array<string, string>  $files
     * @return list<InspectionFinding>
     */
    private function tests(array $files, string $prefix): array
    {
        $tests = array_filter(
            $files,
            fn (string $path): bool => str_starts_with($path, 'tests/') && str_ends_with($path, 'Test.php'),
            ARRAY_FILTER_USE_KEY,
        );

        if ($tests === []) {
            return [new InspectionFinding(ExtensionRule::Tests, 'tests', null, 'The extension has no tests.')];
        }

        foreach ($tests as $file) {
            if (str_contains((string) file_get_contents($file), 'expectWritesOnlyTo(')) {
                return [];
            }
        }

        return [new InspectionFinding(
            ExtensionRule::Tests,
            'tests',
            null,
            "No test records what the extension writes. Keep one that calls expectWritesOnlyTo('{$prefix}', ...).",
        )];
    }

    private function foreignTable(string $path, int $line, string $table, string $prefix): InspectionFinding
    {
        return new InspectionFinding(
            ExtensionRule::TablePrefix,
            $path,
            $line,
            "[{$table}] is not the extension's table. Every table it creates or changes is named {$prefix}*, and it alters none of the core's.",
        );
    }

    /**
     * The tokens of each statement, split where a semicolon ends one.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<list<PhpToken>>
     */
    private function statements(array $tokens): array
    {
        $statements = [];
        $statement = [];

        foreach ($tokens as $token) {
            if ($token->text !== ';') {
                $statement[] = $token;

                continue;
            }

            if ($statement !== []) {
                $statements[] = $statement;
            }

            $statement = [];
        }

        return $statement === [] ? $statements : [...$statements, $statement];
    }

    /**
     * The arguments of a call, given where its opening parenthesis is. An
     * argument that holds a call or an array of its own is kept whole.
     *
     * @param  list<PhpToken>  $tokens
     * @return list<list<PhpToken>>
     */
    private function arguments(array $tokens, int $opening): array
    {
        $arguments = [];
        $argument = [];
        $depth = 0;
        $count = count($tokens);

        for ($i = $opening; $i < $count; $i++) {
            $text = $tokens[$i]->text;

            if (in_array($text, ['(', '[', '{'], true) && $depth++ === 0) {
                continue;
            }

            if (in_array($text, [')', ']', '}'], true) && --$depth === 0) {
                break;
            }

            if ($text === ',' && $depth === 1) {
                $arguments[] = $argument;
                $argument = [];

                continue;
            }

            $argument[] = $tokens[$i];
        }

        return $argument === [] ? $arguments : [...$arguments, $argument];
    }

    /**
     * Whether the token is a method's name where the method is called.
     *
     * @param  list<PhpToken>  $tokens
     * @param  list<int>  $operators  How the method is reached: statically, or on an object.
     */
    private function isCall(array $tokens, int $index, array $operators): bool
    {
        return ($tokens[$index + 1] ?? null)?->text === '('
            && ($tokens[$index - 1] ?? null)?->is($operators) === true;
    }

    /**
     * What a piece of quoted text says, when the token is one.
     */
    private function literal(?PhpToken $token): ?string
    {
        return $token?->is(T_CONSTANT_ENCAPSED_STRING) === true ? substr($token->text, 1, -1) : null;
    }
}
