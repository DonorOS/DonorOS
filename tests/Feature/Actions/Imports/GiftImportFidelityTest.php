<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Imports\Migrations\ConfirmImportMigrationAction;
use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Enums\DuplicatePolicy;
use App\Enums\GiftEntryType;
use App\Enums\ImportMigrationStatus;
use App\Enums\ImportRowStatus;
use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Enums\ReversalReason;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Models\User;
use App\Services\Imports\GiftRowParts;
use App\Services\Imports\ImportMigrationReportService;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\Extensions\RecordsWrites;
use Tests\Fixtures\FakeImportSource;

/*
 * A ledger that keeps its shape when it is imported. Rows that share a
 * gift ID are one gift with a designation for each row, a row with a
 * negative amount is a refund of the gift it names, and a row may credit
 * one constituent beside its donor and say that the gift is anonymous.
 * What comes in adds up to what the file held, to the cent.
 */

/**
 * The designations of a gift: the cents each fund took, by the fund's name
 * and, where there is one, the campaign's.
 *
 * @return array<string, int>
 */
function designationsOf(Gift $gift): array
{
    return $gift->designations()->with(['fund', 'campaign'])->orderBy('id')->get()
        ->mapWithKeys(fn ($line): array => [trim("{$line->fund->name} / {$line->campaign?->name}", ' /') => $line->amount_cents])
        ->all();
}

/**
 * The gift or the refund an import kept under a legacy ID.
 */
function entryKnownAs(string $legacyId, string $source = 'legacy_import'): Gift
{
    return Gift::query()
        ->whereHas('externalReferences', fn ($query) => $query->where('source', $source)->where('external_id', $legacyId))
        ->sole();
}

