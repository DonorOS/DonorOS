<?php

declare(strict_types=1);

use App\Enums\HouseholdRole;
use App\Enums\ReceiptChannel;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Household;
use App\Services\Receipts\ReceiptDeliveryService;

/**
 * A person as a receipt would find them: with or without a primary email
 * address and a household mailing address, and with what they have asked for.
 *
 * @param  array<string, mixed>  $attributes
 */
function reachable(?string $email, bool $hasAddress, array $attributes = []): Constituent
{
    $person = Constituent::factory()->create($attributes);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $person->id, 'email' => $email]);
    }

    if ($hasAddress) {
        Address::factory()->primary()->create(['household_id' => $person->household_id]);
    }

    return $person;
}

beforeEach(fn () => emailIsSetUp());

it('sends a receipt the way the donor allows', function (?string $email, bool $hasAddress, array $consent, ReceiptChannel $channel, ?string $sentTo, string $reason) {
    $plan = app(ReceiptDeliveryService::class)->planFor(reachable($email, $hasAddress, $consent));

    expect($plan->channel)->toBe($channel)
        ->and($plan->email)->toBe($sentTo)
        ->and($plan->reason)->toBe($reason);
})->with([
    'an email address on file' => ['ada@example.org', true, [], ReceiptChannel::Email, 'ada@example.org', 'Has an email address and may be emailed.'],
    'an email address and no mailing address' => ['ada@example.org', false, [], ReceiptChannel::Email, 'ada@example.org', 'Has an email address and may be emailed.'],
    'Do Not Mail, but email is allowed' => ['ada@example.org', true, ['do_not_mail' => true], ReceiptChannel::Email, 'ada@example.org', 'Has an email address and may be emailed.'],
    'Do Not Email, with a mailing address' => ['ada@example.org', true, ['do_not_email' => true], ReceiptChannel::Print, null, 'Do Not Email.'],
    'no email address, with a mailing address' => [null, true, [], ReceiptChannel::Print, null, 'No email address.'],
    'no email address and no mailing address' => [null, false, [], ReceiptChannel::MissingAddress, null, 'No email address, and no mailing address.'],
    'Do Not Email and no mailing address' => ['ada@example.org', false, ['do_not_email' => true], ReceiptChannel::MissingAddress, null, 'Do Not Email, and no mailing address.'],
    'Do Not Email and Do Not Mail' => ['ada@example.org', true, ['do_not_email' => true, 'do_not_mail' => true], ReceiptChannel::NotPermitted, null, 'Do Not Email, and Do Not Mail.'],
    'no email address and Do Not Mail' => [null, true, ['do_not_mail' => true], ReceiptChannel::NotPermitted, null, 'No email address, and Do Not Mail.'],
]);

it('emails nobody until the installation sends email', function (?string $email, bool $hasAddress, array $consent, ReceiptChannel $channel, string $reason) {
    config(['mail.default' => 'log']);

    $plan = app(ReceiptDeliveryService::class)->planFor(reachable($email, $hasAddress, $consent));

    expect($plan->channel)->toBe($channel)
        ->and($plan->email)->toBeNull()
        ->and($plan->reason)->toBe($reason);
})->with([
    'with a mailing address' => ['ada@example.org', true, [], ReceiptChannel::Print, 'DonorOS is not set up to send email.'],
    'with no mailing address' => ['ada@example.org', false, [], ReceiptChannel::MissingAddress, 'DonorOS is not set up to send email, and no mailing address.'],
    'marked Do Not Mail' => ['ada@example.org', true, ['do_not_mail' => true], ReceiptChannel::NotPermitted, 'DonorOS is not set up to send email, and Do Not Mail.'],
    'marked Do Not Email, which stays the reason' => ['ada@example.org', true, ['do_not_email' => true], ReceiptChannel::Print, 'Do Not Email.'],
    'with no email address, which stays the reason' => [null, true, [], ReceiptChannel::Print, 'No email address.'],
]);

it('does not email an address that is not the primary one', function () {
    $person = reachable(null, true);
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'old@example.org', 'is_primary' => false]);

    expect(app(ReceiptDeliveryService::class)->planFor($person)->channel)->toBe(ReceiptChannel::Print);
});

it('mails a person at their own address when the household has none', function () {
    $person = reachable(null, false);
    Address::factory()->ownedBy($person)->primary()->create();

    expect(app(ReceiptDeliveryService::class)->planFor($person)->channel)->toBe(ReceiptChannel::Print);
});

it('mails an organization at its own address', function () {
    $organization = Constituent::factory()->organization()->create();

    expect(app(ReceiptDeliveryService::class)->planFor($organization)->channel)->toBe(ReceiptChannel::MissingAddress);

    Address::factory()->ownedBy($organization)->primary()->create();

    expect(app(ReceiptDeliveryService::class)->planFor($organization->fresh())->channel)->toBe(ReceiptChannel::Print);
});

it('reaches a household through its primary member', function () {
    $household = Household::factory()->create();
    $spouse = Constituent::factory()->inHousehold($household, HouseholdRole::Spouse)->create();
    $primary = Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $spouse->id, 'email' => 'spouse@example.org']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $primary->id, 'email' => 'primary@example.org']);

    $plan = app(ReceiptDeliveryService::class)->planFor($household);

    expect($plan->channel)->toBe(ReceiptChannel::Email)
        ->and($plan->email)->toBe('primary@example.org');
});

it('prints a household\'s statement when its primary member is marked Do Not Email', function () {
    $household = Household::factory()->create();
    $primary = Constituent::factory()->inHousehold($household, HouseholdRole::Primary)->create(['do_not_email' => true]);
    $spouse = Constituent::factory()->inHousehold($household, HouseholdRole::Spouse)->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $primary->id, 'email' => 'primary@example.org']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $spouse->id, 'email' => 'spouse@example.org']);
    Address::factory()->primary()->create(['household_id' => $household->id]);

    $plan = app(ReceiptDeliveryService::class)->planFor($household);

    expect($plan->channel)->toBe(ReceiptChannel::Print)
        ->and($plan->email)->toBeNull();
});
