<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/*
 * The housekeeping the scheduler runs every day.
 */

/**
 * The scheduled task that runs an Artisan command.
 */
function scheduled(string $command): Event
{
    return collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => str_contains((string) $event->command, $command));
}

it('runs each housekeeping task once a day, a few minutes apart', function (string $command, string $at) {
    expect(scheduled($command)->expression)->toBe($at);
})->with([
    'unused password reset links' => ['auth:clear-resets', '0 3 * * *'],
    'old failed jobs' => ['queue:prune-failed --hours=720', '10 3 * * *'],
    'expired cache entries' => ['donoros:prune-cache', '20 3 * * *'],
    'what old imports read' => ['donoros:prune-import-rows', '50 3 * * *'],
]);

it('lets go of the assistant\'s conversations through the day', function () {
    expect(scheduled('donoros:assistant-prune')->expression)->toBe('40 * * * *');
});

it('clears a password reset link once it has expired', function () {
    $this->travelTo('2026-12-12 10:00:00');
    DB::table('password_reset_tokens')->insert([
        ['email' => 'expired@example.org', 'token' => 'hash', 'created_at' => now()->subHours(2)],
        ['email' => 'current@example.org', 'token' => 'hash', 'created_at' => now()->subMinutes(5)],
    ]);

    $this->artisan('auth:clear-resets')->assertSuccessful();

    expect(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['current@example.org'])
        ->and(config('auth.passwords.'.Password::getDefaultDriver().'.expire'))->toBe(60);
});

it('drops a job that failed more than thirty days ago', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $job = fn (string $uuid, int $daysAgo): array => [
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'It failed.',
        'failed_at' => now()->subDays($daysAgo),
    ];
    DB::table('failed_jobs')->insert([$job('old', 31), $job('recent', 29)]);

    $this->artisan('queue:prune-failed', ['--hours' => 720])->assertSuccessful();

    expect(DB::table('failed_jobs')->pluck('uuid')->all())->toBe(['recent']);
});
