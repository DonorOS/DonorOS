<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;

it('answers the health check without authentication', function () {
    $this->get('/up')->assertOk();
});

it('answers that it is down while the database cannot be reached', function () {
    Exceptions::fake();
    $default = config('database.default');
    config([
        'app.debug' => false,
        'database.connections.unreachable' => ['driver' => 'sqlite', 'database' => '/nowhere/donoros.sqlite'],
        'database.default' => 'unreachable',
    ]);

    try {
        $page = $this->get('/up');
        $json = $this->getJson('/up');
    } finally {
        config(['database.default' => $default]);
    }

    $page->assertStatus(500)->assertSee('Application experiencing problems')->assertDontSee('donoros.sqlite');
    $json->assertStatus(500)->assertExactJson(['status' => 'down']);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The database cannot be reached.'
        && $exception->getPrevious() !== null);
});
