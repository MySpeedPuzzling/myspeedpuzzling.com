<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\MarkListingAsReserved;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingReservation;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkListingAsReservedHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private PlayerRepository $playerRepository,
        private ListingReservation $listingReservation,
    ) {
    }

    /**
     * @throws SellSwapListItemNotFound
     */
    public function __invoke(MarkListingAsReserved $message): void
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $item = $this->sellSwapListItemRepository->getAsStoredNow($message->sellSwapListItemId);

        if ($item->player->id->toString() !== $message->playerId) {
            throw new SellSwapListItemNotFound();
        }

        /** @var UuidInterface|null $reservedForPlayerId */
        $reservedForPlayerId = null;

        // Direct player ID from conversation "to this puzzler" button
        if ($message->reservedForPlayerId !== null) {
            $reservedForPlayerId = Uuid::fromString($message->reservedForPlayerId);
        } elseif ($message->reservedForInput !== null && $message->reservedForInput !== '') {
            $reservedForPlayerId = $this->resolvePlayerFromInput($message->reservedForInput);
        }

        $this->listingReservation->reserve([$item], $reservedForPlayerId, self::nameWrittenByHand($message->reservedForInput));
    }

    private static function nameWrittenByHand(null|string $input): null|string
    {
        $input = trim($input ?? '');

        return $input === '' || str_starts_with($input, '#') ? null : $input;
    }

    private function resolvePlayerFromInput(string $input): null|UuidInterface
    {
        $isPlayerCode = str_starts_with($input, '#');
        $input = trim($input, "# \t\n\r\0");

        if ($input === '' || !$isPlayerCode) {
            return null;
        }

        try {
            $player = $this->playerRepository->getByCode($input);

            return $player->id;
        } catch (PlayerNotFound) {
            return null;
        }
    }
}
