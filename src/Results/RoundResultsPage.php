<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Results\UnofficialResults\PublicUnofficialResult;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\EventTitle;

readonly final class RoundResultsPage
{
    /**
     * @param list<EditionRoundDetail> $rounds rounds of the competition that have a result page, by start
     * @param array<string, list<RoundResult>> $results keyed by puzzle id
     * @param list<string> $stillSecret
     * @param list<PublicUnofficialResult> $unofficialResults
     * @param list<RoundResult> $relayResults the relay teams of a relay round, ranked by their total - one row each
     *                                        (docs/features/event-results-import/solo-and-relays.md §2)
     * @param null|array<string, DifficultyTier> $difficultyTiers of the round's revealed puzzles, members only (null
     *                                                         for everyone else)
     */
    public function __construct(
        public CompetitionEvent $event,
        // How the page title names the event - full name, with the series of an edition and the year
        public EventTitle $eventTitle,
        public EditionRoundDetail $round,
        public array $rounds,
        public null|EditionRoundDetail $previousRound,
        public null|EditionRoundDetail $nextRound,
        public array $results,
        public bool $hasStarted,
        public bool $canAddTime,
        public null|string $officialResultsLink,
        // Puzzles of the round the site still keeps secret (another round holds them longer): left out, no times yet -
        // one line each saying when they open
        public array $stillSecret = [],
        public null|array $difficultyTiers = null,
        // The organiser's published official results - null keeps the page exactly as without them
        public null|PublishedRoundResults $officialResults = null,
        public array $relayResults = [],
        // Accepted unofficial results (docs/features/online-competitions/venue-parts.md §5): shown apart, never ranked
        // with the official ones - read only when the round's official results are published and any exists
        public array $unofficialResults = [],
    ) {
    }

    /**
     * The round's results come from the organizer's results sheet - they are its official results, ranked
     */
    public function hasOrganizerResults(): bool
    {
        if ($this->relayResults !== []) {
            return true;
        }

        foreach ($this->results as $puzzleResults) {
            foreach ($puzzleResults as $result) {
                if ($result->fromOrganizer) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the page says that the listed times are not the official results: only over times, or when the sentence
     * carries the link to the official ones.
     */
    public function saysUnofficial(): bool
    {
        return $this->officialResults === null
            && $this->round->puzzles !== []
            && !$this->hasOrganizerResults()
            && ($this->resultsCount() > 0 || $this->officialResultsLink !== null);
    }

    public function resultsCount(): int
    {
        return array_sum(array_map('count', $this->results)) + count($this->relayResults);
    }
}
