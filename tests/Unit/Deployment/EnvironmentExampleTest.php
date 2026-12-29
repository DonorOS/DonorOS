<?php

declare(strict_types=1);

/*
 * .env.example is what an installation starts from, and docker-compose.yml
 * decides which of its settings reach the containers. These keep the two in
 * step, and the example safe to copy to a server as it is.
 */

/**
 * A file at the root of the project.
 */
function projectFile(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/'.$name);
}

/**
 * The variables .env.example names, whether set or offered in a comment.
 *
 * @return list<string>
 */
function exampleVariables(): array
{
    preg_match_all('/^(?:# )?([A-Z][A-Z0-9_]*)=/m', projectFile('.env.example'), $matches);

    return array_values(array_unique($matches[1]));
}

it('starts an installation in production, with debugging off and work on the database queue', function () {
    expect(projectFile('.env.example'))
        ->toContain("\nAPP_ENV=production\n")
        ->toContain("\nAPP_DEBUG=false\n")
        ->toContain("\nSESSION_DRIVER=database\n")
        ->toContain("\nCACHE_STORE=database\n")
        ->toContain("\nQUEUE_CONNECTION=database\n")
        ->toContain("\nMAIL_MAILER=log\n")
        ->toContain("\nDONOROS_ENABLED_EXTENSIONS=\n");
});

it('holds no secret', function (string $variable) {
    expect(projectFile('.env.example'))->toContain("\n{$variable}=\n");
})->with([
    'APP_KEY',
    'DB_PASSWORD',
    'MAIL_PASSWORD',
    'STRIPE_SECRET',
    'STRIPE_WEBHOOK_SECRET',
    'AUTHORIZE_NET_LOGIN_ID',
    'AUTHORIZE_NET_TRANSACTION_KEY',
    'AUTHORIZE_NET_SIGNATURE_KEY',
    'ANTHROPIC_API_KEY',
    'OPENAI_API_KEY',
]);

it('documents every setting the Compose stack reads', function () {
    preg_match_all('/\$\{([A-Z][A-Z0-9_]*)/', projectFile('docker-compose.yml'), $matches);

    expect(array_diff(array_unique($matches[1]), exampleVariables()))->toBe([]);
});

it('names no setting that the Compose stack would ignore', function () {
    $compose = projectFile('docker-compose.yml');
    preg_match_all('/^\s+([A-Z][A-Z0-9_]*):/m', $compose, $passed);
    preg_match_all('/\$\{([A-Z][A-Z0-9_]*)/', $compose, $read);

    expect(array_diff(exampleVariables(), $passed[1], $read[1]))->toBe([]);
});

it('gives the setup script one line to change for each development setting', function (string $line) {
    expect(projectFile('composer.json'))->toContain("'{$line}'")
        ->and(substr_count(projectFile('.env.example'), $line))->toBe(1);
})->with(['APP_ENV=production', 'APP_DEBUG=false', 'DONOROS_ENABLED_EXTENSIONS=']);
