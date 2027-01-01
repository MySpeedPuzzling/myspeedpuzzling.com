<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RoundCategory;

/** "Your pair" or "Your team" in a form that registers for rounds: of one round where one person registers everybody (WholeTeamForm) */
readonly final class WholeTeamField
{
    /** So many people have a line at once where names are only typed, more behind "Name more people" */
    private const int MOST_AT_ONCE = 3;

    public function __construct(
        public RegistrationRound $round,
        // As it was sent: the name of the pair or team, and who else is in it
        public RegistrationOwnAnswer $sent,
        // Beside the one who registers it
        public int $others,
        // Translation key of what is wrong
        public null|string $error = null,
        // Its round is not ticked
        public bool $isHidden = false,
    ) {
    }

    public function id(): string
    {
        return 'team-' . $this->round->id;
    }

    /** `pair` or `team`: the last part of a translation key */
    public function kind(): string
    {
        return $this->round->category === RoundCategory::Duo ? 'pair' : 'team';
    }

    public function linesAtOnce(): int
    {
        return min($this->others, max(self::MOST_AT_ONCE, count($this->sent->people)));
    }
}