beforeEach(function () {
    $this->general = defaultFund('General Operating Fund');
    $this->building = Fund::factory()->restricted()->create(['name' => 'Building Fund', 'code' => 'BLDG']);
    $this->ada = importedDonor('C-1001', 'ada@example.org', ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
});

describe('a gift split across rows', function () {
    it('records the rows that share a gift ID as one gift, with a designation for each', function () {
        Campaign::factory()->create(['name' => 'Spring Appeal']);
        $importer = User::factory()->create();

        $run = checkImport(ImportType::Gifts, <<<'CSV'
            Donor ID,Gift ID,Amount,Date,Payment Method,Check Number,Fund,Campaign,Benefit,Deductible,Memo
            C-1001,G-1,"$1,000.00",3/15/2024,Check,1042,Building Fund,Spring Appeal,100,,Gala table
            C-1001,G-1,250.00,3/15/2024,Check,1042,General Operating Fund,,,200,
            C-1001,G-2,50,3/16/2024,,,,,,,
            CSV, by: $importer);

        expect(importRows($run))->toBe([2 => ['new', null], 3 => ['new', null], 4 => ['new', null]])
            ->and(Gift::query()->count())->toBe(0);

        $run = runImport($run);
        $gift = entryKnownAs('G-1');

        expect($run->only(['status', 'created_count', 'failed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 3, 'failed_count' => 0])
            ->and(Gift::query()->count())->toBe(2)
            ->and($gift->only(['donor_id', 'amount_cents', 'fair_market_value_cents', 'tax_deductible_cents', 'check_number', 'memo', 'created_by']))->toBe([
                'donor_id' => $this->ada->id,
                'amount_cents' => 125_000,
                'fair_market_value_cents' => 10_000,
                // The first row is deductible for what is left of it, and the second for what it says.
                'tax_deductible_cents' => 110_000,
                'check_number' => '1042',
                'memo' => 'Gala table',
                'created_by' => $importer->id,
            ])
            ->and($gift->isPosted())->toBeTrue()
            ->and($gift->gift_date->toDateString())->toBe('2024-03-15')
            ->and(designationsOf($gift))->toBe(['Building Fund / Spring Appeal' => 100_000, 'General Operating Fund' => 25_000])
            ->and(importRows($run))->toBe([
                2 => ['created', "Recorded as gift {$gift->id} from Ada Lovelace: one gift, from the 2 rows that share its ID."],
                3 => ['created', "Recorded as gift {$gift->id} from Ada Lovelace: one gift, from the 2 rows that share its ID."],
                4 => ['created', 'Recorded as gift '.entryKnownAs('G-2')->id.' from Ada Lovelace.'],
            ])
            ->and($run->rows()->orderBy('row_number')->pluck('gift_id')->all())->toBe([$gift->id, $gift->id, entryKnownAs('G-2')->id]);
    });

    it('makes one designation of the rows that go to the same fund and campaign', function () {
        $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Fund\nC-1001,G-1,100,3/15/2024,Building Fund\nC-1001,G-1,50.50,3/15/2024,BLDG\n"));

        expect($run->created_count)->toBe(2)
            ->and(designationsOf(entryKnownAs('G-1')))->toBe(['Building Fund' => 15_050]);
    });

    it('holds the whole gift back when one of its rows has a problem', function (string $rows, array $found) {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\n{$rows}\nC-1001,G-2,5,3/15/2024\n");

        expect(importRows($run))->toBe($found + [count($found) + 2 => ['new', null]])
            ->and($run->only(['new_count', 'issue_count']))->toBe(['new_count' => 1, 'issue_count' => count($found)]);

        runImport($run);

        expect(Gift::query()->pluck('amount_cents')->all())->toBe([500]);
    })->with([
        'a later row' => ["C-1001,G-1,100,3/15/2024\nC-1001,G-1,ten,3/15/2024\nC-1001,G-1,20,3/15/2024", [
            2 => ['issue', 'Row 3, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
            3 => ['issue', '"ten" is not an amount.'],
            4 => ['issue', 'Row 3, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
        ]],
        'its first row' => ["C-1001,G-1,100,someday\nC-1001,G-1,20,3/15/2024", [
            2 => ['issue', '"someday" is not a date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.'],
            3 => ['issue', 'Row 2, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
        ]],
        'a row with more values than the file has columns' => ["C-1001,G-1,100,3/15/2024\nC-1001,G-1,1,250.00,3/15/2024", [
            2 => ['issue', 'Row 3, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
            3 => ['issue', 'This row has more values than the file has columns. A value with a comma in it may be missing its quotation marks.'],
        ]],
    ]);

    it('sets aside rows that share a gift ID and are not one gift', function (string $secondRow, string $different) {
        importedDonor('C-1002', attributes: ['first_name' => 'Grace', 'last_name' => 'Hopper']);

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Payment Method\nC-1001,G-1,100,3/15/2024,Check\n{$secondRow}\n");

        expect(importRows($run))->toBe([
            2 => ['issue', 'Row 3, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
            3 => ['issue', "Gift ID \"G-1\" is also on row 2, with a different {$different}. Rows that share a gift ID are the parts of one gift, and agree on its donor, date, and payment method."],
        ]);
    })->with([
        'another donor' => ['C-1002,G-1,50,3/15/2024,Check', 'donor'],
        'another date' => ['C-1001,G-1,50,3/16/2024,Check', 'gift date'],
        'another payment method' => ['C-1001,G-1,50,3/15/2024,Cash', 'payment method'],
    ]);

    it('takes a donor named by ID on one row and by email on the next for the same donor', function () {
        $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Email,Gift ID,Amount,Date\nC-1001,,G-1,100,3/15/2024\n,ada@example.org,G-1,50,3/15/2024\n"));

        expect($run->created_count)->toBe(2)
            ->and(entryKnownAs('G-1')->amount_cents)->toBe(15_000);
    });

    it('refuses a gift split across more rows than a gift can have', function () {
        $rows = implode("\n", array_fill(0, GiftRowParts::MOST + 1, 'C-1001,G-1,1,3/15/2024'));
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\n{$rows}\n");

        expect($run->only(['new_count', 'issue_count']))->toBe(['new_count' => 0, 'issue_count' => GiftRowParts::MOST + 1])
            ->and(importRows($run)[GiftRowParts::MOST + 2])->toBe(['issue', 'A gift can be split across at most 50 rows.']);
    });

    it('finds the gift on file by its legacy ID, whatever its rows come to', function () {
        $onFile = recordGift($this->ada, 99_900, giftDate: '2020-01-01');
        $onFile->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'G-1']);

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,G-1,100,3/15/2024\nC-1001,G-1,200,3/15/2024\n");

        expect(importRows($run))->toBe([
            2 => ['match', "Already on file as gift {$onFile->id}, with the same legacy ID."],
            3 => ['match', "Already on file as gift {$onFile->id}, with the same legacy ID."],
        ]);

        // A legacy ID that is on file is never imported twice, whatever is chosen for a row that matches.
        expect(runImport($run, DuplicatePolicy::CreateNew)->only(['created_count', 'skipped_count']))->toBe(['created_count' => 0, 'skipped_count' => 2])
            ->and(Gift::query()->count())->toBe(1);
    });

    it('finds the gift on file by its donor, its date, and what its rows come to', function (DuplicatePolicy $policy, array $done, int $gifts) {
        $onFile = recordGift($this->ada, 30_000, giftDate: '2024-03-15');

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,G-9,100,3/15/2024\nC-1001,G-9,200,3/15/2024\n");

        expect(importRows($run))->toBe([
            2 => ['match', "Already on file as gift {$onFile->id}: \$300.00 from Ada Lovelace on 3/15/2024."],
            3 => ['match', "Already on file as gift {$onFile->id}: \$300.00 from Ada Lovelace on 3/15/2024."],
        ])
            ->and($run->rows()->pluck('gift_id')->all())->toBe([$onFile->id, $onFile->id]);

        expect(runImport($run, $policy)->only(['created_count', 'skipped_count']))->toBe($done)
            ->and(Gift::query()->count())->toBe($gifts)
            // Either way the ID now names one gift, so the file is safe to upload again.
            ->and(entryKnownAs('G-9')->amount_cents)->toBe(30_000);
    })->with([
        'passed over' => [DuplicatePolicy::Skip, ['created_count' => 0, 'skipped_count' => 2], 1],
        'recorded beside it' => [DuplicatePolicy::CreateNew, ['created_count' => 2, 'skipped_count' => 0], 2],
    ]);

    it('does not take a gift on file for one of the rows of a larger gift', function () {
        recordGift($this->ada, 10_000, giftDate: '2024-03-15');

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,G-9,100,3/15/2024\nC-1001,G-9,200,3/15/2024\n");

        expect(importRows($run))->toBe([2 => ['new', null], 3 => ['new', null]])
            ->and($run->rows()->pluck('gift_id')->all())->toBe([null, null]);

        runImport($run);

        expect(Gift::query()->orderBy('id')->pluck('amount_cents')->all())->toBe([10_000, 30_000]);
    });

    it('creates nothing when the same file is imported again', function () {
        $csv = "Donor ID,Gift ID,Amount,Date,Fund\nC-1001,G-1,100,3/15/2024,Building Fund\nC-1001,G-1,200,3/15/2024,\n";

        runImport(checkImport(ImportType::Gifts, $csv));
        $again = runImport(checkImport(ImportType::Gifts, $csv));

        expect($again->only(['created_count', 'skipped_count']))->toBe(['created_count' => 0, 'skipped_count' => 2])
            ->and(Gift::query()->pluck('amount_cents')->all())->toBe([30_000]);
    });

    it('records nothing for any row of a gift that a rule of the ledger refuses', function () {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,G-1,100,3/15/2024\nC-1001,G-1,200,3/15/2024\nC-1001,G-2,5,3/15/2024\n");

        Gift::creating(function (Gift $gift): void {
            if ($gift->amount_cents === 30_000) {
                throw new InvariantViolationException('The books for March 2024 are closed.');
            }
        });

        $run = runImport($run);

        expect(importRows($run))->toBe([
            2 => ['failed', 'The books for March 2024 are closed.'],
            3 => ['failed', 'The books for March 2024 are closed.'],
            4 => ['created', 'Recorded as gift '.entryKnownAs('G-2')->id.' from Ada Lovelace.'],
        ])
            ->and($run->only(['status', 'created_count', 'failed_count']))->toBe(['status' => ImportRunStatus::Finished, 'created_count' => 1, 'failed_count' => 2])
            ->and(Gift::query()->pluck('amount_cents')->all())->toBe([500]);
    });

    it('leaves a gift out when one of its rows was set aside after the check', function () {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date\nC-1001,G-1,100,3/15/2024\nC-1001,G-1,200,3/15/2024\n");

        // Two workers that check the rows of one gift at once may each miss the other's. The import looks again.
        ImportRunRow::query()->where('import_run_id', $run->id)->where('row_number', 3)->update(['status' => ImportRowStatus::Issue, 'message' => 'Set aside.']);

        $run = runImport($run->refresh());

        expect(importRows($run))->toBe([
            2 => ['failed', 'Row 3, another part of this gift, was not imported, so this part was not either.'],
            3 => ['issue', 'Set aside.'],
        ])
            ->and(Gift::query()->count())->toBe(0);
    });
});

describe('a refund', function () {
    it('records a row with a negative amount as a reversal of the gift it names', function () {
        $gift = recordGift($this->ada, 10_000, giftDate: '2024-03-15', designations: [new DesignationData($this->building)]);
        $gift->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'G-1']);
        $importer = User::factory()->create();

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of,Memo\n,R-1,-40.00,4/1/2024,G-1,Double charged\n", by: $importer);

        expect(importRows($run))->toBe([2 => ['new', null]])
            ->and($run->rows()->sole()->constituent_id)->toBe($this->ada->id)
            ->and(Gift::query()->count())->toBe(1);

        $run = runImport($run);
        $refund = entryKnownAs('R-1');

        expect($refund->only(['entry_type', 'reverses_gift_id', 'reversal_reason', 'donor_id', 'amount_cents', 'memo', 'created_by']))->toBe([
            'entry_type' => GiftEntryType::Reversal,
            'reverses_gift_id' => $gift->id,
            'reversal_reason' => ReversalReason::Refund,
            'donor_id' => $this->ada->id,
            'amount_cents' => -4_000,
            'memo' => 'Double charged',
            'created_by' => $importer->id,
        ])
            ->and($refund->gift_date->toDateString())->toBe('2024-04-01')
            ->and(designationsOf($refund))->toBe(['Building Fund' => -4_000])
            ->and($gift->refresh()->standingCents())->toBe(6_000)
            ->and(importRows($run))->toBe([2 => ['created', "Recorded as gift {$refund->id}: a refund of \$40.00 against gift {$gift->id}."]])
            ->and($run->rows()->sole()->gift_id)->toBe($refund->id);
    });

    it('refunds a gift that is on an earlier row of the same file, so that the file nets out to the cent', function () {
        $run = checkImport(ImportType::Gifts, <<<'CSV'
            Donor ID,Gift ID,Amount,Date,Fund,Refund Of
            C-1001,G-1,100.00,3/15/2024,Building Fund,
            C-1001,G-1,50.10,3/15/2024,,
            ,R-1,(30.05),3/20/2024,,G-1
            ,R-2,-120.05,3/21/2024,,G-1
            C-1001,G-2,19.99,3/22/2024,,
            CSV);

        expect(array_column(importRows($run), 0))->toBe(['new', 'new', 'new', 'new', 'new']);

        $run = runImport($run);

        expect($run->only(['created_count', 'failed_count']))->toBe(['created_count' => 5, 'failed_count' => 0])
            ->and(Gift::query()->posted()->orderBy('id')->pluck('amount_cents')->all())->toBe([15_010, -3_005, -12_005, 1_999])
            ->and((int) Gift::query()->posted()->sum('amount_cents'))->toBe(1_999)
            ->and(entryKnownAs('G-1')->standingCents())->toBe(0)
            // What was refunded leaves each fund in the share it took of the gift, and nothing is left in either.
            ->and((int) $this->building->designations()->sum('amount_cents'))->toBe(0);
    });

    it('sets a refund aside when the gift it names cannot be refunded here', function (string $rows, int $row, string $issue) {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\n{$rows}\n");

        expect(importRows($run)[$row])->toBe(['issue', $issue]);
    })->with([
        'a gift that is nowhere' => [
            ',R-1,-40,4/1/2024,G-404', 2,
            'No gift has the legacy ID "G-404". A refund comes after the gift it refunds: on a later row of the same file, or once that gift is on file.',
        ],
        'a gift on a later row' => [
            ",R-1,-40,4/1/2024,G-1\nC-1001,G-1,100,3/15/2024,", 2,
            'No gift has the legacy ID "G-1". A refund comes after the gift it refunds: on a later row of the same file, or once that gift is on file.',
        ],
        'a gift whose row has a problem' => [
            "C-9999,G-1,100,3/15/2024,\n,R-1,-40,4/1/2024,G-1", 3,
            'The gift this refunds, "G-1", is on row 2, and that row has a problem. This refund can be imported once that gift is.',
        ],
        'another refund' => [
            "C-1001,G-1,100,3/15/2024,\n,R-1,-40,4/1/2024,G-1\n,R-2,-10,4/2/2024,R-1", 4,
            '"R-1" is the refund on row 3, and not a gift. A refund names the gift it refunds.',
        ],
        'itself' => [
            "C-1001,G-1,100,3/15/2024,\n,G-1,-40,4/1/2024,G-1", 3,
            'A refund needs an ID of its own, apart from the ID of the gift it refunds.',
        ],
        'an amount that is not negative' => [
            "C-1001,G-1,100,3/15/2024,\n,R-1,40,4/1/2024,G-1", 3,
            'This row names a gift it refunds, and its amount is not negative. Write the amount of a refund with a minus sign.',
        ],
        'no date' => [
            "C-1001,G-1,100,3/15/2024,\n,R-1,-40,,G-1", 3,
            'This row has no gift date.',
        ],
    ]);

    it('sets aside a refund and a gift that share an ID', function () {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\nC-1001,G-1,100,3/15/2024,\nC-1001,G-2,60,3/15/2024,\n,G-2,-40,4/1/2024,G-1\n");

        expect(importRows($run))->toBe([
            2 => ['new', null],
            3 => ['issue', 'Row 4, another part of this gift, has a problem. The parts of a gift are imported together, so this one is held back.'],
            4 => ['issue', 'Gift ID "G-2" is also on row 3. A refund needs an ID of its own, apart from the gift\'s and from any other refund\'s.'],
        ]);
    });

    it('finds a refund that is already on file', function (string $row, DuplicatePolicy $policy, ?string $found, int $entries) {
        $gift = recordGift($this->ada, 10_000, giftDate: '2024-03-15');
        $gift->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'G-1']);
        $refund = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2024-04-01');

        if (str_contains($row, 'R-1')) {
            $refund->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'R-1']);
        }

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\n{$row}\n");

        expect(importRows($run)[2][1])->toBe($found === null ? null : str_replace([':refund', ':gift'], [(string) $refund->id, (string) $gift->id], $found));

        runImport($run, $policy);

        expect(Gift::query()->count())->toBe($entries);
    })->with([
        'by its legacy ID' => [',R-1,-40,4/1/2024,G-1', DuplicatePolicy::CreateNew, 'Already on file as gift :refund, with the same legacy ID.', 2],
        'by its legacy ID, whatever else the row says' => [',R-1,-15,5/5/2024,G-1', DuplicatePolicy::CreateNew, 'Already on file as gift :refund, with the same legacy ID.', 2],
        'by its gift, date, and amount' => [',R-7,-40,4/1/2024,G-1', DuplicatePolicy::Skip, 'Already on file as a refund: $40.00 against gift :gift on 4/1/2024.', 2],
        'by its gift, date, and amount, and recorded beside it when that is chosen' => [',R-7,-40,4/1/2024,G-1', DuplicatePolicy::CreateNew, 'Already on file as a refund: $40.00 against gift :gift on 4/1/2024.', 3],
        'not when the date is another' => [',R-7,-40,4/2/2024,G-1', DuplicatePolicy::Skip, null, 3],
        'not when the amount is another' => [',R-7,-10,4/1/2024,G-1', DuplicatePolicy::Skip, null, 3],
    ]);

    it('takes a refund on file without an ID for one row only, when a file numbers its refunds apart', function () {
        $gift = recordGift($this->ada, 10_000, giftDate: '2024-03-15');
        $gift->externalReferences()->create(['source' => 'legacy_import', 'external_id' => 'G-1']);
        $refund = app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 2_500, '2024-04-01');

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\n,R-1,-25,4/1/2024,G-1\n,R-2,-25,4/1/2024,G-1\n");

        expect(array_column(importRows($run), 0))->toBe(['match', 'new'])
            ->and($run->rows()->orderBy('row_number')->pluck('gift_id')->all())->toBe([$refund->id, null]);

        $run = runImport($run);

        expect(array_column(importRows($run), 0))->toBe(['skipped', 'created'])
            ->and($refund->externalReferences()->pluck('external_id')->all())->toBe(['R-1'])
            ->and((int) Gift::query()->posted()->sum('amount_cents'))->toBe(5_000);
    });

    it('leaves out a refund of more than is left of the gift, in the ledger\'s own words', function () {
        $run = runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\nC-1001,G-1,100,3/15/2024,\n,R-1,-60,4/1/2024,G-1\n,R-2,-60,4/2/2024,G-1\n"));
        $gift = entryKnownAs('G-1');

        expect($run->only(['created_count', 'failed_count']))->toBe(['created_count' => 2, 'failed_count' => 1])
            ->and(importRows($run)[4])->toBe(['failed', "Gift {$gift->id} cannot be reversed by 60.00 USD: only 40.00 USD of it remains."])
            ->and($gift->standingCents())->toBe(4_000);
    });

    it('says so when the gift a refund names was not imported', function () {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\nC-1001,G-1,100,3/15/2024,\n,R-1,-60,4/1/2024,G-1\n");

        Gift::creating(function (Gift $gift): void {
            if ($gift->amount_cents === 10_000) {
                throw new InvariantViolationException('The books for March 2024 are closed.');
            }
        });

        expect(importRows(runImport($run)))->toBe([
            2 => ['failed', 'The books for March 2024 are closed.'],
            3 => ['failed', 'The gift this refunds, "G-1", was not imported, so this refund was not either.'],
        ])
            ->and(Gift::query()->count())->toBe(0);
    });
});

