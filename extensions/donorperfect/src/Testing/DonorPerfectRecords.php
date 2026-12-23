<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Testing;

use RuntimeException;

/**
 * The records of a small, made-up nonprofit as DonorPerfect holds them: a
 * couple in one record, a foundation, gifts of each record type, and
 * contacts of a few kinds. A test reads them over the API, or from the files
 * DonorPerfect would export.
 */
final class DonorPerfectRecords
{
    /**
     * Stand in for DonorPerfect's API, holding these records.
     */
    public static function install(): FakeDonorPerfect
    {
        $fake = FakeDonorPerfect::install();

        foreach (self::tables() as $table => $records) {
            $fake->with($table, $records);
        }

        return $fake;
    }

    /**
     * @return array<string, list<array<string, string>>>
     */
    public static function tables(): array
    {
        return [
            'dpcodes' => [
                self::code('GL_CODE', 'FOOD', 'Food Pantry'),
                self::code('GL_CODE', 'FOOD19', 'Food Pantry', inactive: 'Y'),
                self::code('GL_CODE', 'GEN', 'General Operating'),
                self::code('CAMPAIGN', 'ANNUAL', 'Annual Fund', goal: '50000', starts: '1/1/2025', ends: '12/31/2025'),
                self::code('CAMPAIGN', 'CAPITAL', 'Building Campaign', goal: '0', inactive: 'Y'),
                self::code('SOLICIT_CODE', 'SPRING', 'Spring Appeal', goal: '10000'),
                self::code('SOLICIT_CODE', 'WEB', 'Website', goal: '2500.5'),
                self::code('SOLICIT_CODE', 'LUNCH', 'Fall Luncheon', inactive: 'Y'),
                self::code('GIFT_TYPE', 'CK', 'Check'),
                self::code('GIFT_TYPE', 'CC', 'Credit Card'),
                self::code('GIFT_TYPE', 'CA', 'Cash'),
                self::code('GIFT_TYPE', 'IK', 'In Kind'),
                self::code('GIFT_TYPE', 'PP', 'PayPal'),
                self::code('NOMAIL_REASON', 'BA', 'Bad Address'),
                self::code('NOMAIL_REASON', 'NM', 'No Mail Requested'),
                self::code('NOMAIL_REASON', 'NZ', 'No Zip Code'),
                self::code('ACTIVITY_CODE', 'PH', 'Phone Call'),
                self::code('ACTIVITY_CODE', 'MT', 'Meeting'),
                self::code('ACTIVITY_CODE', 'ML', 'Newsletter mailed'),
            ],
            'dp' => [
                self::donor([
                    'donor_id' => '1001', 'title' => 'Mr. and Mrs.', 'first_name' => 'Marcus and Elena', 'last_name' => 'Castellano', 'address' => '219 Oak Hill Drive', 'address2' => 'Unit 2',
                    'city' => 'Springfield', 'state' => 'OR', 'zip' => '97478', 'country' => 'US', 'email' => 'castellano@example.org; marcus@work.example', 'home_phone' => '(555) 012-3400', 'mobile_phone' => '(555) 012-3401',
                    'created_date' => '2/3/2012', 'modified_date' => '4/18/2024 9:05:11 AM', 'narrative' => 'Met the director at the 2012 open house.',
                ]),
                self::donor([
                    'donor_id' => '1002', 'org_rec' => 'Y', 'last_name' => 'Riverbend Community Foundation', 'address' => '1 Riverbend Plaza', 'city' => 'Eugene', 'state' => 'OR', 'zip' => '97401', 'country' => 'US',
                    'business_phone' => '(555) 014-0100', 'created_date' => '6/1/2015',
                ]),
                self::donor([
                    'donor_id' => '1003', 'title' => 'Ms.', 'first_name' => 'June', 'last_name' => 'Okafor', 'address' => '7 Alder Street', 'city' => 'Salem', 'state' => 'OR', 'zip' => '97301', 'country' => 'US',
                    'nomail' => 'Y', 'nomail_reason' => 'NM', 'created_date' => '9/9/2016',
                ]),
                self::donor([
                    'donor_id' => '1004', 'first_name' => 'Priya', 'last_name' => 'Natarajan', 'address' => '88 Old Mill Road', 'city' => 'Corvallis', 'state' => 'OR', 'zip' => '97330', 'country' => 'US',
                    'email' => 'priya@example.org', 'nomail' => 'Y', 'nomail_reason' => 'BA', 'created_date' => '3/14/2019',
                ]),
                self::donor([
                    'donor_id' => '1005', 'first_name' => 'Daniel', 'last_name' => 'Whitlock', 'address2' => '14 Mill Lane', 'city' => 'York', 'country' => 'UK',
                    'email' => 'not an address', 'no_email' => 'Y', 'nomail' => 'Y', 'nomail_reason' => 'NZ', 'created_date' => '10/2/2021',
                ]),
            ],
            'dpudf' => [
                ['donor_id' => '1003', 'deceased' => 'Y', 'shirt_size' => ''],
                ['donor_id' => '1004', 'deceased' => 'N', 'shirt_size' => 'M'],
            ],
            'dpgift' => [
                self::gift(['gift_id' => '2001', 'donor_id' => '1001', 'amount' => '1000', 'gift_date' => '3/15/2025', 'gift_type' => 'CK', 'reference' => '1042', 'gl_code' => 'FOOD', 'campaign' => 'ANNUAL', 'solicit_code' => 'SPRING', 'gift_narrative' => 'For the new freezer', 'rcpt_date' => '3/20/2025']),
                // A gift split between two funds, credited in full to someone else.
                self::gift(['gift_id' => '2002', 'record_type' => 'M', 'donor_id' => '1002', 'amount' => '250', 'gift_date' => '4/2/2025', 'gift_type' => 'CK', 'gl_code' => 'SEE_SPLIT', 'campaign' => 'SEE_SPLIT', 'solicit_code' => 'SEE_SPLIT']),
                self::gift(['gift_id' => '2003', 'donor_id' => '1002', 'amount' => '150.1', 'gift_date' => '4/2/2025', 'gift_type' => 'CK', 'reference' => '77', 'gl_code' => 'FOOD', 'campaign' => 'ANNUAL', 'split_gift' => 'Y', 'glink' => '2002']),
                self::gift(['gift_id' => '2004', 'donor_id' => '1002', 'amount' => '99.9', 'gift_date' => '4/2/2025', 'gift_type' => 'CK', 'reference' => '77', 'gl_code' => 'GEN', 'campaign' => 'ANNUAL', 'split_gift' => 'Y', 'glink' => '2002']),
                self::gift(['gift_id' => '2005', 'record_type' => 'S', 'donor_id' => '1003', 'amount' => '250', 'gift_date' => '4/2/2025', 'glink' => '2002']),
                // A pledge, and a payment toward it.
                self::gift(['gift_id' => '2006', 'record_type' => 'P', 'donor_id' => '1001', 'amount' => '1200', 'gift_date' => '1/5/2025', 'gl_code' => 'GEN']),
                self::gift(['gift_id' => '2007', 'donor_id' => '1001', 'amount' => '100', 'gift_date' => '2/5/2025', 'gift_type' => 'CC', 'reference' => 'ch_71', 'gl_code' => 'GEN', 'solicit_code' => 'WEB']),
                // A gift of $75.00 adjusted to $50.00: what it was, the gift as it stands, and the difference.
                self::gift(['gift_id' => '2008', 'record_type' => 'A', 'donor_id' => '1004', 'amount' => '75', 'gift_date' => '5/1/2025', 'gift_type' => 'PP', 'gl_code' => 'GEN', 'campaign' => 'ANNUAL', 'solicit_code' => 'WEB']),
                self::gift(['gift_id' => '2009', 'donor_id' => '1004', 'amount' => '50', 'gift_date' => '5/1/2025', 'gift_type' => 'PP', 'gl_code' => 'GEN', 'campaign' => 'ANNUAL', 'solicit_code' => 'WEB', 'alink' => '2008']),
                self::gift(['gift_id' => '2010', 'record_type' => 'H', 'donor_id' => '1004', 'amount' => '-25', 'gift_date' => '5/3/2025', 'gift_type' => 'PP', 'glink' => '2008']),
                self::gift(['gift_id' => '2011', 'donor_id' => '1004', 'amount' => '0', 'gift_date' => '5/4/2025', 'gl_code' => 'GEN']),
                self::gift(['gift_id' => '2012', 'donor_id' => '1002', 'amount' => '1250', 'gift_date' => '6/1/2025', 'gift_type' => 'IK', 'gl_code' => 'FOOD', 'gift_narrative' => 'Ten cases of canned goods', 'fmv' => '1250']),
                self::gift(['gift_id' => '2013', 'donor_id' => '1003', 'amount' => '75.5', 'gift_date' => '6/7/2025', 'gift_type' => 'CA', 'fmv' => '25']),
                self::gift(['gift_id' => '2014', 'record_type' => 'R', 'donor_id' => '1005', 'amount' => '40', 'gift_date' => '6/8/2025', 'gift_type' => 'CC']),
                // A credit to someone else for some of a gift, one to its own donor, and one for a gift that is gone.
                self::gift(['gift_id' => '2015', 'record_type' => 'S', 'donor_id' => '1004', 'amount' => '400', 'gift_date' => '3/15/2025', 'glink' => '2001']),
                self::gift(['gift_id' => '2016', 'record_type' => 'S', 'donor_id' => '1001', 'amount' => '1000', 'gift_date' => '3/15/2025', 'glink' => '2001']),
                self::gift(['gift_id' => '2017', 'record_type' => 'S', 'donor_id' => '1005', 'amount' => '10', 'gift_date' => '3/15/2025', 'glink' => '1999']),
            ],
            'dpgiftudf' => [
                ['gift_id' => '2013', 'anongift' => 'Y'],
            ],
            'dpcontact' => [
                self::contact(['contact_id' => '3001', 'donor_id' => '1001', 'activity_code' => 'PH', 'by_whom' => 'JLEE', 'contact_date' => '4/20/2025', 'comment' => "Thanked them for the freezer.\nThey would like a tour."]),
                self::contact(['contact_id' => '3002', 'donor_id' => '1002', 'activity_code' => 'MT', 'contact_date' => '5/6/2025', 'due_date' => '5/6/2025', 'completed_date' => '5/6/2025', 'comment' => 'Walked through the pantry.']),
                self::contact(['contact_id' => '3003', 'donor_id' => '1001', 'activity_code' => 'ML', 'contact_date' => '5/7/2025']),
                self::contact(['contact_id' => '3004', 'donor_id' => '1004', 'activity_code' => 'PH', 'contact_date' => '7/1/2025', 'due_date' => '7/15/2025', 'comment' => 'Call about the fall event.']),
            ],
        ];
    }

