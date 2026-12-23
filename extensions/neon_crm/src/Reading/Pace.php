<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use Carbon\CarbonImmutable;

/**
 * How fast Neon CRM is read: how much is asked for at once, and how long
 * one page of a migration may take. Most of its records are read one
 * request at a time, so a page is handed over after so many seconds with
 * what has been read, and the next carries on from there.
 */
final readonly class Pace
{
    /**
     * @param  int<1, max>  $atOnce  How many requests are made to one endpoint at once.
     * @param  int<1, max>  $pageSize  How many records a list is asked for at a time.
     * @param  int  $seconds  How long a page is read for.
     */
    public function __construct(
        public int $atOnce = 3,
        public int $pageSize = 200,
        public int $seconds = 12,
    ) {}

    /**
     * When a page that begins now is handed over.
     */
    public function deadline(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds($this->seconds);
    }

    public static function isOver(CarbonImmutable $deadline): bool
    {
        return CarbonImmutable::now()->greaterThanOrEqualTo($deadline);
    }
}
