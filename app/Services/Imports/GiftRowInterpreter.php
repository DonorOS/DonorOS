<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\ImportRun;
use App\Services\Imports\Data\ParsedRow;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;

/**
 * Reads one row of a gift file: the amount, the date, how it was paid, and
 * where it goes. Who gave it is found afterwards, by `ImportMatcher`.
 */
final class GiftRowInterpreter
{
    private const int CHECK_NUMBER_LIMIT = 32;

    private const int LEGACY_ID_LIMIT = 255;

    /**
     * @var array<string, int>|null The id of each fund, by its name, code, and GL code as they are compared.
     */
    private ?array $funds = null;

    /**
     * @var array<string, int>|null
     */
    private ?array $campaigns = null;

    /**
     * @var array<string, true> The names, as they are compared, that more than one campaign goes by.
     */
    private array $sharedCampaignNames = [];

    public function __construct(
        private readonly ImportValueParser $parser,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field. Blank is an empty string.
     */
    public function interpret(array $fields, ImportRun $run): ParsedRow
    {
        $issues = [];
        $field = fn (string $key): ?string => ($fields[$key] ?? '') === '' ? null : $fields[$key];

        $amountCents = $this->amount($field('amount'), $issues);
        $method = $this->paymentMethod($field('payment_method'), $run, $issues);
        $memo = $field('memo');
        $description = $field('asset_description') ?? ($method?->isNonCash() === true ? $memo : null);

        if ($method?->isNonCash() === true && $description === null) {
            $issues[] = 'A stock or in-kind gift needs a description of what was given.';
        }

        $benefitCents = $this->within($field('fair_market_value'), $amountCents, 'The value of benefits must be between zero and the amount.', $issues) ?? 0;
        $deductibleCents = $this->within(
            $field('tax_deductible'),
            $amountCents === null ? null : $amountCents - $benefitCents,
            'The tax-deductible amount must be between zero and the amount less the value of benefits.',
            $issues,
        );

        $email = $field('email');

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $issues[] = "\"{$email}\" is not an email address.";
        }

        if (mb_strlen((string) $field('check_number')) > self::CHECK_NUMBER_LIMIT) {
            $issues[] = 'The check or reference number can be at most '.self::CHECK_NUMBER_LIMIT.' characters.';
        }

        if (mb_strlen((string) $field('legacy_gift_id')) > self::LEGACY_ID_LIMIT) {
            $issues[] = 'The gift\'s legacy ID can be at most '.self::LEGACY_ID_LIMIT.' characters.';
        }

        // A fund or campaign named by the ID it had before is found by that ID, when the check knows where the run's IDs are kept.
        $fundLegacyId = $field('fund_legacy_id');
        $campaignLegacyId = $field('campaign_legacy_id');

        if (mb_strlen((string) $fundLegacyId) > self::LEGACY_ID_LIMIT || mb_strlen((string) $campaignLegacyId) > self::LEGACY_ID_LIMIT) {
            $issues[] = 'A fund\'s or campaign\'s legacy ID can be at most '.self::LEGACY_ID_LIMIT.' characters.';
        }

        return new ParsedRow([
            'constituent_legacy_id' => $field('constituent_legacy_id'),
            'email' => $email === null ? null : mb_strtolower($email),
            'first_name' => $field('first_name'),
            'last_name' => $field('last_name'),
            'legacy_gift_id' => $field('legacy_gift_id'),
            'amount_cents' => $amountCents,
            'gift_date' => $this->date($field('gift_date'), $run, $issues),
            'payment_method' => $method?->value,
            'check_number' => $field('check_number'),
            'fund_legacy_id' => $fundLegacyId,
            'fund_id' => $fundLegacyId === null ? $this->fund($field('fund'), $run, $issues) : null,
            'campaign_legacy_id' => $campaignLegacyId,
            'campaign_id' => $campaignLegacyId === null ? $this->campaign($field('campaign'), $issues) : null,
            'memo' => $memo,
            'asset_description' => $method?->isNonCash() === true ? $description : null,
            'fair_market_value_cents' => $benefitCents,
            'tax_deductible_cents' => $deductibleCents,
            'acknowledged' => $this->acknowledged($field('acknowledged'), $run, $issues),
        ], $issues);
    }

    /**
     * @param  list<string>  $issues
     */
    private function amount(?string $value, array &$issues): ?int
    {
        if ($value === null) {
            $issues[] = 'This row has no amount.';

            return null;
        }

        $cents = $this->parser->money($value);

        if ($cents === null) {
            $issues[] = "\"{$value}\" is not an amount.";
        } elseif ($cents <= 0) {
            $issues[] = 'The amount must be more than zero. Record a refund as a reversal once the gift is imported.';

            return null;
        }

        return $cents;
    }

