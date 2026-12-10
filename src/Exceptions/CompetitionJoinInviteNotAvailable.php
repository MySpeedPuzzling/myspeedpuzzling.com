<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A co-puzzler pick that can no longer be accepted (docs/features/online-competitions/join-link.md D5): answered
 * already, the member row or its event gone, or a block between the two players either way. The page says one neutral
 * line - it never tells a block apart.
 */
final class CompetitionJoinInviteNotAvailable extends \Exception
{
    /**
     * @param bool $alreadyInRound the player is entered in this round already, or on a team at the event - accepting
     *                             would take them out of it or enter them twice; told as "You are already in this round"
     */
    public function __construct(
        public readonly bool $alreadyInRound = false,
    ) {
        parent::__construct();
    }
}
