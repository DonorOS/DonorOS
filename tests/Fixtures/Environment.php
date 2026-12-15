<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;

/**
 * Sets environment variables while some work is done, and puts back what
 * was there. A fixture uses it around `createApplication()`, where the
 * configuration is read.
 */
final class Environment
{
    /**
     * @template T
     *
     * @param  array<string, string>  $variables
     * @param  Closure(): T  $work
     * @return T
     */
    public static function during(array $variables, Closure $work): mixed
    {
        $before = [];

        foreach ($variables as $name => $value) {
            $before[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];

            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }

        try {
            return $work();
        } finally {
            foreach ($before as $name => [$env, $server, $process]) {
                if ($env === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $env;
                }

                if ($server === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $server;
                }

                putenv($process === false ? $name : "{$name}={$process}");
            }
        }
    }
}
