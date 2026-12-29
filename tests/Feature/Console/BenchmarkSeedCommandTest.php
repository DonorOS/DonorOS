<?php

declare(strict_types=1);

use App\Enums\ConstituentType;
use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\HouseholdRole;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\ConstituentMatchKey;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Constituents\MatchKeyService;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\NumberSequenceService;
use Illuminate\Support\Facades\DB;

/*
 * `donoros:benchmark-seed` writes a synthetic nonprofit without the
 * actions, so these tests hold what it writes to every rule the actions
 * keep. On PostgreSQL the ledger's triggers and constraints check it too.
 */

/**
 * Seed a small nonprofit, as an operator would.
 */
function seedBenchmark(int $constituents = 120, int $gifts = 700): void
{
    test()->artisan('donoros:benchmark-seed', ['--constituents' => $constituents, '--gifts' => $gifts, '--years' => 4, '--seed' => 7])
        ->assertSuccessful();
}

it('seeds the constituents and gifts asked for, with every gift posted', function () {
    seedBenchmark();

    expect(Constituent::query()->count())->toBe(120)
        ->and(Gift::query()->where('entry_type', GiftEntryType::Gift)->count())->toBe(700)
        ->and(Gift::query()->where('status', GiftStatus::Draft)->exists())->toBeFalse()
        ->and(Gift::query()->whereNull('posted_at')->exists())->toBeFalse();
});

it('keeps every rule of the ledger', function () {
    seedBenchmark();

    $unbalanced = Gift::query()
        ->whereRaw('amount_cents <> (select coalesce(sum(amount_cents), 0) from gift_designations where gift_designations.gift_id = gifts.id)')
        ->count();
    $reversals = Gift::query()->where('entry_type', GiftEntryType::Reversal)->with('reverses')->get();

    expect($unbalanced)->toBe(0)
        ->and(Gift::query()->where('entry_type', GiftEntryType::Gift)->where('amount_cents', '<=', 0)->exists())->toBeFalse()
        ->and(Gift::query()->whereColumn('tax_deductible_cents', '>', 'amount_cents')->where('entry_type', GiftEntryType::Gift)->exists())->toBeFalse()
        ->and($reversals)->not->toBeEmpty()
        ->and($reversals->every(fn (Gift $reversal): bool => $reversal->amount_cents < 0
            && $reversal->reverses !== null
            && $reversal->reverses->donor_id === $reversal->donor_id
            && -$reversal->amount_cents <= $reversal->reverses->amount_cents
            && $reversal->gift_date >= $reversal->reverses->gift_date))->toBeTrue();
});

it('puts every person in a household with one primary member, and no organization in one', function () {
    seedBenchmark();

    expect(Constituent::query()->where('type', ConstituentType::Individual)->whereNull('household_id')->exists())->toBeFalse()
        ->and(Constituent::query()->where('type', ConstituentType::Organization)->whereNotNull('household_id')->exists())->toBeFalse()
        ->and(Constituent::query()->where('type', ConstituentType::Organization)->exists())->toBeTrue()
        ->and(Household::query()->withCount(['members as primaries' => fn ($query) => $query->where('household_role', HouseholdRole::Primary)])->get()->pluck('primaries')->unique()->all())->toBe([1]);
});

it('gives each constituent the match keys the application would', function () {
    seedBenchmark();
    $keys = app(MatchKeyService::class);

    $stored = ConstituentMatchKey::query()->get()->groupBy('constituent_id')
        ->map(fn ($rows): array => $rows->map(fn (ConstituentMatchKey $key): string => "{$key->kind->value}|{$key->key}")->sort()->values()->all());

    Constituent::query()->with(['emailAddresses', 'phoneNumbers', 'addresses', 'household.addresses'])->get()->each(function (Constituent $constituent) use ($keys, $stored): void {
        $expected = collect($keys->keysFor($constituent))->map(fn (array $key): string => "{$key['kind']->value}|{$key['key']}")->sort()->values()->all();

        expect($stored->get($constituent->id, []))->toBe($expected);
    });

    expect($keys->isBuilt())->toBeTrue();
});

it('totals what the revenue service totals, to the cent', function () {
    seedBenchmark();

    $sum = (int) Gift::query()->where('status', GiftStatus::Posted)->sum('amount_cents');

    expect(app(RevenueService::class)->total(Period::allTime())->all())->toBe([app(OrganizationSettingsService::class)->currency() => $sum])
        ->and($sum)->toBeGreaterThan(0);
});