it('raises one event for each entry in the ledger, as any gift or refund does', function () {
    $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Refund Of\nC-1001,G-1,100,3/15/2024,\nC-1001,G-1,50,3/15/2024,\n,R-1,-30,4/1/2024,G-1\n");

    $raised = [];
    Event::listen(DomainEvent::class, function (DomainEvent $event) use (&$raised): void {
        $raised[] = [$event->type(), $event->payload()['amount_cents'] ?? null];
    });

    runImport($run);

    // A gift of two rows is one entry, and is posted once.
    expect($raised)->toBe([[DomainEventType::GiftPosted, 15_000], [DomainEventType::GiftReversed, -3_000]]);
});

describe('recognition', function () {
    beforeEach(function () {
        $this->grace = importedDonor('C-1002', attributes: ['first_name' => 'Grace', 'last_name' => 'Hopper']);
    });

    it('gives the constituent a row names a soft credit', function (string $row, string $type, int $cents) {
        runImport(checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Soft Credit ID,Soft Credit Amount,Soft Credit Type\n{$row}\n"));

        $credit = entryKnownAs('G-1')->softCredits()->sole();

        expect([$credit->constituent_id, $credit->type->value, $credit->amount_cents])->toBe([$this->grace->id, $type, $cents])
            // Recognition is never revenue: the gift is Ada's alone.
            ->and(entryKnownAs('G-1')->donor_id)->toBe($this->ada->id);
    })->with([
        'for the row\'s amount when it gives none' => ['C-1001,G-1,100,3/15/2024,C-1002,,', 'other', 10_000],
        'for the amount it gives' => ['C-1001,G-1,100,3/15/2024,C-1002,25.50,', 'other', 2_550],
        'of the kind it gives' => ['C-1001,G-1,100,3/15/2024,C-1002,,Employer Match', 'employer_match', 10_000],
        'of a kind by another name' => ['C-1001,G-1,100,3/15/2024,C-1002,,Spouse', 'household_member', 10_000],
    ]);

    it('adds up what the rows of one gift credit a constituent, and credits each constituent they name', function () {
        $howard = importedDonor('C-1003', attributes: ['first_name' => 'Howard', 'last_name' => 'Aiken']);

        runImport(checkImport(ImportType::Gifts, <<<'CSV'
            Donor ID,Gift ID,Amount,Date,Soft Credit ID,Soft Credit Amount,Soft Credit Type
            C-1001,G-1,100,3/15/2024,C-1002,,Solicitor
            C-1001,G-1,50,3/15/2024,C-1002,20,Solicitor
            C-1001,G-1,25,3/15/2024,C-1003,,
            CSV));

        expect(entryKnownAs('G-1')->softCredits()->orderBy('id')->get()->map(fn ($credit): array => [$credit->constituent_id, $credit->type->value, $credit->amount_cents])->all())->toBe([
            [$this->grace->id, 'solicitor', 12_000],
            [$howard->id, 'other', 2_500],
        ]);
    });

    it('sets aside a row whose soft credit cannot be given', function (string $row, string $issue) {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Soft Credit ID,Soft Credit Amount,Soft Credit Type\n{$row}\n");

        expect(importRows($run))->toBe([2 => ['issue', $issue]]);
    })->with([
        'to no one on file' => ['C-1001,G-1,100,3/15/2024,C-9999,,', 'No constituent has the legacy ID "C-9999", whom this row gives a soft credit. Import constituents first, or correct the ID.'],
        'to the donor' => ['C-1001,G-1,100,3/15/2024,C-1001,,', 'A donor cannot be soft-credited on their own gift.'],
        'for more than the row' => ['C-1001,G-1,100,3/15/2024,C-1002,100.01,', 'The soft credit must be more than zero and no more than the amount.'],
        'for nothing' => ['C-1001,G-1,100,3/15/2024,C-1002,0,', 'The soft credit must be more than zero and no more than the amount.'],
        'for an amount that is not one' => ['C-1001,G-1,100,3/15/2024,C-1002,half,', '"half" is not an amount.'],
        'with an amount and no one to credit' => ['C-1001,G-1,100,3/15/2024,,50,', 'This row gives a soft credit amount and does not say whom it credits. Give the constituent\'s legacy ID.'],
        'of a kind that is not one' => [
            'C-1001,G-1,100,3/15/2024,C-1002,,Bystander',
            '"Bystander" is not a kind of soft credit DonorOS knows. Use DAF advisor, employer match, household member, peer-to-peer fundraiser, tribute, solicitor, or other.',
        ],
    ]);

    it('says so when the constituent a gift credits is gone by the time it is imported', function () {
        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Soft Credit ID\nC-1001,G-1,100,3/15/2024,C-1002\n");

        $this->grace->externalReferences()->delete();

        expect(importRows(runImport($run)))->toBe([2 => ['failed', 'No constituent has the legacy ID "C-1002", whom this row gives a soft credit. Check the file again.']])
            ->and(Gift::query()->count())->toBe(0);
    });

    it('keeps a gift anonymous when its row says so, and leaves the donor\'s own wish to decide when it does not', function () {
        importedDonor('C-1004', attributes: ['anonymous_donor' => true]);

        $run = checkImport(ImportType::Gifts, "Donor ID,Gift ID,Amount,Date,Anonymous\nC-1001,G-1,100,3/15/2024,Yes\nC-1001,G-2,100,3/16/2024,No\nC-1001,G-3,100,3/17/2024,\nC-1004,G-4,100,3/18/2024,\nC-1001,G-5,100,3/19/2024,perhaps\n");

        expect(importRows($run)[6])->toBe(['issue', '"perhaps" under Anonymous is not yes or no.']);

        runImport($run);

        expect(array_map(fn (string $id): bool => entryKnownAs($id)->is_anonymous, ['G-1', 'G-2', 'G-3', 'G-4']))->toBe([true, false, false, true]);
    });
});

describe('in a migration', function () {
    /**
     * What the other system holds: a gift split between two funds, a part
     * refund of it, a gift that credits a second person, and a note.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    function ledgerToMigrate(): array
    {
        return [
            ImportType::Funds->value => [
                ['legacy_id' => 'F-1', 'name' => 'Capital Fund'],
                ['legacy_id' => 'F-2', 'name' => 'Scholarships'],
            ],
            ImportType::Constituents->value => [
                ['legacy_id' => 'N-1', 'first_name' => 'Mary', 'last_name' => 'Somerville', 'email' => 'mary@example.org', 'other_emails' => 'mary@work.example'],
                ['legacy_id' => 'N-2', 'first_name' => 'Caroline', 'last_name' => 'Herschel'],
            ],
            ImportType::Gifts->value => [
                ['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '1000.00', 'gift_date' => '2024-03-15', 'fund_legacy_id' => 'F-1'],
                ['legacy_gift_id' => 'G-1', 'constituent_legacy_id' => 'N-1', 'amount' => '250.07', 'gift_date' => '2024-03-15', 'fund_legacy_id' => 'F-2'],
                ['legacy_gift_id' => 'R-1', 'amount' => '-125.07', 'gift_date' => '2024-04-01', 'refund_of_legacy_gift_id' => 'G-1'],
                ['legacy_gift_id' => 'G-2', 'constituent_legacy_id' => 'N-2', 'amount' => '75.50', 'gift_date' => '2024-04-02', 'fund_legacy_id' => 'F-2', 'soft_credit_legacy_id' => 'N-1', 'soft_credit_type' => 'solicitor', 'anonymous' => 'yes'],
            ],
            ImportType::Notes->value => [
                ['legacy_id' => 'T-1', 'constituent_legacy_id' => 'N-1', 'occurred_on' => '2024-03-16', 'type' => 'call', 'body' => 'Called to thank her for the gala table.'],
            ],
        ];
    }

    /**
     * The kinds of record that ledger is made of, in the order they are imported.
     *
     * @return list<ImportType>
     */
    function kindsOfLedger(): array
    {
        return [ImportType::Funds, ImportType::Constituents, ImportType::Gifts, ImportType::Notes];
    }

    it('checks a ledger that names records still to come, and writes to none', function () {
        FakeImportSource::install(ledgerToMigrate());
        $admin = User::factory()->create();

        $written = RecordsWrites::during(fn () => $this->migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, kindsOfLedger(), startedBy: $admin));
        $tables = array_values(array_unique($written));
        sort($tables);

        $report = app(ImportMigrationReportService::class)->report($this->migration->refresh());

        expect($this->migration->status)->toBe(ImportMigrationStatus::Ready)
            ->and($tables)->toBe(['import_migrations', 'import_run_row_keys', 'import_run_rows', 'import_runs'])
            ->and([$report->importable, $report->issues, $report->moreContactDetails])->toBe([9, 0, 1])
            // The gifts to import, less the refund: $1,250.07 - $125.07 + $75.50.
            ->and($report->runs[2]->amountCents)->toBe(120_050)
            ->and([Constituent::query()->count(), Gift::query()->count(), Interaction::query()->count()])->toBe([1, 0, 0]);
    });

    it('brings the ledger over to the cent, in order, and creates nothing a second time', function () {
        FakeImportSource::install(ledgerToMigrate());
        $start = fn (): ImportMigration => app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, kindsOfLedger(), startedBy: User::factory()->create());

        $migration = app(ConfirmImportMigrationAction::class)->handle($start())->refresh();

        $source = 'legacy_import:northwind';
        $gift = entryKnownAs('G-1', $source);
        $mary = $gift->donor;

        expect($migration->status)->toBe(ImportMigrationStatus::Finished)
            ->and($migration->runs->map(fn (ImportRun $run): string => "{$run->type->value}: {$run->created_count}")->all())
            ->toBe(['funds: 2', 'constituents: 2', 'gifts: 4', 'notes: 1'])
            ->and($mary->display_name)->toBe('Mary Somerville')
            ->and(designationsOf($gift))->toBe(['Capital Fund' => 100_000, 'Scholarships' => 25_007])
            ->and(designationsOf(entryKnownAs('R-1', $source)))->toBe(['Capital Fund' => -10_005, 'Scholarships' => -2_502])
            ->and($gift->standingCents())->toBe(112_500)
            ->and(entryKnownAs('G-2', $source)->only(['amount_cents', 'is_anonymous']))->toBe(['amount_cents' => 7_550, 'is_anonymous' => true])
            ->and(entryKnownAs('G-2', $source)->softCredits()->sole()->only(['constituent_id', 'amount_cents']))->toBe(['constituent_id' => $mary->id, 'amount_cents' => 7_550])
            ->and((int) Gift::query()->posted()->sum('amount_cents'))->toBe(120_050)
            ->and(Interaction::query()->sole()->only(['constituent_id', 'body']))->toBe(['constituent_id' => $mary->id, 'body' => 'Called to thank her for the gala table.'])
            // One email address is kept for a constituent. The other stays where it was.
            ->and($mary->emailAddresses()->pluck('email')->all())->toBe(['mary@example.org']);

        $again = app(ConfirmImportMigrationAction::class)->handle($start())->refresh();

        expect($again->runs->map(fn (ImportRun $run): string => "{$run->type->value}: {$run->created_count} created, {$run->skipped_count} skipped")->all())
            ->toBe(['funds: 0 created, 2 skipped', 'constituents: 0 created, 2 skipped', 'gifts: 0 created, 4 skipped', 'notes: 0 created, 1 skipped'])
            ->and([Gift::query()->count(), Interaction::query()->count()])->toBe([3, 1]);
    });

    it('sets aside a refund with no ID of its own', function () {
        $records = ledgerToMigrate();
        unset($records[ImportType::Gifts->value][2]['legacy_gift_id']);
        FakeImportSource::install($records);

        $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, kindsOfLedger(), startedBy: User::factory()->create());

        expect(importRows($migration->runs()->where('type', ImportType::Gifts)->sole())[3])->toBe([
            'issue',
            'This refund has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.',
        ]);
    });

    it('notes a split gift that looks like one on file once, and brings it in beside it', function () {
        FakeImportSource::install(ledgerToMigrate());

        // Mary is on file under the ID she has in the other system, with a gift keyed by hand.
        $mary = importedDonor('N-1', attributes: ['first_name' => 'Mary', 'last_name' => 'Somerville'], source: 'legacy_import:northwind');
        $keyed = recordGift($mary, 125_007, giftDate: '2024-03-15');

        $migration = app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, kindsOfLedger(), startedBy: User::factory()->create());
        $gifts = $migration->runs()->where('type', ImportType::Gifts)->sole();

        expect(array_slice(importRows($gifts), 0, 2, true))->toBe([
            1 => ['new', "Looks like gift {$keyed->id}: \$1,250.07 from Mary Somerville on 3/15/2024. Comes in as a gift of its own."],
            2 => ['new', null],
        ])
            ->and(app(ImportMigrationReportService::class)->report($migration->refresh())->runs[2]->lookAlikes)->toBe(1);
    });
});
