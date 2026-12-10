<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One partner on the join form (docs/features/online-competitions/join-link.md §3.4): a typed name, or a co-puzzler the
 * signed-in joiner picked (D5) - then $name is the label the joiner saw (a private player's code), stored as the member
 * row's name until the picked player accepts.
 */
readonly final class OnlineJoinMember
{
    public function __construct(
        public string $name,
        public null|string $pickedPlayerId = null,
    ) {
    }
}
