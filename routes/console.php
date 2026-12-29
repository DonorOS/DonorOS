<?php

declare(strict_types=1);

use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\Schedule;

/*
 * Housekeeping, run by `php artisan schedule:work`. Each task removes what
 * has expired and is of no further use. Times are in UTC. An extension
 * adds its own tasks from its provider.
 */

// Password reset links that were never used.
Schedule::command('auth:clear-resets')->dailyAt('03:00');

// Jobs that failed more than thirty days ago. A failed job can hold a
// message addressed to a donor.
Schedule::command('queue:prune-failed', ['--hours=720'])->dailyAt('03:10');

// Expired entries in the database cache.
Schedule::command('donoros:prune-cache')->dailyAt('03:20');

// AI clients that registered themselves and went unused, and AI connection
// tokens that expired or were revoked.
Schedule::command('donoros:mcp-prune-clients')->dailyAt('03:30');

// AI activity older than a year.
Schedule::command('donoros:mcp-prune-activity')->dailyAt('03:40');

// What a finished import read, ninety days after it finished. Each row
// keeps its outcome and the record it became.
Schedule::command('donoros:prune-import-rows')->dailyAt('03:50');

// Conversations with the assistant that nobody has returned to for a day.
Schedule::command('donoros:assistant-prune')->hourlyAt(40);

// A public demo puts its sample data back. Scheduled only in demo mode,
// and the command itself refuses to run outside it.
if (app(DemoMode::class)->isEnabled()) {
    Schedule::command('donoros:demo-reset', ['--force'])->cron('0 */'.DemoMode::RESET_EVERY_HOURS.' * * *');
}
