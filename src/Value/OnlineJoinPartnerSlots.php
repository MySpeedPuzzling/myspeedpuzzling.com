<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * The partner fields of the join form for a round (docs/features/online-competitions/join-link.md §3.4): none for solo,
 * one (required) for a pair, `teamSize - 1` for a team - the first required, the others optional down to 2 people - and
 * for a team without a set size one shown at first with "Add teammate" up to MAX (20 people with the joiner). The same
 * limits JoinOnlineRoundHandler checks.
 */
readonly final class OnlineJoinPartnerSlots
{
    public const int MAX = CompetitionRound::TEAM_SIZE_MAX - 1;

    private function __construct(
        // How many fields the form has
        public int $count,
        // How many of them are shown at first (the rest come with "Add teammate")
        public int $shown,
        // How many must be filled
        public int $required,
    ) {
    }

    public static function of(CompetitionRound $round): self
    {
        return self::ofCategory($round->category, $round->teamSize);
    }

    public static function ofCategory(RoundCategory $category, null|int $teamSize): self
    {
        return match ($category) {
            RoundCategory::Solo => new self(0, 0, 0),
            RoundCategory::Duo => new self(1, 1, 1),
            RoundCategory::Team => $teamSize !== null
                ? new self($teamSize - 1, $teamSize - 1, 1)
                : new self(self::MAX, 1, 1),
        };
    }

    public function canAddMore(): bool
    {
        return $this->shown < $this->count;
    }
}
