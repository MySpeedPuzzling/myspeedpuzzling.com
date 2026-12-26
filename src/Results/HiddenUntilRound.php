<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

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
        // For the picker's card (the event picker's look): the event's shortcut, its series, its logo (else the
        // series' one), its place
        public null|string $competitionShortcut = null,
        public null|string $seriesName = null,
        public null|string $seriesShortcut = null,
        public null|string $logo = null,
        public null|string $location = null,
        public null|CountryCode $locationCountryCode = null,
        public bool $isOnline = false,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $roundGeneratedName = null,
    ) {
    }

    public function localStart(): DateTimeImmutable
    {
        return $this->startsAt->setTimezone(new \DateTimeZone($this->timezone));
    }
}
