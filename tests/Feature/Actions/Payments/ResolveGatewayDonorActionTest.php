<?php

declare(strict_types=1);

use App\Actions\Payments\ResolveGatewayDonorAction;
use App\Contracts\Payments\Data\GatewayDonor;
use App\Enums\ConstituentType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\ExternalReference;

/**
 * A constituent who has the email address on file.
 */
function constituentWithEmail(string $email): Constituent
{
    $constituent = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $constituent->id, 'email' => $email]);

    return $constituent;
}

function resolveDonor(?string $customerId, ?string $email, ?string $name): Constituent
{
    return app(ResolveGatewayDonorAction::class)->handle('stripe', new GatewayDonor($customerId, $email, $name));
}

it('matches an email address however it is capitalized', function () {
    $ada = constituentWithEmail('ada@example.org');

    expect(resolveDonor(null, '  Ada@Example.ORG ', 'A. Lovelace')->is($ada))->toBeTrue()
        ->and(Constituent::query()->count())->toBe(1);
});

it('keeps the gateway customer with the donor, and knows the donor by it afterwards', function () {
    $ada = constituentWithEmail('ada@example.org');
    $other = constituentWithEmail('countess@example.org');

    resolveDonor('cus_1', 'ada@example.org', 'Ada Lovelace');

    expect($ada->externalReferences()->sole()->only(['source', 'external_id']))->toBe(['source' => 'stripe', 'external_id' => 'cus_1'])
        ->and(resolveDonor('cus_1', 'countess@example.org', 'Ada Lovelace')->is($ada))->toBeTrue()
        ->and($other->externalReferences()->count())->toBe(0)
        ->and(ExternalReference::query()->count())->toBe(1);
});

it('does not match a constituent who is archived', function () {
    $archived = Constituent::factory()->archived()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $archived->id, 'email' => 'ada@example.org']);

    $donor = resolveDonor(null, 'ada@example.org', 'Ada Lovelace');

    expect($donor->is($archived))->toBeFalse()
        ->and($donor->isArchived())->toBeFalse()
        ->and(Constituent::query()->count())->toBe(2);
});

it('creates a person in a household of their own for a donor it has not seen', function (?string $name, ?string $email, ?string $firstName, ?string $lastName) {
    $donor = resolveDonor('cus_1', $email, $name);

    expect($donor->type)->toBe(ConstituentType::Individual)
        ->and($donor->household_id)->not->toBeNull()
        ->and($donor->first_name)->toBe($firstName)
        ->and($donor->last_name)->toBe($lastName)
        ->and($donor->primaryEmail?->email)->toBe($email)
        ->and($donor->externalReferences()->pluck('external_id')->all())->toBe(['cus_1']);
})->with([
    'a first and last name' => ['Ada Lovelace', 'ada@example.org', 'Ada', 'Lovelace'],
    'more than two names' => ['  Augusta  Ada   King ', 'ada@example.org', 'Augusta Ada', 'King'],
    'a single name' => ['Ada', 'ada@example.org', 'Ada', null],
    'no name' => [null, 'ada.lovelace@example.org', null, 'ada.lovelace'],
    'a name and no email address' => ['Ada Lovelace', null, 'Ada', 'Lovelace'],
]);

it('refuses a donor with no email address and no name', function () {
    expect(fn () => resolveDonor('cus_1', null, '  '))
        ->toThrow(InvariantViolationException::class, 'The payment names no donor: it has no email address and no name. Record this gift by hand.');

    expect(Constituent::query()->count())->toBe(0)
        ->and(ExternalReference::query()->count())->toBe(0);
});

it('refuses an email address that is not one', function () {
    expect(fn () => resolveDonor(null, 'not-an-address', 'Ada Lovelace'))
        ->toThrow(InvariantViolationException::class, 'Enter a valid email address.');

    expect(Constituent::query()->count())->toBe(0);
});
