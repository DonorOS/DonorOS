<?php

declare(strict_types=1);

use App\Actions\Imports\ConfirmImportAction;
use App\Actions\Imports\Data\ImportOptionsData;
use App\Enums\DuplicatePolicy;
use App\Enums\GiftStatus;
use App\Enums\ImportDateOrder;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\PaymentMethod;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\User;

/*
 * A file of historical gifts. Each row becomes a posted gift through
 * `RecordGiftAction`, given by a constituent already on file.
 */

beforeEach(function () {
    $this->general = defaultFund('General Operating Fund');
    $this->ada = importedDonor('C-1001', 'ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
});

it('checks a file without recording a single gift', function () {
    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date\nC-1001,\"\$1,250.00\",3/15/2024\nC-1001,50,2024-04-01\n");

    expect($run->status)->toBe(ImportRunStatus::Ready)
        ->and($run->only(['row_count', 'new_count', 'match_count', 'issue_count']))
        ->toBe(['row_count' => 2, 'new_count' => 2, 'match_count' => 0, 'issue_count' => 0])
        ->and($run->rows()->pluck('constituent_id')->all())->toBe([$this->ada->id, $this->ada->id]);

    foreach (['gifts', 'gift_designations', 'receipts'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

it('records each gift for its own donor when a file numbers two people of one name apart', function () {
    runImport(checkImport(ImportType::Constituents, "Donor ID,First Name,Last Name,Address,Zip\nC-1,Olga,Fairbanks,12 Fir Lane,97477\nC-2,Olga,Fairbanks,40 Oak Street,97477\n"));

    $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1,G-1,100,3/15/2024\nC-2,G-2,250,3/16/2024\n"));

    expect($run->created_count)->toBe(2)
        ->and(Gift::query()->with('donor.externalReferences')->orderBy('amount_cents')->get()
            ->map(fn (Gift $gift): array => [$gift->amount_cents, $gift->donor->externalReferences->pluck('external_id')->all()])->all())
        ->toBe([[10000, ['C-1']], [25000, ['C-2']]]);
});

it('records each row as a posted gift', function () {
    $building = Fund::factory()->restricted()->create(['name' => 'Building Fund', 'code' => 'BLDG', 'gl_code' => '4200']);
    $spring = Campaign::factory()->create(['name' => 'Spring Appeal', 'code' => 'SPR24']);
    $importer = User::factory()->create();

    $run = runImport(checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Gift ID,Gift Amt,Gift Date,Payment Method,Check Number,GL Code,Appeal,Notes,Acknowledged
        C-1001,G-1,"$1,250.00",3/15/2024,Check,1042,Building Fund,Spring Appeal,Pledge payment,Yes
        C-1001,G-2,$50,2024-04-01,Credit Card,,4200,spr24,,No
        C-1001,G-3,1250,4/9/24,cash,,bldg,,,
        C-1001,G-4,75.5,12/31/2023,,,,,,Yes
        CSV, by: $importer));

    $gifts = Gift::query()->orderBy('id')->get();

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 4, 'skipped_count' => 0, 'failed_count' => 0])
        ->and($gifts->map->only(['amount_cents', 'payment_method', 'check_number', 'memo', 'acknowledged_elsewhere'])->all())->toBe([
            ['amount_cents' => 125000, 'payment_method' => PaymentMethod::Check, 'check_number' => '1042', 'memo' => 'Pledge payment', 'acknowledged_elsewhere' => true],
            ['amount_cents' => 5000, 'payment_method' => PaymentMethod::Card, 'check_number' => null, 'memo' => null, 'acknowledged_elsewhere' => false],
            ['amount_cents' => 125000, 'payment_method' => PaymentMethod::Cash, 'check_number' => null, 'memo' => null, 'acknowledged_elsewhere' => true],
            ['amount_cents' => 7550, 'payment_method' => PaymentMethod::Other, 'check_number' => null, 'memo' => null, 'acknowledged_elsewhere' => true],
        ])
        ->and($gifts->map(fn (Gift $gift): string => $gift->gift_date->toDateString())->all())->toBe(['2024-03-15', '2024-04-01', '2024-04-09', '2023-12-31'])
        ->and($gifts->every(fn (Gift $gift): bool => $gift->status === GiftStatus::Posted && $gift->batch_id === null))->toBeTrue()
        ->and($gifts->pluck('donor_id')->unique()->all())->toBe([$this->ada->id])
        ->and($gifts->pluck('currency')->unique()->all())->toBe(['USD'])
        ->and($gifts->pluck('tax_deductible_cents')->all())->toBe([125000, 5000, 125000, 7550])
        ->and($gifts->pluck('created_by')->unique()->all())->toBe([$importer->id])
        // A fund is found by its name, its GL code, or its code, and a blank one is the default fund.
        ->and($gifts->map(fn (Gift $gift): array => $gift->designations()->sole()->only(['fund_id', 'campaign_id', 'amount_cents']))->all())->toBe([
            ['fund_id' => $building->id, 'campaign_id' => $spring->id, 'amount_cents' => 125000],
            ['fund_id' => $building->id, 'campaign_id' => $spring->id, 'amount_cents' => 5000],
            ['fund_id' => $building->id, 'campaign_id' => null, 'amount_cents' => 125000],
            ['fund_id' => $this->general->id, 'campaign_id' => null, 'amount_cents' => 7550],
        ])
        ->and($gifts->map(fn (Gift $gift): ?string => $gift->externalReferences()->where('source', 'legacy_import')->value('external_id'))->all())
        ->toBe(['G-1', 'G-2', 'G-3', 'G-4'])
        ->and(importRows($run)[2])->toBe(['created', "Recorded as gift {$gifts[0]->id} from Ada Lovelace."])
        ->and($run->rows()->orderBy('row_number')->pluck('gift_id')->all())->toBe($gifts->pluck('id')->all());
});

it('keeps a gift that was already acknowledged out of the receipts still to send', function () {
    runImport(checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Amount,Date,Receipted
        C-1001,100,3/15/2024,Y
        C-1001,200,3/16/2024,N
        CSV));

    expect(Gift::query()->unacknowledged()->pluck('amount_cents')->all())->toBe([20000])
        ->and(Gift::query()->acknowledged()->pluck('amount_cents')->all())->toBe([10000]);
});

