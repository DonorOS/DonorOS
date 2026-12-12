<?php

declare(strict_types=1);

namespace App\Enums;

enum SoftCreditType: string
{
    case DafAdvisor = 'daf_advisor';
    case EmployerMatch = 'employer_match';
    case HouseholdMember = 'household_member';
    case PeerToPeer = 'peer_to_peer';
    case Tribute = 'tribute';
    case Solicitor = 'solicitor';
    case Other = 'other';
}
