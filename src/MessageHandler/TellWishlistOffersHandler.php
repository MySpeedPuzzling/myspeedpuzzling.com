<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\ToldWishlistOffer;
use SpeedPuzzling\Web\Message\TellWishlistOffers;
use SpeedPuzzling\Web\Query\GetWishlistOffersToTell;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Repository\ToldWishlistOfferRepository;
use SpeedPuzzling\Web\Value\DayHours;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One line and one push a day at most (docs/features/quiet-notices.md): what is offered later that day joins the line without a
 * word while it is unread, and waits for the next day once it was read. A line still unread the next day is the one that comes
 * again, with everything on it.
 */
#[AsMessageHandler]
readonly final class TellWishlistOffersHandler
{
    public function __construct(
        private GetWishlistOffersToTell $getWishlistOffersToTell,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private ToldWishlistOfferRepository $toldWishlistOfferRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many people have something new
     */
    public function __invoke(TellWishlistOffers $message): int
    {
        $now = $this->clock->now();
        $told = 0;

        foreach ($this->getWishlistOffersToTell->byReader($now) as $readerId => $offers) {
            $zone = $offers[0]->zone;

            if (DayHours::isDay($now, $zone) === false) {
                continue;
            }

            $reader = $this->playerRepository->get($readerId);
            $line = $this->line($reader, $zone, $now);

            if ($line === null) {
                continue;
            }

            foreach ($offers as $offer) {
                $listing = $this->sellSwapListItemRepository->get($offer->listingId);
                $this->toldWishlistOfferRepository->save(new ToldWishlistOffer(Uuid::uuid7(), $reader, $listing->player, Uuid::fromString($offer->puzzleId), $listing, $line, $now));
            }

            $told++;
        }

        return $told;
    }

    private function line(Player $reader, DateTimeZone $zone, DateTimeImmutable $now): null|Notification
    {
        $last = $this->notificationRepository->lastOf($reader->id->toString(), NotificationType::WishlistOffers);

        if ($last !== null && DayHours::isSameDay($last->notifiedAt, $now, $zone)) {
            return $last->readAt === null ? $last : null;
        }

        if ($last !== null && $last->readAt === null) {
            $last->happenedAgain($now);

            return $last;
        }

        $line = new Notification(id: Uuid::uuid7(), player: $reader, type: NotificationType::WishlistOffers, notifiedAt: $now);
        $this->notificationRepository->save($line);

        return $line;
    }
}