it('leaves room for the next gift and the next receipt', function () {
    seedBenchmark();
    $donor = Constituent::query()->where('type', ConstituentType::Individual)->firstOrFail();

    $gift = recordGift($donor, 2_500);

    expect($gift->id)->toBeGreaterThan((int) Gift::query()->whereKeyNot($gift->id)->max('id'))
        ->and(app(NumberSequenceService::class)->next(NumberSequenceService::RECEIPT))->toBe((int) Receipt::query()->max('receipt_number') + 1);
});

it('sets up an organization first when there is none, and uses the staff of one that is', function () {
    seedBenchmark();

    expect(User::query()->count())->toBe(1)
        ->and(User::query()->sole()->email)->toBe('benchmark-admin@example.org')
        ->and(app(OrganizationSettingsService::class)->current()->setup_completed_at)->not->toBeNull();
});

it('writes notes, tasks, receipts, soft credits, and monthly gifts beside the gifts', function () {
    seedBenchmark(400, 3_000);

    foreach (['interactions', 'receipts', 'gift_receipt', 'soft_credits', 'recurring_plans', 'email_addresses', 'phone_numbers', 'addresses'] as $table) {
        expect(DB::table($table)->count())->toBeGreaterThan(0, $table);
    }

    expect(Gift::query()->whereNotNull('recurring_plan_id')->exists())->toBeTrue()
        ->and(DB::table('interactions')->where('type', 'task')->whereNull('completed_at')->exists())->toBeTrue();
});

it('gives people roles at organizations and connections to one another, by the rules the actions keep', function () {
    seedBenchmark(400, 1_000);
    $affiliations = Affiliation::query()->with(['constituent', 'organization'])->get();
    $connections = ConstituentConnection::query()->with(['from', 'to'])->get();

    expect($affiliations)->not->toBeEmpty()
        ->and($affiliations->every(fn (Affiliation $held): bool => $held->constituent->isIndividual() && $held->organization->isOrganization()))->toBeTrue()
        ->and($affiliations->where('is_primary_contact', true)->every(fn (Affiliation $held): bool => $held->isCurrent() && ! $held->constituent->is_deceased))->toBeTrue()
        ->and($affiliations->where('is_primary_contact', true)->countBy('organization_id')->unique()->values()->all())->toBe([1])
        ->and($connections)->not->toBeEmpty()
        ->and($connections->every(fn (ConstituentConnection $held): bool => $held->from->isIndividual() && $held->to->isIndividual() && ! $held->from->is($held->to)))->toBeTrue();
});

it('refuses a database that holds a constituent or a gift, and writes nothing', function (Closure $existing) {
    $existing();
    $before = [Constituent::query()->count(), Gift::query()->count(), Household::query()->count()];

    $this->artisan('donoros:benchmark-seed', ['--constituents' => 50, '--gifts' => 200])
        ->expectsOutputToContain('Benchmark data is seeded only into a database with no constituents and no gifts.')
        ->assertFailed();

    expect([Constituent::query()->count(), Gift::query()->count(), Household::query()->count()])->toBe($before);
})->with([
    'a constituent' => [fn () => Constituent::factory()->create()],
    'a gift' => [fn () => Gift::factory()->create()],
]);

it('refuses to run in production and on a demo', function (Closure $setting, string $message) {
    $setting();

    $this->artisan('donoros:benchmark-seed', ['--constituents' => 50, '--gifts' => 200])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(Constituent::query()->exists())->toBeFalse();
})->with([
    'in production' => [fn () => app()->instance('env', 'production'), 'does not run in production'],
    'on a demo' => [fn () => config(['donoros.demo.enabled' => true]), 'does not run on a public demo'],
]);

it('says when too few gifts are asked for the donors to give', function () {
    $this->artisan('donoros:benchmark-seed', ['--constituents' => 500, '--gifts' => 100])
        ->expectsOutputToContain('Ask for at least that many gifts')
        ->assertFailed();

    expect(Constituent::query()->exists())->toBeFalse();
});

it('takes a preset, and refuses one it does not know', function () {
    $this->artisan('donoros:benchmark-seed', ['--preset' => 'huge'])
        ->expectsOutputToContain('Choose a preset of small, medium, or large.')
        ->assertFailed();
});
