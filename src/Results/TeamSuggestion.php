<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

readonly final class TeamSuggestion
{
    public function __construct(
        public string $teamId,
        public null|string $name,
        // Everybody including the viewer: 2 = pair, 3+ = team
        public int $size,
        // Every result together - who is offered and the order
        public int $timesCount,
        // The printed "N together" (Query\ResultsTogether: completed, not waiting for verification)
        public int $resultsTogether,
        public null|DateTimeImmutable $lastTogetherAt,
        public float $score,
        /** @var list<string> Member keys of everybody but the viewer - see PersonSuggestion::$key */
        public array $memberKeys,
        // The viewer keeps it out of their shortcuts (PuzzlingTeamArchive)
        public bool $archived = false,
        // The people of an imported event team nobody has claimed yet: among the member keys, but no PersonSuggestion
        // (docs/features/event-results-import/README.md "Anonymous slots")
        public int $unclaimedCount = 0,
    ) {
    }

    /** Only a whole team can be chosen for a new time - another one would be saved smaller */
    public function isWhole(): bool
    {
        return $this->unclaimedCount === 0;
    }
}