it('takes a gift whose row does not say as acknowledged, or not, as the import was told', function (bool $markAcknowledged, int $unacknowledged) {
    runImport(checkImport(
        ImportType::Gifts,
        "Donor ID,Amount,Date,Acknowledged\nC-1001,100,3/15/2024,\nC-1001,200,3/16/2024,no\n",
        new ImportOptionsData(markAcknowledged: $markAcknowledged),
    ));

    expect(Gift::query()->unacknowledged()->count())->toBe($unacknowledged);
})->with([
    'acknowledged' => [true, 1],
    'not acknowledged' => [false, 2],
]);

it('uses the fund and the payment method chosen for rows that leave them blank', function () {
    $annual = Fund::factory()->create(['name' => 'Annual Fund']);

    runImport(checkImport(
        ImportType::Gifts,
        "Donor ID,Amount,Date,Fund,Method\nC-1001,100,3/15/2024,,\nC-1001,200,3/16/2024,General Operating Fund,ACH\n",
        new ImportOptionsData(defaultFund: $annual, defaultPaymentMethod: PaymentMethod::Check),
    ));

    expect(Gift::query()->orderBy('id')->get()->map(fn (Gift $gift): array => [$gift->payment_method, $gift->designations()->sole()->fund_id])->all())->toBe([
        [PaymentMethod::Check, $annual->id],
        [PaymentMethod::Ach, $this->general->id],
    ]);
});

it('keeps the value of benefits and the deductible amount a row states', function () {
    runImport(checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Amount,Date,Benefit Value,Deductible Amount,Payment Method,Description
        C-1001,250,3/15/2024,$75.00,,Check,
        C-1001,500,3/16/2024,,0,Stock,10 shares of Analytical Engines
        CSV));

    expect(Gift::query()->orderBy('id')->get()->map->only(['amount_cents', 'fair_market_value_cents', 'tax_deductible_cents', 'asset_description'])->all())->toBe([
        ['amount_cents' => 25000, 'fair_market_value_cents' => 7500, 'tax_deductible_cents' => 17500, 'asset_description' => null],
        ['amount_cents' => 50000, 'fair_market_value_cents' => 0, 'tax_deductible_cents' => 0, 'asset_description' => '10 shares of Analytical Engines'],
    ]);
});

