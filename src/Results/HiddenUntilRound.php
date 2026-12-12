<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A round a hidden result may wait for (docs/features/hidden-results.md §4): it starts within the window, its start is
 * known, and it is public - or the player helps organise its event (drafts included).
 */
readonly final class HiddenUntilRound
{
    public function __construct(
        public string $roundId,
        public string $roundName,
        public string $competitionId,
        public string $competitionName,
        // UTC
        public DateTimeImmutable $startsAt,
        // The round's own zone (RoundTimezone::resolve()) - its start is shown in it
        public string $timezone,
        public bool $organisedByPlayer,
    ) {
    }

    public function localStart(): DateTimeImmutable
    {
        return $this->startsAt->setTimezone(new \DateTimeZone($this->timezone));
    }
}
