<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\OnlineRound;

/**
 * The one rule of "the join link takes people into this round now" (docs/features/online-competitions/join-link.md
 * §3.4 step 1, D6): the round is offered (`join_open`), and its clock is waiting or counting down to a scheduled start
 * (`at_start`, the default) - or, switched to `round_end`, has not ended. The join page lists by it, JoinOnlineRound
 * decides by it again under the lock. After the round only whoever solves it offline still joins:
 * AdvanceSolving::takesJoinersAfterTheRound().
 */
final class OnlineJoinWindow
{
    public static function isOpen(OnlineRound $onlineRound, DateTimeImmutable $now): bool
    {
        return $onlineRound->joinOpen && self::clockAllows($onlineRound, $now);
    }

    /**
     * The clock's half of the rule - also what EnableOnlineJoin opens (a round whose clock ended is never offered)
     */
    public static function clockAllows(OnlineRound $onlineRound, DateTimeImmutable $now): bool
    {
        $clock = RoundClock::fromRound($onlineRound->round, $now);

        return match ($onlineRound->joinCloses) {
            OnlineJoinCloses::AtStart => $clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED,
            OnlineJoinCloses::RoundEnd => $clock->hasEnded() === false,
        };
    }

    /**
     * What a round whose clock allows no joining any more says: it is over (for everybody, the extra time too), or it has only
     * started
     */
    public static function refusalOf(OnlineRound $onlineRound, DateTimeImmutable $now): OnlineJoinRefusal
    {
        return RoundClock::ofOnlineRound($onlineRound, $now)->isOverForEverybody() ? OnlineJoinRefusal::RoundOver : OnlineJoinRefusal::JoiningClosed;
    }
}
