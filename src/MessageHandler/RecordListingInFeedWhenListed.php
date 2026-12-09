<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\FeedEvent;
use SpeedPuzzling\Web\Events\PuzzleListedForSale;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Repository\FeedEventRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Value\FeedEventKind;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A listing on the marketplace becomes a `listing` row of Home's feed: a wishlist match in All, every listing under
 * the Market chip (docs/features/home-feed/phase-2-feed.md). One row per listing ever - published again later, it is
 * not news again. Who may see it (reserved, blocked, private, banned, secret) is decided when the feed is read; a sold
 * or removed listing takes its row along (FK cascade).
 */
#[AsMessageHandler]
readonly final class RecordListingInFeedWhenListed
{
    public function __construct(
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private FeedEventRepository $feedEventRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PuzzleListedForSale $event): void
    {
        $dedupeKey = 'listing:' . $event->listingId->toString();

        if ($this->feedEventRepository->findByDedupeKey($dedupeKey) !== null) {
            return;
        }

        try {
            $listing = $this->sellSwapListItemRepository->get($event->listingId->toString());
        } catch (SellSwapListItemNotFound) {
            return;
        }

        $now = $this->clock->now();

        $this->feedEventRepository->save(new FeedEvent(
            id: Uuid::uuid7(),
            kind: FeedEventKind::Listing,
            dedupeKey: $dedupeKey,
            // Published again later: it shows when it went back on the market
            occurredAt: $listing->addedAt < $now->modify('-1 day') ? $now : $listing->addedAt,
            actor: $listing->player,
            participantIds: [$listing->player->id->toString()],
            actorCountry: $listing->player->country !== null && strlen($listing->player->country) === 2 ? strtolower($listing->player->country) : null,
            competitionId: null,
            solvingTime: null,
            listing: $listing,
            competitionRound: null,
            piecesCount: $listing->puzzle->piecesCount,
            weight: 0,
            facts: [],
            createdAt: $now,
        ));
    }
}
