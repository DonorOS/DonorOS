<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Assistant\Data\AssistantScreen;
use Filament\Support\Contracts\HasLabel;

/**
 * A question the assistant offers on a screen, for a person who has not
 * asked one yet. Each names the tool that answers it, and is offered only to
 * a person who has that tool.
 */
enum AssistantStarter: string implements HasLabel
{
    case WhoToReach = 'who_to_reach';
    case GivingThisYear = 'giving_this_year';
    case AboutDonor = 'about_donor';
    case ThankDonor = 'thank_donor';
    case LargestDonors = 'largest_donors';
    case AboutGift = 'about_gift';
    case GiftsToAcknowledge = 'gifts_to_acknowledge';
    case AboutBatch = 'about_batch';
    case OpenBatches = 'open_batches';
    case CampaignProgress = 'campaign_progress';
    case LapsedDonors = 'lapsed_donors';
    case RecordsToFix = 'records_to_fix';

    public function getLabel(): string
    {
        return match ($this) {
            self::WhoToReach => 'Who should I get in touch with first?',
            self::GivingThisYear => 'How is giving this fiscal year?',
            self::AboutDonor => 'Catch me up on this donor',
            self::ThankDonor => 'Draft a thank-you for their latest gift',
            self::LargestDonors => 'Who are our largest donors?',
            self::AboutGift => 'Does this gift still need a receipt?',
            self::GiftsToAcknowledge => 'Which gifts still need a thank-you?',
            self::AboutBatch => 'Does this batch balance?',
            self::OpenBatches => 'Which batches are still open?',
            self::CampaignProgress => 'What has each campaign raised this year?',
            self::LapsedDonors => 'Who gave last year but not yet this year?',
            self::RecordsToFix => 'Which records should I put right first?',
        };
    }

    /**
     * The tool that answers it, by name.
     */
    public function tool(): string
    {
        return match ($this) {
            self::WhoToReach => 'get_stewardship_cues',
            self::GivingThisYear, self::CampaignProgress => 'get_giving_summary',
            self::AboutDonor, self::ThankDonor => 'get_donor_profile',
            self::LargestDonors => 'search_donors',
            self::AboutGift => 'get_gift_detail',
            self::GiftsToAcknowledge => 'list_gifts',
            self::AboutBatch => 'get_batch_detail',
            self::OpenBatches => 'list_batches',
            self::LapsedDonors => 'find_lapsed_donors',
            self::RecordsToFix => 'get_data_health',
        };
    }

    /**
     * Those that suit a screen, the most useful first.
     *
     * @return list<self>
     */
    public static function on(AssistantScreen $screen): array
    {
        return match (true) {
            $screen->recordType === 'constituent' => [self::AboutDonor, self::ThankDonor],
            $screen->recordType === 'gift' => [self::AboutGift],
            $screen->recordType === 'gift_batch' => [self::AboutBatch],
            default => match ($screen->area) {
                AssistantArea::Overview, AssistantArea::Extensions => [self::WhoToReach, self::GivingThisYear],
                AssistantArea::People => [self::LargestDonors],
                AssistantArea::Gifts => [self::GiftsToAcknowledge, self::OpenBatches],
                AssistantArea::Campaigns => [self::CampaignProgress],
                AssistantArea::Reports => [self::LapsedDonors, self::GivingThisYear],
                AssistantArea::DataHealth => [self::RecordsToFix],
            },
        };
    }
}