it('reads dates with the day first when the import says so', function () {
    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date\nC-1001,100,25/03/2024\nC-1001,200,04/03/2024\n");

    // Detected from the file: 25 can only be a day.
    expect($run->dateOrder())->toBe(ImportDateOrder::DayFirst);

    runImport($run);

    expect(Gift::query()->orderBy('id')->get()->map(fn (Gift $gift): string => $gift->gift_date->toDateString())->all())->toBe(['2024-03-25', '2024-03-04']);
});

it('finds who gave', function (string $row, Closure $donor) {
    $this->grace = importedDonor('C-1002', 'family@example.org', ['first_name' => 'Grace', 'last_name' => 'Hopper']);
    $this->howard = importedDonor('C-1003', 'family@example.org', ['first_name' => 'Howard', 'last_name' => 'Hopper']);

    $run = checkImport(ImportType::Gifts, "Donor ID,Email,First Name,Last Name,Amount,Date\n{$row},100,3/15/2024\n");

    expect(importRows($run))->toBe([2 => ['new', null]])
        ->and($run->rows()->sole()->constituent_id)->toBe($donor($this)->id);
})->with([
    'by legacy ID' => ['C-1002,,,', fn ($test) => $test->grace],
    'by legacy ID before email' => ['C-1001,family@example.org,,', fn ($test) => $test->ada],
    'by email, in any case' => [',ADA@example.org,,', fn ($test) => $test->ada],
    'by email when the legacy ID is not on file' => ['C-9999,ada@example.org,,', fn ($test) => $test->ada],
    'by name among those who share an email' => [',family@example.org,howard,HOPPER', fn ($test) => $test->howard],
]);

it('sets a gift aside with the reason, in plain words', function (string $row, string $reason) {
    Fund::factory()->create(['name' => 'Building Fund']);
    importedDonor('C-1002', 'family@example.org');
    importedDonor('C-1003', 'family@example.org');

    $run = checkImport(
        ImportType::Gifts,
        "Donor ID,Email,Gift ID,Amount,Date,Method,Fund,Campaign,Benefit Value,Deductible Amount,Description\n{$row}\nC-1001,,G-9,25,3/15/2024,,,,,,\n",
    );

    expect(importRows($run))->toBe([2 => ['issue', $reason], 3 => ['new', null]]);

    runImport($run);

    expect(Gift::query()->pluck('amount_cents')->all())->toBe([2500]);
})->with([
    'no amount' => ['C-1001,,,,3/15/2024,,,,,,', 'This row has no amount.'],
    'an amount that is not one' => ['C-1001,,,ten dollars,3/15/2024,,,,,,', '"ten dollars" is not an amount.'],
    'an amount of nothing' => ['C-1001,,,0.00,3/15/2024,,,,,,', 'The amount cannot be zero.'],
    'a negative amount that names no gift' => [
        'C-1001,,,-50.00,3/15/2024,,,,,,',
        'A negative amount is a refund, and this row does not say which gift it refunds. Give that gift\'s legacy ID in a column matched to "Refund of: the gift\'s legacy ID".',
    ],
    'no date' => ['C-1001,,,50,,,,,,,', 'This row has no gift date.'],
    'a date that is not one' => ['C-1001,,,50,sometime in March,,,,,,', '"sometime in March" is not a date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.'],
    'a date that only fits the other order' => ['C-1001,,,50,25/03/2024,,,,,,', '"25/03/2024" is not a date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.'],
    'a date in the future' => ['C-1001,,,50,1/1/2099,,,,,,', 'The gift date is in the future.'],
    'a payment method that is not one' => ['C-1001,,,50,3/15/2024,Barter,,,,,', '"Barter" is not a payment method DonorOS knows. Use check, cash, card, ACH, stock, DAF, in kind, or other.'],
    'a fund that is not on file' => ['C-1001,,,50,3/15/2024,,Scholarship Fund,,,,', 'No fund is named "Scholarship Fund". Add it under Campaigns & Funds, or correct the name.'],
    'a campaign that is not on file' => ['C-1001,,,50,3/15/2024,,,Gala,,,', 'No campaign is named "Gala". Add it under Campaigns & Funds, or correct the name.'],
    'stock with no description' => ['C-1001,,,50,3/15/2024,Stock,,,,,', 'A stock or in-kind gift needs a description of what was given.'],
    'benefits worth more than the gift' => ['C-1001,,,50,3/15/2024,,,,75,,', 'The value of benefits must be between zero and the amount.'],
    'more deductible than is left' => ['C-1001,,,50,3/15/2024,,,,20,40,', 'The tax-deductible amount must be between zero and the amount less the value of benefits.'],
    'no donor' => [',,,50,3/15/2024,,,,,,', 'This row does not say who gave: it has no legacy ID and no email address.'],
    'a legacy ID that is not on file' => ['C-9999,,,50,3/15/2024,,,,,,', 'No constituent has the legacy ID "C-9999". Import constituents first, or correct the ID.'],
    'an email that is not on file' => [',nobody@example.org,,50,3/15/2024,,,,,,', 'No constituent has the email address nobody@example.org. Import constituents first, or correct the address.'],
    'an email two constituents share' => [
        ',family@example.org,,50,3/15/2024,,,,,,',
        'More than one constituent has the email address family@example.org. Add their legacy ID, or their first and last name, to tell them apart.',
    ],
]);

