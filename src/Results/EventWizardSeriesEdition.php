<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One edition of a series as the event creation wizard's series path shows it (Review) and reads it (the "Add the next
 * dates" prefill) and the series management page (each date's "Rounds & times"): its day and its rounds, by start.
 */
readonly final class EventWizardSeriesEdition
{
    public function __construct(
        public string $competitionId,
        public string $name,
        public bool $isDraft,
        // The edition's own day (AddEditions dates it at 00:00 UTC)
        public null|DateTimeImmutable $dateFrom,
        public int $roundsCount,
        public int $puzzlesCount,
        /** @var list<EventWizardSeriesRound> */
        public array $rounds = [],
    ) {
    }
}
