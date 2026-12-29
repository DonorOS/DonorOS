<?php

declare(strict_types=1);

namespace App\Services\Assistant\Drivers;

use App\Enums\AssistantStarter;
use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\PersonSaid;
use App\Services\Assistant\Data\TokenPrice;
use App\Services\Assistant\Data\TokenUsage;
use App\Services\Assistant\Data\ToolAnswered;
use App\Services\Assistant\Data\ToolCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What answers on a public demo, where nothing may leave. It asks no AI. A
 * question the panel offers is answered with the tool a model would use, on
 * the sample data, in words written here. Any other is told so.
 */
final readonly class DemoDriver implements AssistantDriver
{
    public const string PROVIDER = 'demo';

    /**
     * How many of a list an answer names.
     */
    private const int NAMED = 5;

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'DonorOS';
    }

    public function model(): string
    {
        return self::PROVIDER;
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function connectionSettings(): array
    {
        return [];
    }

    public function price(): ?TokenPrice
    {
        return null;
    }

    public function respond(ModelRequest $request): ModelReply
    {
        $question = array_last(array_filter($request->transcript, fn (object $entry): bool => $entry instanceof PersonSaid));
        $starter = array_find(AssistantStarter::cases(), fn (AssistantStarter $starter): bool => $starter->getLabel() === $question?->text);
        $last = array_last($request->transcript);

        if ($starter === null) {
            return $this->says('This demo answers the questions offered below, from its sample data. On an installation of your own, you can ask anything: DonorOS sends your question to the AI provider you choose.');
        }

        if ($last instanceof ToolAnswered) {
            $found = json_decode($last->content, true);

            return $this->says($last->isError || ! is_array($found)
                ? 'That record is no longer here. The demo may have been reset while you were looking.'
                : $this->answer($starter, $found));
        }

        return new ModelReply('', [new ToolCall('demo_'.Str::random(16), $starter->tool(), $this->arguments($starter, (int) $request->screen->recordId))], new TokenUsage);
    }

    private function says(string $text): ModelReply
    {
        return new ModelReply($text, [], new TokenUsage);
    }

    /**
     * @return array<string, mixed>
     */
    private function arguments(AssistantStarter $starter, int $recordId): array
    {
        return match ($starter) {
            AssistantStarter::AboutDonor, AssistantStarter::ThankDonor => ['donor_id' => $recordId],
            AssistantStarter::AboutGift => ['gift_id' => $recordId],
            AssistantStarter::AboutBatch => ['batch_id' => $recordId],
            AssistantStarter::LargestDonors => ['min_lifetime_cents' => 1],
            AssistantStarter::GiftsToAcknowledge => ['unacknowledged' => true],
            AssistantStarter::OpenBatches => ['status' => 'open'],
            default => [],
        };
    }

    /**
     * @param  array<array-key, mixed>  $found
     */
    private function answer(AssistantStarter $starter, array $found): string
    {
        $get = fn (string $key): string => (string) data_get($found, $key);

        return match ($starter) {
            AssistantStarter::WhoToReach => $this->list(
                'These could use a person first:',
                $this->rows($found, 'cues', fn (array $cue): bool => $cue['count'] > 0),
                fn (array $cue): string => "{$this->link($cue['sentence'], $cue['review_url'])}.",
                'Nobody is waiting on you just now.',
            ),
            AssistantStarter::GivingThisYear => implode(' ', array_filter([
                "You have raised **{$get('revenue.0.amount_formatted')}** from {$get('donors.gave')} donors this fiscal year, in {$get('gift_count')} gifts.",
                data_get($found, 'a_year_earlier') === null ? null : "By this day last year it was {$get('a_year_earlier.revenue.0.amount_formatted')}.",
                "{$get('donors.retained')} of last year's donors have given again, and {$get('donors.lapsed')} have not yet.",
            ])),
            AssistantStarter::CampaignProgress => $this->list(
                'Raised this fiscal year, by campaign:',
                $this->rows($found, 'by_campaign'),
                fn (array $row): string => "{$this->plain($row['campaign'] ?? 'No campaign')}: {$this->plain(data_get($row, 'raised.0.amount_formatted'))}",
                'No campaign has raised anything yet this fiscal year.',
            ),
            AssistantStarter::AboutDonor => $this->aboutDonor($found),
            AssistantStarter::ThankDonor => $this->thankDonor($found),
            AssistantStarter::LargestDonors => $this->list(
                'Your largest donors, by everything they have given:',
                $this->rows($found, 'donors'),
                fn (array $donor): string => "{$this->link($donor['name'], $donor['url'])}, {$donor['lifetime_giving_formatted']}",
                'Nobody has given yet.',
            ),
            AssistantStarter::AboutGift => match (true) {
                data_get($found, 'awaits_a_receipt') === true => "Yes. No receipt lists this gift of {$get('amount_formatted')} from {$this->link($get('donor.name'), $get('donor.url'))} yet. {$this->receiptRoute($get('a_receipt_would_go.by'))}",
                data_get($found, 'acknowledged') === true => "No. This gift of {$get('amount_formatted')} is already acknowledged.",
                default => "No. This entry is {$this->plain(str_replace('_', ' ', $get('ledger_status')))}, so there is nothing to receipt.",
            },
            AssistantStarter::GiftsToAcknowledge => $this->list(
                "{$get('total')} gifts have no receipt yet, {$get('sum_of_all_matching.0.amount_formatted')} in all. The latest:",
                $this->rows($found, 'gifts'),
                fn (array $gift): string => "{$this->link(data_get($gift, 'donor.name'), $gift['url'])}, {$gift['amount_formatted']} on {$this->day($gift['gift_date'])}",
                'Every gift has been acknowledged.',
            ),
            AssistantStarter::AboutBatch => match (true) {
                data_get($found, 'balance.has_control_totals') !== true => "This batch holds {$get('balance.gift_count')} gifts, {$get('balance.total_formatted')} in all. No expected total was entered, so there is nothing to check it against.",
                data_get($found, 'balance.balanced') === true => "Yes. It holds {$get('balance.gift_count')} gifts, {$get('balance.total_formatted')} in all, as expected.",
                default => "Not yet. It holds {$get('balance.gift_count')} gifts, {$get('balance.total_formatted')} in all. The tally sheet says {$this->expected($found)}.",
            },
            AssistantStarter::OpenBatches => $this->list(
                'Open batches:',
                $this->rows($found, 'batches'),
                fn (array $batch): string => "{$this->link($batch['name'], $batch['url'])}, {$batch['gift_count']} gifts, {$batch['total_formatted']}",
                'No batch is open.',
            ),
            AssistantStarter::LapsedDonors => $this->list(
                "{$get('total')} donors gave last fiscal year and not yet this one, {$get('their_giving_then_formatted')} then. The largest:",
                $this->rows($found, 'donors'),
                fn (array $donor): string => "{$this->link($donor['name'], $donor['url'])}, {$donor['gave_then_formatted']}",
                'Everyone who gave last year has given again.',
            ),
            AssistantStarter::RecordsToFix => $this->list(
                'In this order:',
                $this->rows($found, 'checks', fn (array $check): bool => $check['count'] > 0),
                fn (array $check): string => "{$this->link($check['label'], $check['review_url'])}: {$check['count']}. {$check['description']}",
                'Every record passes every check.',
            ),
        };
    }

    /**
     * @param  array<array-key, mixed>  $found
     */
    private function aboutDonor(array $found): string
    {
        $giving = (array) data_get($found, 'giving');
        $name = $this->plain($found['name'] ?? '');

        if ((int) ($giving['lifetime_gift_count'] ?? 0) === 0) {
            return "{$name} has not given yet.";
        }

        return implode(' ', array_filter([
            "{$name} has given **{$giving['lifetime_hard_credit_formatted']}** in {$giving['lifetime_gift_count']} gifts since {$this->day($giving['first_gift_on'])}, most lately on {$this->day($giving['last_gift_on'])}.",
            "This fiscal year comes to {$giving['this_fiscal_year_hard_credit_formatted']}.",
            data_get($found, 'fund_affinity.0.fund') === null ? null : "Most of it went to {$this->plain(data_get($found, 'fund_affinity.0.fund'))}.",
            data_get($found, 'wishes.do_not_call') === true ? 'They have asked not to be called.' : null,
        ]));
    }

    /**
     * @param  array<array-key, mixed>  $found
     */
    private function thankDonor(array $found): string
    {
        $gift = array_find((array) ($found['recent_gifts'] ?? []), fn (mixed $gift): bool => is_array($gift) && $gift['entry'] === 'gift' && $gift['status'] === 'posted');

        if (! is_array($gift)) {
            return "{$this->plain($found['name'] ?? '')} has no gift to thank them for yet.";
        }

        $dear = $this->plain(data_get($found, 'household.informal_salutation') ?? $found['name'] ?? 'friend');
        $fund = $this->plain(data_get($gift, 'designations.0.fund') ?? 'our work');

        return implode("\n\n", [
            'A draft to make your own:',
            "> Dear {$dear},\n>\n> Thank you for your gift of {$gift['amount_formatted']} to {$fund}. It reached us on {$this->day($gift['gift_date'])} and is already at work.\n>\n> We are grateful to have you with us.",
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $found
     */
    private function expected(array $found): string
    {
        $count = data_get($found, 'balance.expected_count');
        $total = data_get($found, 'balance.expected_total_formatted');

        return implode(' and ', array_filter([$count === null ? null : "{$count} gifts", $total]));
    }

    private function receiptRoute(string $channel): string
    {
        return match ($channel) {
            'email' => 'One could go by email.',
            'print' => 'One could be printed and mailed.',
            default => 'It would be held back, because there is no way to send them one.',
        };
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @param  callable(array<array-key, mixed>): string  $say
     */
    private function list(string $opening, array $rows, callable $say, string $none): string
    {
        return $rows === [] ? $none : $opening."\n\n".implode("\n", array_map(fn (array $row): string => "- {$say($row)}", array_slice($rows, 0, self::NAMED)));
    }

    /**
     * @param  array<array-key, mixed>  $found
     * @param  (callable(array<array-key, mixed>): bool)|null  $keep
     * @return list<array<array-key, mixed>>
     */
    private function rows(array $found, string $key, ?callable $keep = null): array
    {
        $rows = array_values(array_filter((array) ($found[$key] ?? []), is_array(...)));

        return $keep === null ? $rows : array_values(array_filter($rows, $keep));
    }

    private function day(mixed $date): string
    {
        return is_string($date) ? CarbonImmutable::parse($date)->format('F j, Y') : 'a day that was not kept';
    }

    private function link(mixed $words, mixed $url): string
    {
        return "[{$this->plain($words)}]({$this->address($url)})";
    }

    private function address(mixed $url): string
    {
        return is_string($url) ? $url : '';
    }

    /**
     * What a visitor typed, as words: without the marks a tool puts around
     * it, and with nothing left that would read as Markdown.
     */
    private function plain(mixed $words): string
    {
        $words = is_string($words) ? strip_tags($words) : '';

        return (string) preg_replace('/([\\\\`*_\[\]<>#|])/', '\\\\$1', $words);
    }
}
