<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Exceptions\ExtensionFailedException;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Str;
use Throwable;

/**
 * What has kept an extension from running since the application started:
 * one that threw, one built for another DonorOS, and one that could not be
 * loaded at all. Settings → Extensions shows each with its reason.
 *
 * An extension that threw or is incompatible is set aside: the registry no
 * longer counts it as enabled, so nothing more is asked of it, and the
 * core carries on (RFC 002, section 1).
 *
 * One that throws while it draws a widget or a section is reported here
 * too, and is not set aside: what failed is one part of one page.
 */
#[Singleton]
final class ExtensionProblems
{
    /**
     * @var array<string, string>
     */
    private array $failures = [];

    /**
     * @var array<string, string>
     */
    private array $incompatible = [];

    /**
     * @var array<string, string>
     */
    private array $unloadable = [];

    /**
     * Do an extension's work. If it throws, the exception is reported, the
     * extension is set aside, and the fallback is returned.
     *
     * @template TResult
     * @template TFallback
     *
     * @param  Closure(): TResult  $work
     * @param  TFallback  $otherwise
     * @return TResult|TFallback
     */
    public function attempt(string $slug, Closure $work, mixed $otherwise = null): mixed
    {
        try {
            return $work();
        } catch (Throwable $exception) {
            $this->failed($slug, $exception);

            return $otherwise;
        }
    }

    /**
     * An extension threw. Only its first failure is kept and reported.
     */
    public function failed(string $slug, Throwable $exception): void
    {
        if (isset($this->failures[$slug])) {
            return;
        }

        $this->failures[$slug] = $this->reason($exception);

        $this->report(new ExtensionFailedException($slug, $exception));
    }

    /**
     * An extension threw while it drew a part of a page. The failure is
     * reported, and the extension stays enabled: one part of one page
     * failed, which may be down to a single record.
     */
    public function couldNotDraw(string $slug, Throwable $exception): void
    {
        $this->report(ExtensionFailedException::whileDrawing($slug, $exception));
    }

    /**
     * An extension was built for a DonorOS this is not.
     */
    public function incompatible(string $slug, string $reason): void
    {
        $this->incompatible[$slug] = $reason;
    }

    /**
     * Something installed as an extension could not be loaded.
     *
     * @param  string  $name  Its directory, or its provider where it has no directory of its own.
     */
    public function unloadable(string $name, Throwable|string $reason): void
    {
        $this->unloadable[$name] = $reason instanceof Throwable ? $this->reason($reason) : $reason;

        if ($reason instanceof Throwable) {
            $this->report(new ExtensionFailedException($name, $reason));
        }
    }

    /**
     * Whether nothing more is asked of the extension.
     */
    public function hasSetAside(string $slug): bool
    {
        return isset($this->failures[$slug]) || isset($this->incompatible[$slug]);
    }

    /**
     * Why each extension that threw was set aside, by slug.
     *
     * @return array<string, string>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * Why each extension built for another DonorOS is not run, by slug.
     *
     * @return array<string, string>
     */
    public function incompatibilities(): array
    {
        return $this->incompatible;
    }

    /**
     * Why each thing that could not be loaded was left out, by name.
     *
     * @return array<string, string>
     */
    public function unloaded(): array
    {
        return $this->unloadable;
    }

    /**
     * Report what an extension threw, once the application has started.
     * Most fail while providers are registered, before the cache can be
     * reached, and a report made then could not be held to once a minute.
     */
    private function report(ExtensionFailedException $failure): void
    {
        $application = app();

        if ($application->isBooted()) {
            report($failure);

            return;
        }

        $application->booted(static function () use ($failure): void {
            report($failure);
        });
    }

    /**
     * What went wrong, short enough to show an admin. The whole exception
     * is in the log.
     */
    public function reason(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        return class_basename($exception).($message === '' ? '' : ': '.Str::limit($message, 240));
    }
}
