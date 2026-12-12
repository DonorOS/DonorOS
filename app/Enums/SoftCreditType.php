<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum SoftCreditType: string implements HasLabel
{
    case DafAdvisor = 'daf_advisor';
    case EmployerMatch = 'employer_match';
    case HouseholdMember = 'household_member';
    case PeerToPeer = 'peer_to_peer';
    case Tribute = 'tribute';
    case Solicitor = 'solicitor';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::DafAdvisor => 'DAF advisor',
            self::EmployerMatch => 'Employer match',
            self::HouseholdMember => 'Household member',
            self::PeerToPeer => 'Peer-to-peer fundraiser',
            self::Tribute => 'Tribute',
            self::Solicitor => 'Solicitor',
            self::Other => 'Other',
        };
    }
}