    /**
     * An empty folder for a test's files, named as the folder to read. It
     * goes when the tests end.
     */
    public static function folder(): string
    {
        $folder = sys_get_temp_dir().'/donoros-donorperfect-'.bin2hex(random_bytes(6));
        mkdir($folder, 0700);
        config(['donoros-donorperfect.export_path' => $folder]);

        register_shutdown_function(function () use ($folder): void {
            array_map(unlink(...), glob("{$folder}/*") ?: []);
            is_dir($folder) && rmdir($folder);
        });

        return $folder;
    }

    /**
     * Write the records as the files DonorPerfect exports: a file for each
     * table, amounts with a dollar sign and commas, and dates in full.
     *
     * @param  list<string>  $tables  The tables to export.
     */
    public static function export(string $folder, array $tables = ['dp', 'dpudf', 'dpgift', 'dpgiftudf', 'dpcontact', 'dpcodes']): void
    {
        foreach ($tables as $table) {
            self::write("{$folder}/{$table}.csv", self::tables()[$table]);
        }
    }

    /**
     * Write only gifts, with each donor's details and each code's
     * description beside them, as one exported gift file may hold them.
     *
     * @param  list<string>  $without  Columns to leave out.
     */
    public static function exportGiftsAlone(string $folder, array $without = []): void
    {
        $tables = self::tables();
        $donors = array_column($tables['dp'], null, 'donor_id');
        $deceased = array_column($tables['dpudf'], 'deceased', 'donor_id');
        $anonymous = array_column($tables['dpgiftudf'], 'anongift', 'gift_id');
        $meanings = [];

        foreach ($tables['dpcodes'] as $code) {
            $meanings[$code['field_name']][$code['code']] = $code['description'];
        }

        $rows = array_map(function (array $gift) use ($donors, $deceased, $anonymous, $meanings, $without): array {
            $donor = $donors[$gift['donor_id']];
            $row = [...$donor, 'deceased' => $deceased[$gift['donor_id']] ?? '', ...$gift, 'anongift' => $anonymous[$gift['gift_id']] ?? ''];

            foreach (['gl_code' => 'GL_CODE', 'campaign' => 'CAMPAIGN', 'solicit_code' => 'SOLICIT_CODE', 'gift_type' => 'GIFT_TYPE', 'nomail_reason' => 'NOMAIL_REASON'] as $column => $field) {
                $row["{$column}_descr"] = $meanings[$field][$row[$column]] ?? '';
            }

            return array_diff_key($row, array_flip($without));
        }, $tables['dpgift']);

        self::write("{$folder}/gifts.csv", $rows);
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    public static function write(string $path, array $rows): void
    {
        $file = fopen($path, 'wb') ?: throw new RuntimeException("Could not write [{$path}].");
        $columns = array_keys($rows[0] ?? []);
        fputcsv($file, array_map(strtoupper(...), $columns), escape: '');

        foreach ($rows as $row) {
            fputcsv($file, array_map(fn (string $column): string => self::exported($column, $row[$column] ?? ''), $columns), escape: '');
        }

        fclose($file);
    }

    /**
     * A value as an exported file writes it.
     */
    private static function exported(string $column, string $value): string
    {
        if (in_array($column, ['amount', 'fmv', 'goal'], true) && preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $part) === 1) {
            return $part[1].'$'.strrev(implode(',', str_split(strrev($part[2]), 3))).'.'.str_pad($part[3] ?? '', 2, '0');
        }

        if ($column === 'glink') {
            return $value === '' ? '0' : $value;
        }

        return preg_match('/^(\d+)\/(\d+)\/(\d{4})(?: .*)?$/', $value, $part) === 1 ? sprintf('%02d/%02d/%04d', $part[1], $part[2], $part[3]) : $value;
    }

