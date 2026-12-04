<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;

/**
 * A ticketing tool's tickets export: one row per ticket - `Buyer Name`, `Buyer Email`, `Buyer Cell Phone`,
 * `Event Start Date/Time`, `Ticket/Add-on`, `Title` (night + division, "Monday Night - Competitive"), `Status`
 * (check-in - never read), `Order #`. Read: the order number, the title and the buyer's name only.
 */
final class TicketsExportFormat extends HeaderSignatureFormat
{
    public const string KEY = 'tickets_export';

    public function key(): string
    {
        return self::KEY;
    }

    public function role(): RosterFileRole
    {
        return RosterFileRole::Tickets;
    }

    protected function signature(): array
    {
        return ['order#', 'title', 'buyer name'];
    }

    /**
     * Columns of this export no participant list has - a tickets export uploaded on its own is read as a roster
     */
    protected function aloneSignature(): array
    {
        return ['ticket/add-on', 'buyer name'];
    }

    protected function names(): array
    {
        return [
            RosterField::OrderNumber->value => ['order#'],
            RosterField::Title->value => ['title'],
            RosterField::BuyerName->value => ['buyer name'],
        ];
    }
}