it('sets aside a gift in another currency than the organization\'s, and converts nothing', function (string $row, ?string $reason) {
    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Currency,Date\n{$row}\n");

    expect(importRows($run))->toBe([2 => $reason === null ? ['new', null] : ['issue', $reason]]);
})->with([
    'a column that names another' => ['C-1001,100.00,EUR,3/15/2024', 'This gift is in EUR, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a code before the amount' => ['C-1001,EUR 100.00,,3/15/2024', 'This gift is in EUR, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a code after the amount' => ['C-1001,100.00 cad,,3/15/2024', 'This gift is in CAD, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a column and an amount that disagree' => ['C-1001,GBP 100.00,USD,3/15/2024', 'This gift is in GBP, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a sign that only another currency writes' => ['C-1001,£100.00,,3/15/2024', 'This gift is in GBP, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a sign two other currencies write' => ['C-1001,¥100.00,,3/15/2024', 'This gift is in JPY or CNY, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a sign and a column that disagree' => ['C-1001,€100.00,USD,3/15/2024', 'This gift is in EUR, and DonorOS records your gifts in USD. An import converts no amount, so the row is left out.'],
    'a parenthesis without its pair' => ['C-1001,(100.00,,3/15/2024', '"(100.00" is not an amount.'],
    'a code that is not one' => ['C-1001,100.00,Euros,3/15/2024', '"Euros" is not a currency code. Write it as three letters, such as USD.'],
    'words that are not an amount' => ['C-1001,ten dollars,,3/15/2024', '"ten dollars" is not an amount.'],
    'the organization\'s own, in any case' => ['C-1001,100.00,usd,3/15/2024', null],
    'the organization\'s own beside the amount' => ['C-1001,USD 100.00,USD,3/15/2024', null],
]);

it('sets aside a gift whose soft credit or benefit is in another currency', function (string $row, ?string $reason) {
    importedDonor('C-1002', 'grace@example.org');

    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Soft Credit ID,Soft Credit Amount,Benefit Value,Deductible Amount\n{$row}\n");

    expect(importRows($run))->toBe([2 => $reason === null ? ['new', null] : ['issue', $reason]]);
})->with([
    'a soft credit with another currency\'s sign' => ['C-1001,100.00,3/15/2024,C-1002,£50.00,,', '"£50.00" is in GBP, and DonorOS records your gifts in USD. An import converts no amount.'],
    'a soft credit with another currency\'s code' => ['C-1001,100.00,3/15/2024,C-1002,GBP 50.00,,', '"GBP 50.00" is in GBP, and DonorOS records your gifts in USD. An import converts no amount.'],
    'a benefit with another currency\'s sign' => ['C-1001,100.00,3/15/2024,,,£20.00,', '"£20.00" is in GBP, and DonorOS records your gifts in USD. An import converts no amount.'],
    'a benefit with another currency\'s code' => ['C-1001,100.00,3/15/2024,,,20.00 EUR,', '"20.00 EUR" is in EUR, and DonorOS records your gifts in USD. An import converts no amount.'],
    'a deductible amount with another currency\'s sign' => ['C-1001,100.00,3/15/2024,,,,€80.00', '"€80.00" is in EUR, and DonorOS records your gifts in USD. An import converts no amount.'],
    'each with our own sign or code' => ['C-1001,$100.00,3/15/2024,C-1002,$50.00,USD 20.00,$80.00', null],
]);

it('takes rows that share a gift ID for one gift, and sets them aside when they are not', function () {
    $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,G-1,100,3/15/2024\nC-1001,G-1,200,3/16/2024\n");

    expect(importRows($run))->toBe([
        2 => ['issue', 'Row 3, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
        3 => ['issue', 'Gift ID "G-1" is also on row 2, with a different gift date. Rows that share a gift ID are the parts of one gift, and agree on its donor, date, and payment method.'],
    ]);
});

it('finds a gift that is already on file', function (string $row, ?string $found) {
    $gift = recordGift($this->ada, 10000, giftDate: '2024-03-15', checkNumber: '1042');
    $gift->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'G-1']);

    $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Check Number\n{$row}\n");
    $found = $found === null ? null : str_replace('{id}', (string) $gift->id, $found);

    expect(importRows($run))->toBe([2 => $found === null ? ['new', null] : ['match', $found]])
        ->and($run->rows()->sole()->gift_id)->toBe($found === null ? null : $gift->id);
})->with([
    'by legacy ID, whatever else differs' => ['C-1001,G-1,999,1/1/2020,', 'Already on file as gift {id}, with the same legacy ID.'],
    'by donor, date, and amount' => ['C-1001,,100.00,03/15/2024,', 'Already on file as gift {id}: $100.00 from Ada Lovelace on 3/15/2024.'],
    'by donor, date, amount, and check number' => ['C-1001,,100,3/15/2024,1042', 'Already on file as gift {id}: $100.00 from Ada Lovelace on 3/15/2024.'],
    'not with another check number' => ['C-1001,,100,3/15/2024,2077', null],
    'not on another day' => ['C-1001,,100,3/16/2024,', null],
    'not for another amount' => ['C-1001,,100.01,3/15/2024,', null],
]);

it('does what it was told with a gift that is already on file', function (DuplicatePolicy $policy, array $statuses, int $gifts) {
    $byId = recordGift($this->ada, 10000, giftDate: '2024-03-15');
    $byId->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'G-1']);
    recordGift($this->ada, 20000, giftDate: '2024-03-16');

    $run = runImport(checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Gift ID,Amount,Date
        C-1001,G-1,100,3/15/2024
        C-1001,G-2,200,3/16/2024
        C-1001,G-3,300,3/17/2024
        CSV), $policy);

    expect(array_column(importRows($run), 0))->toBe($statuses)
        ->and(Gift::query()->count())->toBe($gifts);
})->with([
    'skip' => [DuplicatePolicy::Skip, ['skipped', 'skipped', 'created'], 3],
    // A legacy ID on file is never imported again. A gift that only looks the same is.
    'create new' => [DuplicatePolicy::CreateNew, ['skipped', 'created', 'created'], 4],
]);

it('takes a gift on file without an ID for one row only, when a file numbers its gifts apart', function (int $onFile, array $checked, array $imported) {
    $gifts = collect(range(1, $onFile))->map(fn (): Gift => recordGift($this->ada, 10000, giftDate: '2024-03-15'));

    $run = checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Gift ID,Amount,Date
        C-1001,G-1,100,3/15/2024
        C-1001,G-2,100,3/15/2024
        C-1001,G-3,100,3/15/2024
        CSV);

    // The check says what the import will do: the gift on file is the gift of the first row that looks like it.
    expect(array_column(importRows($run), 0))->toBe($checked)
        ->and($run->rows()->orderBy('row_number')->pluck('gift_id')->filter()->values()->all())->toBe($gifts->pluck('id')->all())
        ->and($run->only(['new_count', 'match_count']))->toBe(['new_count' => 3 - $onFile, 'match_count' => $onFile]);

    $run = runImport($run);

    expect(array_column(importRows($run), 0))->toBe($imported)
        ->and($run->only(['created_count', 'skipped_count']))->toBe(['created_count' => 3 - $onFile, 'skipped_count' => $onFile])
        ->and(Gift::query()->with('externalReferences')->orderBy('id')->get()->map(fn (Gift $gift): array => $gift->externalReferences->pluck('external_id')->all())->all())
        ->toBe([['G-1'], ['G-2'], ['G-3']]);
})->with([
    'one on file' => [1, ['match', 'new', 'new'], ['skipped', 'created', 'created']],
    'two on file, each taken once' => [2, ['match', 'match', 'new'], ['skipped', 'skipped', 'created']],
]);

it('takes a gift on file for every part of the gift that comes to it, and for no other gift', function () {
    $gift = recordGift($this->ada, 10000, giftDate: '2024-03-15');

    $run = checkImport(ImportType::Gifts, <<<'CSV'
        Donor ID,Gift ID,Amount,Date
        C-1001,G-1,60,3/15/2024
        C-1001,G-1,40,3/15/2024
        C-1001,G-2,100,3/15/2024
        CSV);

    expect(array_column(importRows($run), 0))->toBe(['match', 'match', 'new'])
        ->and($run->rows()->orderBy('row_number')->pluck('gift_id')->all())->toBe([$gift->id, $gift->id, null]);

    $run = runImport($run);

    expect(array_column(importRows($run), 0))->toBe(['skipped', 'skipped', 'created'])
        ->and($gift->externalReferences()->pluck('external_id')->all())->toBe(['G-1'])
        ->and(Gift::query()->count())->toBe(2);
});

it('still takes a gift on file for every row that has no ID to tell it apart', function () {
    $gift = recordGift($this->ada, 10000, giftDate: '2024-03-15');

    $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,,100,3/15/2024\nC-1001,,100,3/15/2024\nC-1001,G-1,100,3/15/2024\n");

    expect(array_column(importRows($run), 0))->toBe(['match', 'match', 'match']);

    $run = runImport($run);

    expect(array_column(importRows($run), 0))->toBe(['skipped', 'skipped', 'skipped'])
        ->and($gift->externalReferences()->pluck('external_id')->all())->toBe(['G-1'])
        ->and(Gift::query()->count())->toBe(1);
});

it('never fills in a gift that is on file', function () {
    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date\nC-1001,100,3/15/2024\n");

    expect(fn () => app(ConfirmImportAction::class)->handle($run, DuplicatePolicy::UpdateBlanks))
        ->toThrow(InvariantViolationException::class, 'A gift on file is never changed. Choose to skip the gifts already on file, or to import them again.')
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Ready);
});

