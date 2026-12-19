<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use SpeedPuzzling\Web\Entity\OnlineGiveawayPrize;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;

/**
 * The one rule of whose turn it is to choose and what is left (docs/features/online-competitions/venue-parts.md §6
 * "Steps" 4): winners choose in the order of the draw (`turn`; a replacement has the turn of the one it replaced), each
 * among what is left. A winner may choose once every winner before them - not replaced - has chosen or was skipped by a
 * host; a skipped one may still choose. Only winners not replaced hold a piece of a prize. Used by the handlers (under
 * the event's participants lock) and by every page that offers a choice, so a page never offers what the handler refuses.
 */
final readonly class OnlineGiveawayTurns
{
    /**
     * @param list<OnlineGiveawayWinner> $winners every draw of the giveaway
     */
    public static function mayChoose(OnlineGiveawayWinner $winner, array $winners): bool
    {
        if ($winner->isReplaced() || $winner->hasChosen()) {
            return false;
        }

        return self::waitingFor($winner, $winners) === 0;
    }

    /**
     * How many winners before this one still have to choose (none replaced, none skipped)
     *
     * @param list<OnlineGiveawayWinner> $winners
     */
    public static function waitingFor(OnlineGiveawayWinner $winner, array $winners): int
    {
        $waiting = 0;

        foreach ($winners as $other) {
            if ($other->turn < $winner->turn && $other->isReplaced() === false && $other->hasChosen() === false && $other->skippedAt === null) {
                $waiting++;
            }
        }

        return $waiting;
    }

    /**
     * @param list<OnlineGiveawayWinner> $winners
     */
    public static function piecesLeft(OnlineGiveawayPrize $prize, array $winners): int
    {
        $taken = 0;

        foreach ($winners as $winner) {
            if ($winner->isReplaced() === false && $winner->prize !== null && $winner->prize->id->equals($prize->id)) {
                $taken++;
            }
        }

        return max(0, $prize->pieces - $taken);
    }

    /**
     * @param list<OnlineGiveawayWinner> $winners
     * @return list<OnlineGiveawayWinner> the winners not replaced, in the order of their turns
     */
    public static function active(array $winners): array
    {
        $active = array_values(array_filter($winners, static fn (OnlineGiveawayWinner $winner): bool => $winner->isReplaced() === false));
        usort($active, static fn (OnlineGiveawayWinner $a, OnlineGiveawayWinner $b): int => [$a->turn, $a->drawOrder] <=> [$b->turn, $b->drawOrder]);

        return $active;
    }
}
