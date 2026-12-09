<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;

/**
 * One row of the All chip's 24-hour window as the planner sees it (GetHomeFeedRows::candidates(), privacy applied): no
 * names, avatars or photos - only what decides whether and where the row gets a card (docs/features/home-feed/ranking.md).
 * Never rendered; the page's cards are read again in full (GetHomeFeedRows::pageRead()).
 */
readonly final class FeedCandidate
{
    /**
     * @param list<string> $participantIds registered people of the row (actor + pair/team), lowercase
     */
    public function __construct(
        public string $id,
        public FeedEventKind $kind,
        public DateTimeImmutable $occurredAt,
        public int $weight,
        public FeedFacts $facts,
        public null|string $actorId,
        // A private actor this viewer may not see (only ever the viewer's own rows reach the window) - never grouped by
        // player, never a relationship reason
        public bool $actorMasked,
        public array $participantIds,
        public null|string $actorCountry,
        public null|int $piecesCount,
        public null|string $puzzleId,
        public null|int $seconds,
        // People of a pair/team result (D21: a pair counts 2), 1 for a solo result
        public int $people,
        // A finish photo shown to this viewer, with "Finish photos" on
        public bool $hasPhoto,
        // Logged at an event (an edition link of the result)
        public bool $atEvent = false,
    ) {
    }

    public function involves(string $playerId): bool
    {
        return in_array(strtolower($playerId), $this->participantIds, true);
    }

    /**
     * @param array<string, true> $playerIds lowercase ids as keys
     */
    public function involvesAnyOf(array $playerIds): bool
    {
        foreach ($this->participantIds as $id) {
            if (isset($playerIds[$id])) {
                return true;
            }
        }

        return false;
    }

    public function isFinish(): bool
    {
        return $this->kind === FeedEventKind::Finish;
    }

    public function isTeam(): bool
    {
        return $this->people > 1;
    }
}
