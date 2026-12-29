<?php

declare(strict_types=1);

use App\Actions\Setup\CompleteSetupAction;
use App\Actions\Setup\Data\SetupData;
use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use App\Filament\Pages\Home;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Setup\SetupCode;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
 * First-run setup at /setup: open while nobody has an account, done in one
 * step that writes everything or nothing, and closed for good afterwards.
 */

/**
 * What a new organization types into setup.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function setupForm(array $changes = []): array
{
    return [
        'setup_code' => app(SetupCode::class)->current(),
        'name' => 'Ada Lovelace',
        'email' => 'Ada@Riverbend.example',
        'password' => 'correct horse battery',
        'password_confirmation' => 'correct horse battery',
        'organization_name' => 'Riverbend Community Fund',
        'legal_name' => 'Riverbend Community Fund, Inc.',
        'ein' => '12-3456789',
        'address_line1' => '200 Mill Street',
        'address_line2' => 'Suite 4',
        'city' => 'Springfield',
        'region' => 'OR',
        'postal_code' => '97477',
        'fiscal_year_start_month' => '7',
        'tax_status' => '{legal_name} is a 501(c)(3) public charity. EIN {ein}.',
        'fund_name' => 'General Operating Fund',
        'annual_goal' => '250,000',
        ...$changes,
    ];
}

/**
 * Assert that setup left nothing behind.
 */
function expectNothingSetUp(): void
{
    expect(User::query()->count())->toBe(0)
        ->and(Fund::query()->count())->toBe(0)
        ->and(OrganizationSetting::query()->count())->toBe(0);
}

beforeEach(fn () => $this->travelTo('2026-12-12 10:00:00'));

describe('a new installation', function () {
    it('opens on setup, not on a sign-in page nobody can use', function (string $path) {
        $this->get($path)->assertRedirect('/setup');
    })->with([
        'the workspace' => ['/'],
        'the sign-in page' => ['/login'],
        'a page inside the workspace' => ['/settings'],
    ]);

    it('is light on every device, as every page outside the workspace is', function () {
        $this->get('/setup')
            ->assertOk()
            ->assertSee('brand/donoros-logo.svg', false)
            ->assertDontSee('brand/donoros-logo-dark-bg.svg', false)
            ->assertDontSee('prefers-color-scheme', false);

        expect(file_get_contents(resource_path('css/public.css')))
            ->toContain('color-scheme: only light')
            ->not->toContain('prefers-color-scheme');
    });

    it('shows the three steps with their defaults', function () {
        $this->get('/setup')
            ->assertOk()
            ->assertSeeInOrder(['Welcome to DonorOS', 'Create your admin account', 'Your organization', 'Starting defaults', 'Finish setup'])
            ->assertSee('value="General Operating Fund"', false)
            ->assertSee('{legal_name} is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN {ein}.')
            ->assertSee('<option value="1" selected>January</option>', false)
            ->assertSee('brand/donoros-logo.svg', false)
            ->assertDontSee('fi-sidebar', false);
    });

    it('answers the public pages and the gateway\'s webhook itself, without sending them to setup', function () {
        $this->get('/give')->assertNotFound();
        expect($this->postJson('/webhooks/stripe')->isRedirect())->toBeFalse();
    });
});

