<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A puzzle of the league's nights as "Puzzles this season" shows it (GetLeagueStructure): `image` null when its picture
 * is kept back (`imageHidden` - a secret not revealed yet, an unboxed round before its results, the site-wide picture
 * hide) or it has none. A puzzle hidden entirely never gets here in the public view.
 */
readonly final class LeagueSeasonPuzzle
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public bool $imageHidden,
        /** @var list<string> the league's nights holding it, in the season's order ("Round 3 · 21 Mar" on the page) */
        public array $roundIds = [],
        /** The usual solo time (PuzzleOverview::$usualTimeSolo) and how many times the puzzle was solved; nothing with a kept back picture */
        public null|int $usualTime = null,
        public int $solvedTimes = 0,
    ) {
    }
}
