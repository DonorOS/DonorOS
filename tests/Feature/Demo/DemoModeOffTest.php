<?php

declare(strict_types=1);

use App\Actions\Users\ChangeUserRoleAction;
use App\Enums\DemoAccount;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\TeamAndAccess;
use App\Livewire\DemoSignIn;
use App\Models\User;
use App\Services\Demo\DemoActivityLog;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\StripePaymentGateway;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Demo\DemoActivityCapture;

/*
 * An installation that is not a demo, which is every installation unless
 * DONOROS_DEMO_MODE is on: nothing of the demo is there.
 */

beforeEach(function () {
    organizationReadyForReceipts();
});

it('offers no account to sign in as on the sign-in page', function () {
    User::factory()->create(['email' => DemoAccount::Admin->email()]);

    $this->get('/login')
        ->assertOk()
        ->assertDontSee('Choose a role to explore')
        ->assertDontSee('public demo')
        ->assertDontSeeHtml('data-demo-sign-in')
        ->assertDontSeeHtml('data-demo-about')
        ->assertSeeInOrder(['Sign in', 'Email address', 'Password'])
        ->assertDontSee('Sign in with an email address')
        ->assertSeeHtml('autofocus');
});

it('signs no one in without a password, even when asked directly', function () {
    User::factory()->create(['email' => DemoAccount::Admin->email()]);

    Livewire::test(DemoSignIn::class)
        ->call('signIn', DemoAccount::Admin->value)
        ->assertNotFound();

    $this->assertGuest();
});

it('shows no demo notice in the workspace or on a public page', function () {
    $this->get('/give')->assertDontSee('Public demo')->assertDontSeeHtml('data-demo-banner');

    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertDontSee('Public demo')
        ->assertDontSeeHtml('data-demo-banner');
});

it('has no demo checkout and no demo gateway', function () {
    $gateways = app(PaymentGatewayManager::class);

    expect(Route::has('demo.checkout.show'))->toBeFalse()
        ->and($gateways->providers())->not->toContain('demo')
        ->and($gateways->default()->provider())->toBe(StripePaymentGateway::PROVIDER);

    $this->get('/demo/checkout/cs_'.str_repeat('a', 40))->assertNotFound();
});

it('sends an invitation and leaves no notice about a demo', function () {
    emailProviderAccepts();

    Livewire::actingAs(User::factory()->create())
        ->test(TeamAndAccess::class)
        ->callAction('invite', data: ['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Development->value])
        ->assertNotified('Invitation sent to grace@example.org')
        ->assertNotNotified('No email was sent');

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
});

it('lets an admin change an account that happens to have a demo account\'s address', function () {
    $admin = User::factory()->create();
    $viewer = User::factory()->viewer()->create(['name' => 'Demo Viewer', 'email' => DemoAccount::Viewer->email()]);

    app(ChangeUserRoleAction::class)->handle($viewer, UserRole::Finance);

    Livewire::actingAs($admin)
        ->test(TeamAndAccess::class)
        ->assertDontSee('Demo account')
        ->callTableAction('deactivate', $viewer)
        ->assertNotified('Demo Viewer can no longer sign in');

    expect($viewer->refresh())
        ->role->toBe(UserRole::Finance)
        ->status()->toBe(UserStatus::Deactivated);
});

it('answers a missing table as the error it is, with nothing about a demo', function () {
    Schema::rename('giving_pages', 'giving_pages_missing');

    $this->get('/give')
        ->assertStatus(500)
        ->assertHeaderMissing('Retry-After');
});

it('schedules no reset', function () {
    $reset = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'donoros:demo-reset'));

    expect($reset)->toBeEmpty();
});

it('keeps no activity log of what visitors do', function () {
    $activity = DemoActivityCapture::start();
    $listeners = collect([Login::class, RequestHandled::class])
        ->flatMap(fn (string $event): array => Event::getRawListeners()[$event] ?? [])
        ->filter(fn (mixed $listener): bool => is_array($listener) && $listener[0] === DemoActivityLog::class);

    $admin = User::factory()->create(['email' => DemoAccount::Admin->email()]);

    $this->get('/login')->assertOk();
    $this->actingAs($admin)->get('/')->assertOk();
    Livewire::test(TeamAndAccess::class)->mountAction('invite');

    expect($listeners)->toBeEmpty()
        ->and($activity->raw())->toBe('');
});
