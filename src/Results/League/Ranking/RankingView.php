<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * A ranking over time as one viewer sees it (RankingReader). People hidden from the viewer are left out, the places of
 * the others stay.
 */
readonly final class RankingView
{
    /**
     * @param list<RankingPersonView> $ranked
     * @param list<RankingPersonView> $notRanked
     * @param null|RankingPersonView $viewer the viewer's own line, ranked or not
     * @param bool $brought points the organiser brought are in it
     * @param bool $results points of published results are
     */
    public function __construct(
        public RankingResolvedRules $rules,
        public array $ranked,
        public array $notRanked,
        public null|RankingPersonView $viewer,
        public bool $brought = false,
        public bool $results = false,
    ) {
    }

    public function find(string $personId): null|RankingPersonView
    {
        foreach ([$this->ranked, $this->notRanked] as $people) {
            foreach ($people as $person) {
                if ($person->personId === $personId) {
                    return $person;
                }
            }
        }

        return null;
    }
}
