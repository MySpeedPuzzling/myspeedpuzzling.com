<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;

/**
 * A registration site's participant list (one sheet "Exported Data"): `Name`, `League` (the ticket type - night +
 * division, "Monday - Team of 2-Open Competitive Division"), `First Name`, `Last Name`, `Email`, `City`, `State`,
 * `Cell Phone`, `Team Name` - one row per team, its captain only, no order number. Read: the league as the ticket's
 * title, the captain's first and last name, the e-mail and the team name - city, state and phone never. A whole roster
 * in one file: RosterJoin gives every row its ticket (RosterJoin::listTicket()).
 */
final class ParticipantListFormat extends HeaderSignatureFormat
{
    public const string KEY = 'participant_list';

    public function key(): string
    {
        return self::KEY;
    }

    public function role(): RosterFileRole
    {
        return RosterFileRole::ParticipantList;
    }

    protected function signature(): array
    {
        return ['league', 'first name', 'last name', 'team name'];
    }

    /**
     * An order number makes it another export (a questionnaire with a league column) - never both
     */
    protected function excluded(): array
    {
        return ['order#'];
    }

    /**
     * The export's own set of columns - a single file of them is read as a roster
     */
    protected function aloneSignature(): array
    {
        return ['name', 'league', 'first name', 'last name', 'team name'];
    }

    protected function hasOrderNumber(): bool
    {
        return false;
    }

    protected function names(): array
    {
        return [
            RosterField::Title->value => ['league'],
            RosterField::FirstName->value => ['first name'],
            RosterField::LastName->value => ['last name'],
            RosterField::Email->value => ['email', 'e-mail', 'email address', 'e-mail address'],
            RosterField::TeamName->value => ['team name'],
        ];
    }

    protected function requiredFields(): array
    {
        return [RosterField::Title->value, RosterField::FirstName->value, RosterField::LastName->value, RosterField::TeamName->value];
    }
}