describe('finishing setup', function () {
    it('creates the admin, the organization, and the default fund, and signs the admin in', function () {
        $this->post('/setup', setupForm())->assertRedirect('/');

        $admin = User::query()->sole();
        $fund = Fund::query()->sole();
        $settings = OrganizationSetting::query()->sole();

        $this->assertAuthenticatedAs($admin);

        expect($admin->only(['name', 'email', 'role']))->toBe(['name' => 'Ada Lovelace', 'email' => 'ada@riverbend.example', 'role' => UserRole::Admin])
            ->and($admin->isActive())->toBeTrue()
            ->and(Hash::check('correct horse battery', $admin->password))->toBeTrue()
            ->and($fund->only(['name', 'is_public']))->toBe(['name' => 'General Operating Fund', 'is_public' => true])
            ->and($fund->isArchived())->toBeFalse()
            ->and($settings->only([
                'name', 'legal_name', 'ein', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
                'fiscal_year_start_month', 'receipt_tax_status', 'annual_goal_cents', 'default_fund_id', 'currency',
            ]))->toBe([
                'name' => 'Riverbend Community Fund',
                'legal_name' => 'Riverbend Community Fund, Inc.',
                'ein' => '123456789',
                'address_line1' => '200 Mill Street',
                'address_line2' => 'Suite 4',
                'city' => 'Springfield',
                'region' => 'OR',
                'postal_code' => '97477',
                'country' => 'US',
                'fiscal_year_start_month' => 7,
                'receipt_tax_status' => '{legal_name} is a 501(c)(3) public charity. EIN {ein}.',
                'annual_goal_cents' => 25_000_000,
                'default_fund_id' => $fund->id,
                'currency' => 'USD',
            ])
            ->and($settings->setup_completed_at?->toDateTimeString())->toBe('2026-12-12 10:00:00')
            ->and($settings->getting_started_dismissed_at)->toBeNull()
            ->and($settings->isReadyForReceipts())->toBeTrue();

        $this->get('/')->assertOk()->assertSeeInOrder(['Getting started', 'Import existing donors', 'Record your first check batch', 'Set up a public giving page', 'Connect Stripe']);
    });

    it('asks only for an account, the organization\'s name, and a fund', function () {
        $this->post('/setup', [
            'setup_code' => app(SetupCode::class)->current(),
            'name' => 'Ada Lovelace',
            'email' => 'ada@riverbend.example',
            'password' => 'correct horse battery',
            'password_confirmation' => 'correct horse battery',
            'organization_name' => 'Riverbend Community Fund',
            'fiscal_year_start_month' => '1',
            'fund_name' => 'General Fund',
        ])->assertRedirect('/');

        $settings = OrganizationSetting::query()->sole();

        expect($settings->only(['legal_name', 'ein', 'address_line1', 'annual_goal_cents', 'receipt_tax_status']))->toBe([
            'legal_name' => null,
            'ein' => null,
            'address_line1' => null,
            'annual_goal_cents' => null,
            'receipt_tax_status' => OrganizationSetting::STANDARD_TAX_STATUS,
        ])
            ->and($settings->isReadyForReceipts())->toBeFalse()
            ->and($settings->defaultFund?->name)->toBe('General Fund');
    });

    it('says what is missing or wrong, and sets nothing up', function (array $changes, string $field, string $message) {
        $this->from('/setup')->post('/setup', setupForm($changes))
            ->assertRedirect('/setup')
            ->assertSessionHasErrors([$field => $message]);

        $this->assertGuest();
        expectNothingSetUp();
    })->with([
        'no setup code' => [['setup_code' => ''], 'setup_code', 'Enter the setup code.'],
        'a setup code that is not this installation\'s' => [['setup_code' => 'ABCD-EFGH-JKMN'], 'setup_code', 'That is not this installation\'s setup code. Run php artisan donoros:setup-code on the server to see it.'],
        'no name' => [['name' => ''], 'name', 'Enter your name.'],
        'no email' => [['email' => ''], 'email', 'Enter your email address.'],
        'an email that is not one' => [['email' => 'ada at riverbend'], 'email', 'Enter a valid email address.'],
        'no password' => [['password' => '', 'password_confirmation' => ''], 'password', 'Choose a password.'],
        'a password one character short of twelve' => [['password' => 'eleven-char', 'password_confirmation' => 'eleven-char'], 'password', 'The password field must be at least 12 characters.'],
        'passwords that differ' => [['password_confirmation' => 'something else entirely'], 'password', 'The two passwords do not match.'],
        'no organization name' => [['organization_name' => ' '], 'organization_name', 'Enter the name of your organization.'],
        'an EIN that is not one' => [['ein' => '12-34567'], 'ein', 'An EIN has nine digits, such as 12-3456789.'],
        'a month that is not one' => [['fiscal_year_start_month' => '13'], 'fiscal_year_start_month', 'Choose the month your fiscal year starts in.'],
        'no fund name' => [['fund_name' => ''], 'fund_name', 'Name the fund that unrestricted gifts go to.'],
        'a goal that is not an amount' => [['annual_goal' => 'a lot'], 'annual_goal', 'Enter the goal as an amount, such as 250,000.'],
        'a goal of nothing' => [['annual_goal' => '0'], 'annual_goal', 'Enter the goal as an amount, such as 250,000.'],
    ]);

    it('keeps what was typed when something is wrong, except the password', function () {
        $this->from('/setup')->post('/setup', setupForm(['ein' => 'nope']))->assertRedirect('/setup');

        $this->get('/setup')
            ->assertSee('value="Ada Lovelace"', false)
            ->assertSee('value="Riverbend Community Fund"', false)
            ->assertSee('<option value="7" selected>July</option>', false)
            ->assertSee('An EIN has nine digits, such as 12-3456789.')
            ->assertDontSee('correct horse battery');
    });

    it('writes nothing when the last thing it does is refused', function () {
        // The settings row and the fund are written before the tax wording is read.
        $this->from('/setup')->post('/setup', setupForm(['tax_status' => 'We are exempt. See {website}.']))
            ->assertRedirect('/setup')
            ->assertSessionHasErrors(['setup' => 'The tax status wording can fill in {legal_name} and {ein}. It cannot fill in {website}.'])
            ->assertSessionHasInput('name', 'Ada Lovelace')
            ->assertSessionMissing('_old_input.password');

        $this->assertGuest();
        expectNothingSetUp();
    });

    it('uses a fund that is already on file under that name', function () {
        $fund = Fund::factory()->create(['name' => 'General Operating Fund', 'is_public' => false]);

        $this->post('/setup', setupForm(['fund_name' => 'general operating fund']))->assertRedirect('/');

        expect(Fund::query()->count())->toBe(1)
            ->and(OrganizationSetting::query()->sole()->default_fund_id)->toBe($fund->id)
            ->and($fund->refresh()->is_public)->toBeTrue();
    });

    it('refuses a form that carries no token', function () {
        // Outside tests the framework checks the token on every form.
        $this->app['env'] = 'production';

        $this->post('/setup', setupForm())->assertStatus(419);

        expectNothingSetUp();
    });
});

