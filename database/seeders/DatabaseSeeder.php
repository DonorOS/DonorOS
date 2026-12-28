<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds nothing. An installation starts empty and is given its first admin
 * by first-run setup or by `php artisan donoros:admin`, so that no account
 * with a known password is ever created by `db:seed` or `migrate --seed`.
 *
 * Sample records for development come from DemoNonprofitSeeder, named
 * with `--class`.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(): void {}
}
