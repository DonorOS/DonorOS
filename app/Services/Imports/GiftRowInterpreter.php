<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\PaymentMethod;
use App\Enums\SoftCreditType;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\ImportRun;
use App\Services\Imports\Data\ParsedRow;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;

/**
 * Reads one row of a gift file: the amount, the date, how it was paid, and
 * where it goes. Who gave it is found afterwards, by `ImportMatcher`.
 *
 * A row with a negative amount is a refund. It is read for its amount, its
 * date, and the gift it refunds, and for nothing a refund takes from that
 * gift: the donor, the payment method, and where the money went.
 */
final class GiftRowInterpreter
{
    private const int CHECK_NUMBER_LIMIT = 32;

    private const int LEGACY_ID_LIMIT = 255;

    /**
     * What a file may call each kind of soft credit, as the names are
     * compared, beside the kind's own name.
     */
    private const array SOFT_CREDIT_TYPES = [
        'daf' => SoftCreditType::DafAdvisor, 'donoradvisor' => SoftCreditType::DafAdvisor, 'advisor' => SoftCreditType::DafAdvisor,
        'employer' => SoftCreditType::EmployerMatch, 'match' => SoftCreditType::EmployerMatch, 'matchinggift' => SoftCreditType::EmployerMatch,
        'household' => SoftCreditType::HouseholdMember, 'spouse' => SoftCreditType::HouseholdMember, 'partner' => SoftCreditType::HouseholdMember,
        'family' => SoftCreditType::HouseholdMember,
        'peertopeer' => SoftCreditType::PeerToPeer, 'p2p' => SoftCreditType::PeerToPeer, 'fundraiser' => SoftCreditType::PeerToPeer,
        'honoree' => SoftCreditType::Tribute, 'memorial' => SoftCreditType::Tribute,
    ];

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
        // A code is looked for only beside an amount that was read as one.
        $this->currency($field('currency'), $amountCents === null ? null : $field('amount'), $issues);
        $refundOf = $field('refund_of_legacy_gift_id');

        if ($amountCents !== null && $amountCents < 0) {
            return $this->refund($field, $amountCents, $run, $issues);
        }

        if ($refundOf !== null) {
            $issues[] = 'This row names a gift it refunds, and its amount is not negative. Write the amount of a refund with a minus sign.';
        }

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

