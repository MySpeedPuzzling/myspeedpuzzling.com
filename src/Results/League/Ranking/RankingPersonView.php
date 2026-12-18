<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * A person of a ranking as this viewer may see them (RankingReader): the organiser's name, already told apart from others
 * of the same name; `playerId` only when the viewer may open the profile - a private player is a name and nothing else.
 * `personId` is the ranking's own and leads to nobody's account.
 */
readonly final class RankingPersonView
{
    public function __construct(
        public string $personId,
        public string $name,
        public null|string $country,
        public null|string $playerId,
        public bool $isViewer,
        public RankingRow $row,
    ) {
    }
}
