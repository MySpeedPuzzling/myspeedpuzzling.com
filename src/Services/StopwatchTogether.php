<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Value\CollectionWindowAudience;

/**
 * Who may prepare a stopwatch for several people and add somebody to one (docs/features/feature_flags.md "STOPWATCH_TOGETHER").
 * Whatever it says, a list that exists is shown, and people can be taken off it
 */
readonly final class StopwatchTogether
{
    public function __construct(
        private ListWindow $listWindow,
        private string $stopwatchTogetherAudience,
    ) {
    }

    public function isOn(): bool
    {
        return $this->listWindow->isOpenFor($this->stopwatchTogetherAudience);
    }

    /**
     * Is it there for somebody who is not the one asking: a message about it goes to nobody else
     */
    public function isOnFor(Player $player): bool
    {
        return match (CollectionWindowAudience::fromSetting($this->stopwatchTogetherAudience)) {
            CollectionWindowAudience::Nobody => false,
            CollectionWindowAudience::Admins => $player->isAdmin,
            CollectionWindowAudience::Everybody => true,
        };
    }

    /**
     * Does a code open anything at all. Not a question about who holds it: an admin's code is for whoever sits at their table
     */
    public function isOnForSomebody(): bool
    {
        return CollectionWindowAudience::fromSetting($this->stopwatchTogetherAudience) !== CollectionWindowAudience::Nobody;
    }
}