it('imports a file of gifts once, however often it is uploaded', function () {
    $csv = "Donor ID,Gift ID,Amount,Date\nC-1001,G-1,100,3/15/2024\nC-1001,,200,3/16/2024\n";

    runImport(checkImport(ImportType::Gifts, $csv));
    $again = runImport(checkImport(ImportType::Gifts, $csv));

    expect($again->only(['created_count', 'skipped_count']))->toBe(['created_count' => 0, 'skipped_count' => 2])
        ->and(Gift::query()->count())->toBe(2);
});

it('fails a row whose fund has gone since the check, and imports the rest', function () {
    $building = Fund::factory()->create(['name' => 'Building Fund']);

    $run = checkImport(ImportType::Gifts, "Donor ID,Amount,Date,Fund\nC-1001,100,3/15/2024,Building Fund\nC-1001,200,3/16/2024,\n");
    $building->delete();

    $run = runImport($run);

    expect($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->only(['created_count', 'failed_count', 'processed_count']))->toBe(['created_count' => 1, 'failed_count' => 1, 'processed_count' => 2])
        ->and(importRows($run)[2])->toBe(['failed', 'The fund or campaign this row names is no longer on file. Check the file again.'])
        ->and(Gift::query()->pluck('amount_cents')->all())->toBe([20000]);
});
