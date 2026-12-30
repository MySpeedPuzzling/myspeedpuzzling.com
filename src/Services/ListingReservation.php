<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Value\SystemMessageType;

/**
 * Reserving a listing and everything that comes with it: the "reserved" system message in every conversation about
 * the listing (+ the Mercure pushes SystemMessageSender does). The one way to reserve - MarkListingAsReservedHandler and
 * the chat's "Bring it and reserve it" (BringListingToEventHandler) share it.
 */
readonly final class ListingReservation
{
    public function __construct(
        private SystemMessageSender $systemMessageSender,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<SellSwapListItem> $items
     * @param null|string $reservedForName Somebody without an account, for the seller's eyes: the conversations hear only "reserved"
     */
    public function reserve(array $items, null|UuidInterface $reservedForPlayerId, null|string $reservedForName = null): void
    {
        foreach ($items as $item) {
            $item->markAsReserved($this->clock->now(), $reservedForPlayerId, $reservedForName);
        }

        $this->systemMessageSender->sendAboutListings(
            $items,
            SystemMessageType::ListingReserved,
            $reservedForPlayerId,
        );
    }

    /**
     * Free again, and its conversations are told.
     *
     * @param list<SellSwapListItem> $items
     */
    public function release(array $items): void
    {
        foreach ($items as $item) {
            $item->removeReservation();
        }

        $this->systemMessageSender->sendAboutListings($items, SystemMessageType::ListingReservationRemoved);
    }
}
