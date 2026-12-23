<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Imports\ImportSource;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Mapping\AccountRows;
use DonorOS\NeonCrm\Mapping\CampaignRows;
use DonorOS\NeonCrm\Mapping\FundRows;
use DonorOS\NeonCrm\Mapping\GiftRows;
use DonorOS\NeonCrm\Mapping\NoteRows;
use DonorOS\NeonCrm\Reading\AccountReader;
use DonorOS\NeonCrm\Reading\ActivityReader;
use DonorOS\NeonCrm\Reading\CampaignReader;
use DonorOS\NeonCrm\Reading\FundReader;
use DonorOS\NeonCrm\Reading\GiftReader;
use Throwable;

/**
 * Neon CRM, as a source DonorOS migrates from. It reads, and changes
 * nothing in Neon CRM.
 *
 * Funds become funds, campaigns campaigns, accounts constituents and
 * households, donations and pledge payments gifts, and completed activities
 * notes. Each kind has a reader of its own.
 */
final class NeonCrmSource implements ImportSource
{
    public const string KEY = 'neon_crm';

    public function __construct(
        private readonly NeonCrmApi $api,
        private readonly FundReader $funds,
        private readonly CampaignReader $campaigns,
        private readonly AccountReader $accounts,
        private readonly GiftReader $gifts,
        private readonly ActivityReader $activities,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Neon CRM';
    }

    public function recordTypes(): array
    {
        return [ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes];
    }

    public function fields(ImportType $type): array
    {
        return match ($type) {
            ImportType::Funds => FundRows::FIELDS,
            ImportType::Campaigns => CampaignRows::FIELDS,
            ImportType::Constituents => AccountRows::FIELDS,
            ImportType::Gifts => GiftRows::FIELDS,
            ImportType::Notes => NoteRows::FIELDS,
        };
    }

    public function isConnected(): bool
    {
        return $this->api->isConnected();
    }

    public function testConnection(): ConnectionCheck
    {
        try {
            $name = $this->api->get('/properties/organizationProfile')->record()->text('name');
        } catch (ImportSourceUnavailableException $exception) {
            return new ConnectionCheck(false, $exception->getMessage());
        } catch (Throwable) {
            return new ConnectionCheck(false, 'Neon CRM answered in a way DonorOS did not expect. Check EXT_NEON_CRM_API_URL.');
        }

        return new ConnectionCheck(true, $name === '' ? 'Connected to Neon CRM.' : "Connected to {$name} in Neon CRM.");
    }

    public function connectionSettings(): ConnectionSettings
    {
        return new ConnectionSettings(['EXT_NEON_CRM_ORG_ID', 'EXT_NEON_CRM_API_KEY']);
    }

    public function page(ImportType $type, ?array $cursor): SourcePage
    {
        return match ($type) {
            ImportType::Funds => $this->funds->page(),
            ImportType::Campaigns => $this->campaigns->page($cursor),
            ImportType::Constituents => $this->accounts->page($cursor),
            ImportType::Gifts => $this->gifts->page($cursor),
            ImportType::Notes => $this->activities->page($cursor),
        };
    }
}
