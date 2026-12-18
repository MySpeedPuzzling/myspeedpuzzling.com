<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;

/**
 * "Your puzzle" on a league's public page: the one puzzle of the plan a team's own player sees now (TeamPuzzlesNow).
 * Personal - never in the shared table part, a JSON, an embed or anything another player gets.
 */
final readonly class LeagueTeamPuzzle
{
    public function __construct(
        public string $teamId,
        // Null = a team with a player the viewer has blocked, whose name may be in it
        public null|string $teamName,
        public int $weekPosition,
        public null|string $weekName,
        // As the night's own clock shows it
        public DateTimeImmutable $localStart,
        public bool $timeKnown,
        // false = the night's day is not known yet: localStart is the first day of its week (RoundDay)
        public bool $dayKnown,
        public null|string $place,
        public string $puzzleId,
        public string $puzzleName,
        public int $pieces,
        public null|string $brand,
        public null|string $image,
        // The site keeps the picture back (an unboxed night, "image only"): no picture and no link to the puzzle
        public bool $imageHidden,
    ) {
    }

    public function withoutTeamName(): self
    {
        return clone($this, ['teamName' => null]);
    }
}