        $softCredit = $this->softCredit($field, $amountCents, $issues);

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
            'anonymous' => $this->flag($field('anonymous'), 'Anonymous', $issues),
            ...$softCredit,
            'refund_of_legacy_gift_id' => null,
        ], $issues);
    }

    /**
     * Whether the row is a refund: its amount is negative.
     *
     * @param  array<string, mixed>  $values
     */
    public function isRefund(array $values): bool
    {
        return is_int($values['amount_cents'] ?? null) && $values['amount_cents'] < 0;
    }

    /**
     * A refund. It gives the same values a gift does, and leaves blank
     * each one that it takes from the gift it refunds.
     *
     * @param  callable(string): ?string  $field
     * @param  list<string>  $issues
     */
    private function refund(callable $field, int $amountCents, ImportRun $run, array $issues): ParsedRow
    {
        $refundOf = $field('refund_of_legacy_gift_id');

        if ($refundOf === null) {
            $issues[] = 'A negative amount is a refund, and this row does not say which gift it refunds. Give that gift\'s legacy ID in a column matched to "Refund of: the gift\'s legacy ID".';
        } elseif ($refundOf === $field('legacy_gift_id')) {
            $issues[] = 'A refund needs an ID of its own, apart from the ID of the gift it refunds.';
        }

        if (mb_strlen((string) $refundOf) > self::LEGACY_ID_LIMIT || mb_strlen((string) $field('legacy_gift_id')) > self::LEGACY_ID_LIMIT) {
            $issues[] = 'A legacy ID can be at most '.self::LEGACY_ID_LIMIT.' characters.';
        }

        return new ParsedRow([
            'constituent_legacy_id' => null,
            'email' => null,
            'first_name' => null,
            'last_name' => null,
            'legacy_gift_id' => $field('legacy_gift_id'),
            'amount_cents' => $amountCents,
            'gift_date' => $this->date($field('gift_date'), $run, $issues),
            'payment_method' => null,
            'check_number' => null,
            'fund_legacy_id' => null,
            'fund_id' => null,
            'campaign_legacy_id' => null,
            'campaign_id' => null,
            'memo' => $field('memo'),
            'asset_description' => null,
            'fair_market_value_cents' => 0,
            'tax_deductible_cents' => null,
            'acknowledged' => false,
            'anonymous' => false,
            'soft_credit_legacy_id' => null,
            'soft_credit_type' => null,
            'soft_credit_cents' => null,
            'refund_of_legacy_gift_id' => $refundOf,
        ], $issues);
    }

    /**
     * The one constituent a row recognizes beside its donor, with the
     * amount when the row gives one. Without an amount the credit is the
     * row's own.
     *
     * @param  callable(string): ?string  $field
     * @param  list<string>  $issues
     * @return array{soft_credit_legacy_id: string|null, soft_credit_type: string|null, soft_credit_cents: int|null}
     */
    private function softCredit(callable $field, ?int $amountCents, array &$issues): array
    {
        $legacyId = $field('soft_credit_legacy_id');
        $amount = $field('soft_credit_amount');
        $type = $field('soft_credit_type');
        $none = ['soft_credit_legacy_id' => null, 'soft_credit_type' => null, 'soft_credit_cents' => null];

        if ($legacyId === null) {
            if ($amount !== null) {
                $issues[] = 'This row gives a soft credit amount and does not say whom it credits. Give the constituent\'s legacy ID.';
            }

            return $none;
        }

        if (mb_strlen($legacyId) > self::LEGACY_ID_LIMIT) {
            $issues[] = 'A legacy ID can be at most '.self::LEGACY_ID_LIMIT.' characters.';
        }

        $cents = $amount === null ? null : $this->parser->money($amount);

        if ($amount !== null && $cents === null) {
            $issues[] = "\"{$amount}\" is not an amount.";
        } elseif ($amount !== null && ! $this->inOurCurrency($amount, $issues)) {
            $cents = null;
        } elseif ($cents !== null && ($cents <= 0 || ($amountCents !== null && $cents > $amountCents))) {
            $issues[] = 'The soft credit must be more than zero and no more than the amount.';
            $cents = null;
        }

        $kind = SoftCreditType::Other;

        if ($type !== null) {
            $key = $this->parser->key($type);
            $kind = self::SOFT_CREDIT_TYPES[$key] ?? null;

            foreach ($kind === null ? SoftCreditType::cases() : [] as $case) {
                if (in_array($key, [$this->parser->key($case->value), $this->parser->key($case->getLabel())], true)) {
                    $kind = $case;
                }
            }

            if ($kind === null) {
                $issues[] = "\"{$type}\" is not a kind of soft credit DonorOS knows. Use DAF advisor, employer match, household member, peer-to-peer fundraiser, tribute, solicitor, or other.";
            }
        }

        return ['soft_credit_legacy_id' => $legacyId, 'soft_credit_type' => $kind?->value, 'soft_credit_cents' => $cents];
    }

    /**
     * @param  list<string>  $issues
     */
    private function flag(?string $value, string $label, array &$issues): bool
    {
        if ($value === null) {
            return false;
        }

        $answer = $this->parser->boolean($value);

        if ($answer === null) {
            $issues[] = "\"{$value}\" under {$label} is not yes or no.";
        }

        return $answer ?? false;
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
        } elseif ($cents === 0) {
            $issues[] = 'The amount cannot be zero.';

            return null;
        }

        return $cents;
    }

    /**
     * A gift is recorded in the organization's currency, and an import
     * converts nothing. A row that gives another, in a column of its own or
     * as a code or a sign beside its amount, is an issue.
     *
     * @param  list<string>  $issues
     */
    private function currency(?string $value, ?string $amount, array &$issues): void
    {
        $organizationCurrency = $this->settings->currency();
        $given = [];

        if ($value !== null) {
            if (preg_match('/^\s*[A-Za-z]{3}\s*$/', $value) === 1) {
                $given[] = mb_strtoupper(trim($value));
            } else {
                $issues[] = "\"{$value}\" is not a currency code. Write it as three letters, such as {$organizationCurrency}.";
            }
        }

        if ($amount !== null) {
            $given = [...$given, ...$this->parser->currenciesBeside($amount, $organizationCurrency)];
        }

        foreach (array_unique($given) as $currency) {
            if ($currency !== $organizationCurrency) {
                $issues[] = "This gift is in {$currency}, and DonorOS records your gifts in {$organizationCurrency}. An import converts no amount, so the row is left out.";
            }
        }
    }

    /**
     * Whether an amount beside the gift's own, such as a soft credit or the
     * value of a benefit, is in the organization's currency. One that names
     * another, by a code or a sign, is an issue: nothing is converted.
     *
     * @param  list<string>  $issues
     */
    private function inOurCurrency(string $amount, array &$issues): bool
    {
        $organizationCurrency = $this->settings->currency();
        $other = $this->parser->otherCurrencyBeside($amount, $organizationCurrency);

        if ($other !== null) {
            $issues[] = "\"{$amount}\" is in {$other}, and DonorOS records your gifts in {$organizationCurrency}. An import converts no amount.";
        }

        return $other === null;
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

        if (! $this->inOurCurrency($value, $issues)) {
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
