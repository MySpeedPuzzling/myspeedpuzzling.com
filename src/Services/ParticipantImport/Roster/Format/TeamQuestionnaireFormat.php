<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;

/**
 * A ticketing tool's questionnaire answers: `Order #`, `First Name`, `Last Name`, `Email`, `Phone` (never read) and the
 * team question, whatever its case ("What is the Name of your Team?"). A partner column ("Member 2", "Partner name",
 * "What is your partner's name?") is read when it is there. Never an orders export: their order and payment columns
 * rule it out.
 */
final class TeamQuestionnaireFormat extends HeaderSignatureFormat
{
    public const string KEY = 'team_questionnaire';

    public function key(): string
    {
        return self::KEY;
    }

    public function role(): RosterFileRole
    {
        return RosterFileRole::Questionnaire;
    }

    protected function signature(): array
    {
        return ['order#', 'first name', 'last name'];
    }

    protected function excluded(): array
    {
        return ['order status', 'payment status'];
    }

    protected function names(): array
    {
        return [
            RosterField::OrderNumber->value => ['order#'],
            RosterField::FirstName->value => ['first name'],
            RosterField::LastName->value => ['last name'],
            RosterField::Email->value => ['email', 'e-mail', 'email address', 'e-mail address'],
            RosterField::TeamName->value => ['team name', 'team'],
            RosterField::PartnerName->value => ['member 2', 'member 2 name', 'team member 2', 'player 2', 'player 2 name', 'partner', 'partner name', 'teammate', 'teammate name'],
        ];
    }

    protected function patterns(): array
    {
        return [
            // Anchored at the end: "name of your team captain" or "… team's sponsor" is another question
            RosterField::TeamName->value => '/\bname of (?:your|the) team$|\byour team(?:\'s)? name$/u',
            RosterField::PartnerName->value => '/\b(?:partner|teammate)(?:\'s)? (?:full )?name$|\bname of your (?:partner|teammate)$/u',
        ];
    }

    protected function requiredFields(): array
    {
        return [RosterField::FirstName->value, RosterField::LastName->value, RosterField::TeamName->value];
    }
}
