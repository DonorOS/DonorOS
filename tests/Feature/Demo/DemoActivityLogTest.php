<?php

declare(strict_types=1);

use App\Enums\DemoAccount;
use App\Enums\UserRole;
use App\Filament\Pages\TeamAndAccess;
use App\Livewire\DemoSignIn;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;
use Tests\Fixtures\Demo\DemoActivityCapture;

uses(BootsInDemoMode::class);

/*
 * The activity log a public demo keeps for its operator: one line for each
 * sign-in, page view, and action, naming the visitor by a key and keeping
 * nothing of who they are or what they typed.
 */

/**
 * One of the demo's accounts, as the demo nonprofit's seeder makes it.
 */
function demoVisitorAccount(DemoAccount $account = DemoAccount::Admin): User
{
    return User::factory()->role($account->role())->create(['name' => $account->displayName(), 'email' => $account->email()]);
}

beforeEach(function () {
    organizationReadyForReceipts();

    $this->activity = DemoActivityCapture::start();
});

it('writes each line as JSON that Cloud Logging reads, at INFO', function () {
    $this->actingAs(demoVisitorAccount())->get('/')->assertOk();

    [$line] = $this->activity->lines();

    expect($line)
        ->toHaveKeys(['message', 'context', 'channel', 'severity', 'time'])
        ->and($line['channel'])->toBe('demo_activity')
        ->and($line['severity'])->toBe('INFO');
});

it('counts a view of the sign-in page by a visitor who has not signed in', function () {
    $this->get('/login')->assertOk();

    expect($this->activity->events('demo.sign_in_page'))->toHaveCount(1)
        ->and($this->activity->events('demo.sign_in_page')[0]['context'])->toMatchArray(['route' => 'filament.app.auth.login'])
        ->toHaveKey('visitor');
});

it('records a demo sign-in, with the account and role, tied to the visit that led to it', function () {
    demoVisitorAccount(DemoAccount::Finance);

    $this->get('/login')->assertOk();
    $arrivedWith = session()->getId();

    Livewire::withCookies([config('session.cookie') => $arrivedWith])
        ->test(DemoSignIn::class)
        ->call('signIn', DemoAccount::Finance->value);

    $this->assertAuthenticated();

    [$visit] = $this->activity->events('demo.sign_in_page');
    [$signIn] = $this->activity->events('demo.sign_in');

    expect($signIn['context'])->toMatchArray([
        'account' => 'Finance',
        'role' => UserRole::Finance->value,
        'visitor_before_sign_in' => $visit['context']['visitor'],
    ])
        // Signing in starts a new session, and the key follows it.
        ->and($signIn['context']['visitor'])->not->toBe($visit['context']['visitor'])
        ->and($this->activity->events('demo.action')[0]['context']['components'])->toBe([
            ['component' => 'demo-sign-in', 'methods' => ['signIn']],
        ])
        ->and($this->activity->raw())->not->toContain(DemoAccount::Finance->email())
        ->not->toContain('Demo Finance');
});

it('records a page view by its route, with nothing of the address or browser it came from', function () {
    $this->actingAs(demoVisitorAccount(DemoAccount::Development))
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('User-Agent', 'ExampleBrowser/1.0')
        ->get('/gifts?tableSearch=Hopper')
        ->assertOk();

    [$view] = $this->activity->events('demo.page_view');

    expect($view['context'])->toMatchArray([
        'account' => 'Development',
        'role' => UserRole::Development->value,
        'route' => 'filament.app.resources.gifts.index',
    ])
        ->and($this->activity->raw())
        ->not->toContain('203.0.113.7')
        ->not->toContain('ExampleBrowser')
        ->not->toContain('Hopper')
        ->not->toContain('development@example.org');
});

it('records an action by its component and methods, and nothing that was typed', function () {
    Livewire::actingAs(demoVisitorAccount())
        ->test(TeamAndAccess::class)
        ->callAction('invite', data: ['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Development->value])
        ->assertHasNoFormErrors();

    $actions = $this->activity->events('demo.action');
    $methods = collect($actions)->flatMap(fn (array $line): array => $line['context']['components'][0]['methods']);

    expect($actions)->not->toBeEmpty()
        ->and($actions[0]['context'])->toMatchArray(['account' => 'Admin', 'role' => UserRole::Admin->value, 'status' => 200])
        ->and($actions[0]['context']['components'][0]['component'])->toBe(TeamAndAccess::class)
        ->and($methods)->toContain('callMountedAction')
        ->and($this->activity->raw())
        ->not->toContain('Grace')
        ->not->toContain('grace@example.org');
});

it('names a visitor by the same key throughout a session, and not by the session', function () {
    $user = demoVisitorAccount();

    $this->actingAs($user)->get('/')->assertOk();
    $session = session()->getId();

    $this->withCookie(config('session.cookie'), $session)->get('/gifts')->assertOk();
    $this->withCookie(config('session.cookie'), str_repeat('a', 40))->get('/gifts')->assertOk();

    [$first, $again, $another] = array_column(array_column($this->activity->events('demo.page_view'), 'context'), 'visitor');

    expect($first)->toMatch('/\A[0-9a-f]{16}\z/')
        ->toBe($again)
        ->not->toBe($another)
        ->and($session)->not->toContain($first)
        ->and($this->activity->raw())->not->toContain($session);
});

it('writes nothing for the health check, a public page, or a visitor sent to sign in', function () {
    $this->get('/up')->assertOk();
    $this->get('/give');
    $this->get('/')->assertRedirect();

    expect($this->activity->lines())->toBe([]);
});

it('lets a request finish when its line cannot be written', function () {
    Exceptions::fake();
    config(['logging.channels.demo_activity.handler_with.stream' => '/nonexistent/demo-activity.log']);
    app('log')->forgetChannel('demo_activity');

    $this->actingAs(demoVisitorAccount())->get('/')->assertOk();

    Exceptions::assertReported(UnexpectedValueException::class);
});
