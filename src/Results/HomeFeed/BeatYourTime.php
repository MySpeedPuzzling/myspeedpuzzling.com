<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * "Anna was faster than you on London Postcard" - an overtake of the viewer's solo best (D2), read by GetBeatYourTime
 */
readonly final class BeatYourTime
{
    public function __construct(
        public string $feedEventId,
        public string $timeId,
        public FeedMember $player,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $puzzleImage,
        public int $piecesCount,
        public null|string $brandName,
        public int $seconds,
        public int $viewerSeconds,
        public DateTimeImmutable $occurredAt,
    ) {
    }
}
