<?php

declare(strict_types=1);

use App\Enums\ConstituentType;
use App\Filament\Forms\ConstituentSelect;
use App\Models\Constituent;
use App\Models\EmailAddress;

it('finds constituents in use by name or email address', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $adams = Constituent::factory()->organization()->create(['organization_name' => 'Adams Hardware']);
    $byEmail = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    EmailAddress::factory()->create(['constituent_id' => $byEmail->id, 'email' => 'ada.fan@example.org']);
    Constituent::factory()->archived()->create(['first_name' => 'Ada', 'last_name' => 'Archived']);
    Constituent::factory()->create(['first_name' => 'Alan', 'last_name' => 'Turing']);

    expect(ConstituentSelect::make('donor_id')->getSearchResults('ada'))->toBe([
        $adams->id => 'Adams Hardware',
        $byEmail->id => 'Grace Hopper',
        $ada->id => 'Ada Lovelace',
    ]);
});

it('can be limited to one type and can leave records out', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $twin = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Byron']);
    $company = Constituent::factory()->organization()->create(['organization_name' => 'Ada Systems']);

    $people = ConstituentSelect::make('duplicate_id')->only(ConstituentType::Individual)->excluding($ada->id);

    expect($people->getSearchResults('ada'))->toBe([$twin->id => 'Ada Byron'])
        ->and(ConstituentSelect::make('donor_id')->only(ConstituentType::Organization)->getSearchResults('ada'))->toBe([$company->id => 'Ada Systems']);
});
