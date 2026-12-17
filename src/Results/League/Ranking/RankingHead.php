<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;

/**
 * What only a ranking over time has in a league's public head (LeaguePublicHead::$ranking, the same one statement).
 */
readonly final class RankingHead
{
    /**
     * @param null|DateTimeImmutable $changedAt its lines of points changed last
     * @param bool $importedNamesPublic the organiser said that the imported names may be shown - until then no imported line is
     * @param string $roundsKey of the rounds that count now - a round taken back or an event turned draft changes it at
     *     once, before its lines are counted again (the guests' cache key)
     * @param string $timezone the ranking's "today" - its home's country, else Central European Time
     */
    public function __construct(
        public RankingRules $rules,
        public null|DateTimeImmutable $changedAt,
        public bool $importedNamesPublic,
        public string $roundsKey,
        public string $timezone,
    ) {
    }
}
