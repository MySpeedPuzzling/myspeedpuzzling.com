<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\CollectionWindowAudience;
use SpeedPuzzling\Web\Value\StopwatchKind;

/**
 * Whose stopwatch can be one clock on several phones (docs/features/feature_flags.md "STOPWATCH_SAME_CLOCK"). The one it belongs to is
 * asked, never who joins: an admin's code is for whoever sits at their table. Only joining asks. Who is in one stays in it whatever the
 * switch says (StopwatchUsers)
 */
readonly final class StopwatchSameClock
{
    public function __construct(
        private string $stopwatchSameClockAudience,
    ) {
    }

    public function isOnFor(Player $owner): bool
    {
        return match ($this->audience()) {
            CollectionWindowAudience::Nobody => false,
            CollectionWindowAudience::Admins => $owner->isAdmin,
            CollectionWindowAudience::Everybody => true,
        };
    }

    /**
     * Can anybody have joined one. While it is off for everybody the pages ask nothing about it
     */
    public function isOnForSomebody(): bool
    {
        return $this->audience() !== CollectionWindowAudience::Nobody;
    }

    public function isOnForPlayer(PlayerProfile $owner): bool
    {
        return match ($this->audience()) {
            CollectionWindowAudience::Nobody => false,
            CollectionWindowAudience::Admins => $owner->isAdmin,
            CollectionWindowAudience::Everybody => true,
        };
    }

    /**
     * May somebody else join it now. The same in SQL: StopwatchJoinRules::sqlCanBeJoined()
     */
    public function mayBeJoined(Stopwatch $stopwatch, DateTimeImmutable $now): bool
    {
        return $stopwatch->canBeJoined($now) && ($stopwatch->kind === StopwatchKind::Each || $this->isOnFor($stopwatch->player));
    }

    /**
     * @return null|string SQL of isOnFor() for the owner of the stopwatch, null: for nobody, there is nothing to ask
     */
    public function sqlIsOnFor(string $stopwatch): null|string
    {
        return match ($this->audience()) {
            CollectionWindowAudience::Nobody => null,
            CollectionWindowAudience::Admins => "EXISTS (SELECT 1 FROM player whose WHERE whose.id = {$stopwatch}.player_id AND whose.is_admin = true)",
            CollectionWindowAudience::Everybody => 'true',
        };
    }

    private function audience(): CollectionWindowAudience
    {
        return CollectionWindowAudience::fromSetting($this->stopwatchSameClockAudience);
    }
}