    /**
     * An optional amount between zero and a limit.
     *
     * @param  list<string>  $issues
     */
    private function within(?string $value, ?int $limitCents, string $rule, array &$issues): ?int
    {
        if ($value === null) {
            return null;
        }

        $cents = $this->parser->money($value);

        if ($cents === null) {
            $issues[] = "\"{$value}\" is not an amount.";

            return null;
        }

        if ($limitCents !== null && ($cents < 0 || $cents > $limitCents)) {
            $issues[] = $rule;

            return null;
        }

        return $cents;
    }

    /**
     * @param  list<string>  $issues
     */
    private function date(?string $value, ImportRun $run, array &$issues): ?string
    {
        if ($value === null) {
            $issues[] = 'This row has no gift date.';

            return null;
        }

        $date = $this->parser->date($value, $run->dateOrder());

        if ($date === null) {
            $issues[] = "\"{$value}\" is not a date DonorOS can read. Write it as 3/15/2024 or 2024-03-15.";
        } elseif ($date > CarbonImmutable::now()->toDateString()) {
            $issues[] = 'The gift date is in the future.';

            return null;
        }

        return $date;
    }

    /**
     * @param  list<string>  $issues
     */
    private function paymentMethod(?string $value, ImportRun $run, array &$issues): ?PaymentMethod
    {
        if ($value === null) {
            return PaymentMethod::tryFrom((string) ($run->options['default_payment_method'] ?? '')) ?? PaymentMethod::Other;
        }

        $method = $this->parser->paymentMethod($value);

        if ($method === null) {
            $issues[] = "\"{$value}\" is not a payment method DonorOS knows. Use check, cash, card, ACH, stock, DAF, in kind, or other.";
        }

        return $method;
    }

    /**
     * @param  list<string>  $issues
     */
    private function fund(?string $value, ImportRun $run, array &$issues): ?int
    {
        if ($value === null) {
            $default = $run->options['default_fund_id'] ?? $this->settings->current()->default_fund_id;

            if ($default === null) {
                $issues[] = 'This row names no fund, and no fund was chosen for rows that leave it blank.';
            }

            return $default === null ? null : (int) $default;
        }

        $this->funds ??= $this->index(Fund::query()->orderByRaw('archived_at is not null')->orderBy('id')->get(['id', 'name', 'code', 'gl_code'])->all(), ['name', 'code', 'gl_code']);
        $id = $this->funds[$this->parser->key($value)] ?? null;

        if ($id === null) {
            $issues[] = "No fund is named \"{$value}\". Add it under Campaigns & Funds, or correct the name.";
        }

        return $id;
    }

    /**
     * @param  list<string>  $issues
     */
    private function campaign(?string $value, array &$issues): ?int
    {
        if ($value === null) {
            return null;
        }

        $this->campaigns ??= $this->campaignIndex();
        $key = $this->parser->key($value);
        $id = $this->campaigns[$key] ?? null;

        if ($id === null) {
            $issues[] = "No campaign is named \"{$value}\". Add it under Campaigns & Funds, or correct the name.";
        } elseif (isset($this->sharedCampaignNames[$key])) {
            $issues[] = "More than one campaign is named \"{$value}\". Use the campaign's code or its legacy ID to say which.";

            return null;
        }

        return $id;
    }

    /**
     * @param  list<string>  $issues
     */
    private function acknowledged(?string $value, ImportRun $run, array &$issues): bool
    {
        if ($value === null) {
            return (bool) ($run->options['mark_acknowledged'] ?? false);
        }

        $answer = $this->parser->boolean($value);

        if ($answer === null) {
            $issues[] = "\"{$value}\" under Already acknowledged is not yes or no.";
        }

        return $answer ?? false;
    }

    /**
     * The id of each campaign under its name and its code. Campaigns may
     * share a name, so the names that more than one campaign in use goes
     * by, or more than one archived campaign where none is in use, are
     * noted: a row that gives one is not guessed at.
     *
     * @return array<string, int>
     */
    private function campaignIndex(): array
    {
        $campaigns = Campaign::query()->orderByRaw('archived_at is not null')->orderBy('id')->get(['id', 'name', 'code', 'archived_at']);
        $firstByName = [];

        foreach ($campaigns as $campaign) {
            $key = $this->parser->key($campaign->name);
            $first = $firstByName[$key] ??= $campaign;

            if ($first->isNot($campaign) && $first->isArchived() === $campaign->isArchived()) {
                $this->sharedCampaignNames[$key] = true;
            }
        }

        return $this->index($campaigns->all(), ['name', 'code']);
    }

    /**
     * The id of each record under every name it answers to. A record in use
     * comes before an archived one of the same name.
     *
     * @param  array<int, Fund|Campaign>  $records
     * @param  list<string>  $attributes
     * @return array<string, int>
     */
    private function index(array $records, array $attributes): array
    {
        $index = [];

        foreach ($attributes as $attribute) {
            foreach ($records as $record) {
                $key = $this->parser->key((string) $record->getAttribute($attribute));

                if ($key !== '') {
                    $index[$key] ??= (int) $record->id;
                }
            }
        }

        return $index;
    }
}
