<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\ImportType;
use App\Events\ConstituentCreated;
use App\Events\ConstituentUpdated;
use App\Events\GiftPosted;
use App\Events\GiftReversed;
use App\Models\ImportRun;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\Data\ImportNotice;
use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionFunction;

/**
 * Finds the extensions that will act on what an import writes.
 *
 * An imported record is written by the action the workspace uses, so it
 * raises the event any such record raises: an import of ten thousand gifts
 * raises ten thousand. An extension that sends each event somewhere would
 * send the whole history. A person is told so before they start.
 *
 * A listener is taken for an extension's when its class is in the
 * namespace of the extension's own class. One registered for a pattern of
 * event names, and not for an event or `DomainEvent`, is not seen.
 */
final class ImportNoticeService
{
    /**
     * The events an import of each kind raises, one for each record it
     * writes: a gift is posted, and a refund reverses one. Funds,
     * campaigns, and notes raise none.
     */
    private const array EVENTS = [
        ImportType::Constituents->value => [ConstituentCreated::class, ConstituentUpdated::class],
        ImportType::Gifts->value => [GiftPosted::class, GiftReversed::class],
    ];

    public function __construct(
        private readonly ExtensionRegistry $extensions,
    ) {}

    /**
     * What to say before a checked run is imported, if an enabled
     * extension will hear of its records.
     */
    public function forRun(ImportRun $run): ?ImportNotice
    {
        $records = $run->importableCount();
        $extensions = $records === 0 ? [] : $this->listening($run->type);

        return $extensions === [] ? null : new ImportNotice($records, $extensions);
    }

    /**
     * What to say before the checked runs of a migration are imported: the
     * records of every run an extension will hear of, and each extension
     * once.
     *
     * @param  iterable<ImportRun>  $runs
     */
    public function forRuns(iterable $runs): ?ImportNotice
    {
        $records = 0;
        $extensions = [];

        foreach ($runs as $run) {
            $notice = $this->forRun($run);

            if ($notice !== null) {
                $records += $notice->records;
                $extensions = [...$extensions, ...$notice->extensions];
            }
        }

        $extensions = array_values(array_unique($extensions));
        sort($extensions);

        return $extensions === [] ? null : new ImportNotice($records, $extensions);
    }

    /**
     * The enabled extensions that listen for what an import of this kind
     * raises, by name.
     *
     * @return list<string>
     */
    public function listening(ImportType $type): array
    {
        $listeners = $this->listeners($type);

        if ($listeners === []) {
            return [];
        }

        $owners = $this->extensions->gather(DonorOSExtension::class, fn (DonorOSExtension $extension): array => [
            'name' => $extension->name(),
            'namespace' => (new ReflectionClass($extension))->getNamespaceName().'\\',
        ]);

        $names = [];

        foreach ($owners as $owner) {
            foreach ($listeners as $listener) {
                if (str_starts_with($listener, $owner['namespace'])) {
                    $names[] = $owner['name'];

                    break;
                }
            }
        }

        return $names;
    }

    /**
     * The classes of the listeners registered for the events an import of
     * this kind raises, and for the interfaces those events implement.
     *
     * @return list<string>
     */
    private function listeners(ImportType $type): array
    {
        $registered = Event::getRawListeners();
        $classes = [];

        foreach (self::EVENTS[$type->value] ?? [] as $event) {
            foreach ([$event, ...array_values(class_implements($event))] as $name) {
                $forEvent = $registered[$name] ?? [];

                foreach (is_array($forEvent) ? $forEvent : [$forEvent] as $listener) {
                    $class = $this->classOf($listener);

                    if ($class !== null) {
                        $classes[$class] = true;
                    }
                }
            }
        }

        return array_keys($classes);
    }

    /**
     * The class a listener belongs to: the one it names, or the one a
     * closure was written in.
     */
    private function classOf(mixed $listener): ?string
    {
        return match (true) {
            is_string($listener) => Str::before($listener, '@'),
            is_array($listener) && is_string($listener[0] ?? null) => $listener[0],
            is_array($listener) && is_object($listener[0] ?? null) => $listener[0]::class,
            $listener instanceof Closure => (new ReflectionFunction($listener))->getClosureScopeClass()?->getName(),
            default => null,
        };
    }
}