    /**
     * @return array<string, string>
     */
    private static function code(string $field, string $code, string $description, string $inactive = 'N', string $goal = '', string $starts = '', string $ends = ''): array
    {
        return ['field_name' => $field, 'code' => $code, 'description' => $description, 'inactive' => $inactive, 'goal' => $goal, 'start_date' => $starts, 'end_date' => $ends];
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function donor(array $values): array
    {
        return [...array_fill_keys([
            'donor_id', 'org_rec', 'title', 'first_name', 'middle_name', 'last_name', 'suffix', 'opt_line', 'address', 'address2', 'city', 'state', 'zip', 'country', 'email',
            'home_phone', 'mobile_phone', 'business_phone', 'nomail', 'nomail_reason', 'no_email', 'narrative', 'created_date', 'modified_date',
        ], ''), 'org_rec' => 'N', 'nomail' => 'N', 'no_email' => 'N', ...$values];
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function gift(array $values): array
    {
        return [...array_fill_keys([
            'gift_id', 'donor_id', 'record_type', 'amount', 'gift_date', 'gift_type', 'reference', 'gl_code', 'campaign', 'solicit_code', 'gift_narrative', 'fmv', 'currency',
            'split_gift', 'glink', 'alink', 'plink', 'rcpt_date',
        ], ''), 'record_type' => 'G', 'split_gift' => 'N', 'currency' => 'USD', ...$values];
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function contact(array $values): array
    {
        return [...array_fill_keys(['contact_id', 'donor_id', 'activity_code', 'by_whom', 'contact_date', 'due_date', 'completed_date', 'comment'], ''), ...$values];
    }
}
