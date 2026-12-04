<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;

/**
 * A ticketing tool's orders export: one row per order - `Order#` (no space), `Order Date`, `Order Status`,
 * `Payment Status`, …, `Order Type`, `Description`, `Order Place By`, `Quantity`, `Order Amount`, `First Name`,
 * `Last Name`, `Email`, `Address`, `City`, … - no title, so no night and no division (the preview asks them). Read: the
 * order number and the buyer's first and last name only - the buyer's address, e-mail and payment never.
 */
final class OrdersExportFormat extends HeaderSignatureFormat
{
    public const string KEY = 'orders_export';

    public function key(): string
    {
        return self::KEY;
    }

    public function role(): RosterFileRole
    {
        return RosterFileRole::Orders;
    }

    protected function signature(): array
    {
        return ['order#', 'order status', 'payment status', 'first name', 'last name'];
    }

    /**
     * Columns of this export no participant list has - an orders export uploaded on its own is read as a roster
     */
    protected function aloneSignature(): array
    {
        return ['order place by', 'order status'];
    }

    protected function names(): array
    {
        return [
            RosterField::OrderNumber->value => ['order#'],
            RosterField::FirstName->value => ['first name'],
            RosterField::LastName->value => ['last name'],
        ];
    }

    protected function requiredFields(): array
    {
        return [RosterField::FirstName->value, RosterField::LastName->value];
    }
}
