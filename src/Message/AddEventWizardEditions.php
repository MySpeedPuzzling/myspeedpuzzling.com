<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The event creation wizard's "Dates and rounds" (W-creation-wizard-research.md §3.7, W3): the dates of a series
 * (AddEditions - idempotent ids from the preview) and the rounds of each date it creates (any number, each its own), in one transaction under the
 * series' lock (`series-editions-*`, the key AddEditions takes - the nested dispatch passes through). A date AddEditions
 * skips (its id exists - the form sent again - or its day is taken) gets no rounds, so re-sending creates nothing twice.
 * An orchestration of existing messages, no domain concept of its own.
 */
readonly final class AddEventWizardEditions implements SerializedByLock
{
    /**
     * @param list<AddCompetitionRound> $rounds each of an edition of $editions, every round id once - empty = "No
     *                                          rounds - just dates on the calendar"
     */
    public function __construct(
        public AddEditions $editions,
        public array $rounds,
        // "When it happens" from the Dates rule (SeriesScheduleText) - set only while the series has none
        public null|string $schedule = null,
    ) {
        $editionIds = [];
        foreach ($editions->editions as $edition) {
            $editionIds[$edition->competitionId->toString()] = true;
        }

        $roundIds = [];
        foreach ($rounds as $round) {
            $roundId = $round->roundId->toString();

            if (isset($editionIds[strtolower($round->competitionId)]) === false || isset($roundIds[$roundId])) {
                throw new \InvalidArgumentException('Every round must belong to a new edition and have an id of its own.');
            }

            $roundIds[$roundId] = true;
        }
    }

    public function lockKey(): string
    {
        return $this->editions->lockKey();
    }
}