describe('once someone has an account', function () {
    it('sends a visitor to sign in, and answers the form with nothing', function () {
        User::factory()->create();

        $this->get('/setup')->assertRedirect('/login');
        $this->post('/setup', setupForm())->assertNotFound();

        expect(User::query()->count())->toBe(1)
            ->and(Fund::query()->count())->toBe(0)
            ->and(OrganizationSetting::query()->count())->toBe(0);
    });

    it('closes the moment it is finished', function () {
        $this->post('/setup', setupForm())->assertRedirect('/');
        auth()->logout();

        $this->get('/setup')->assertRedirect('/login');
        $this->post('/setup', setupForm(['email' => 'second@riverbend.example']))->assertNotFound();
        $this->get('/login')->assertOk();

        expect(User::query()->pluck('email')->all())->toBe(['ada@riverbend.example']);
    });

    it('stays closed when the only account is deactivated', function () {
        User::factory()->deactivated()->create();

        $this->get('/setup')->assertRedirect('/login');
        $this->post('/setup', setupForm())->assertNotFound();
    });

    it('is refused by the action itself, whoever asks', function () {
        User::factory()->create();

        expect(fn () => app(CompleteSetupAction::class)->handle(new SetupData('Ada Lovelace', 'ada@riverbend.example', 'correct horse battery', 'Riverbend Community Fund')))
            ->toThrow(InvariantViolationException::class, 'DonorOS is already set up. Sign in to continue.')
            ->and(User::query()->count())->toBe(1)
            ->and(Fund::query()->count())->toBe(0)
            ->and(OrganizationSetting::query()->count())->toBe(0);
    });

    it('leaves the demo data alone', function () {
        seedDemoNonprofit();
        $users = User::query()->count();

        $this->get('/setup')->assertRedirect('/login');
        $this->get('/')->assertRedirect('/login');
        $this->post('/setup', setupForm())->assertNotFound();

        expect(User::query()->count())->toBe($users)
            ->and(OrganizationSetting::query()->sole()->setup_completed_at)->toBeNull();

        Livewire::actingAs(User::query()->where('role', UserRole::Admin)->firstOrFail())->test(Home::class)
            ->assertOk()
            ->assertDontSee('Getting started');
    });
});

describe('the setup code', function () {
    it('is asked for on the first step, with the command that shows it', function () {
        $this->get('/setup')
            ->assertOk()
            ->assertSeeInOrder(['Create your admin account', 'Setup code', 'php artisan donoros:setup-code', 'Your name']);
    });

    it('is taken however it is typed', function (Closure $typed) {
        $this->post('/setup', setupForm(['setup_code' => $typed(app(SetupCode::class)->current())]))->assertRedirect('/');

        expect(User::query()->count())->toBe(1);
    })->with([
        'in lower case' => [fn (string $code): string => strtolower($code)],
        'without its dashes' => [fn (string $code): string => str_replace('-', '', $code)],
        'with spaces around it' => [fn (string $code): string => "  {$code} "],
    ]);

    it('belongs to one installation, and is the same each time it is read', function () {
        $code = app(SetupCode::class)->current();

        expect($code)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/')
            ->and(app(SetupCode::class)->current())->toBe($code);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        expect(app(SetupCode::class)->current())->not->toBe($code);
    });

    it('is shown on the server until setup is done, and not after', function () {
        $this->artisan('donoros:setup-code')
            ->expectsOutputToContain('Setup code: '.app(SetupCode::class)->current())
            ->assertSuccessful();

        User::factory()->create();

        $this->artisan('donoros:setup-code')
            ->expectsOutputToContain('DonorOS is already set up')
            ->doesntExpectOutputToContain(app(SetupCode::class)->current())
            ->assertSuccessful();
    });
});
