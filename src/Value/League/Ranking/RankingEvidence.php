<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * What is known about the person behind one line of points - RankingWhoIsWho compares it. The e-mail and the ticket are
 * the organiser's own (the event's participant list): read for the comparison only, never stored with the ranking and
 * never shown.
 */
final readonly class RankingEvidence
{
    /**
     * @param string $key the line itself (an entry of a round, a row of a file)
     * @param string $scope who it is within its event - the same in every round of it; an answer of the organiser is
     *     kept under it (LeagueRankingDecision)
     * @param string $eventKey two lines of one event key with different scopes are two people
     * @param null|int $from $until the round's start and end (unix), null = not known
     * @param string $day Y-m-d
     */
    public function __construct(
        public string $key,
        public string $scope,
        public string $name,
        public string $nameKey,
        public string $eventKey,
        public null|string $playerId = null,
        public null|string $country = null,
        public null|string $email = null,
        public null|string $ticket = null,
        public null|int $from = null,
        public null|int $until = null,
        public string $day = '',
        public string $eventName = '',
    ) {
    }

    /**
     * A first name and at least an initial - one word alone says too little about who it is.
     */
    public function hasFullName(): bool
    {
        return str_contains($this->nameKey, ' ');
    }

    public function overlaps(int $from, int $until): bool
    {
        return $this->from !== null && $this->until !== null && $this->from < $until && $from < $this->until;
    }
}
