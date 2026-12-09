<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * A player's "Puzzled" year as its owner sees it (GetYearRecap): the stored facts resolved at read time. A fact whose
 * resolution leaves nothing is null (or an empty list), so the story skips its slide. Never the raw payload.
 */
readonly final class YearRecap
{
    /**
     * @param null|list<int> $months solves per month, January first
     * @param list<RecapPuzzle> $covers
     * @param list<RecapCoPuzzler> $coPuzzlers
     * @param list<RecapEvent> $events
     * @param list<RecapTheme> $themes
     */
    public function __construct(
        public string $playerId,
        public int $year,
        public PuzzledTier $tier,
        public DateTimeImmutable $computedAt,
        public int $solves,
        public int $pieces,
        public int $seconds,
        public int $distinctPuzzles,
        public int $brands,
        public int $activeDays,
        public int $firstTries,
        public null|array $months,
        public null|int $bestMonth,
        public null|RecapStreak $streak,
        public array $covers,
        public null|RecapPuzzleOnDay $first,
        public null|RecapPuzzleOnDay $last,
        public null|RecapPuzzle $biggest,
        public null|RecapSpeed $speed,
        public array $coPuzzlers,
        public array $events,
        public null|RecapColours $colours,
        public array $themes,
        public null|PuzzledPersonality $personality,
        // Why: the player's own numbers behind the habit that won ("12 of your 40 puzzles were at events")
        public null|RecapPersonalityReason $personalityReason,
        // "About 1 in N puzzlers got this one too" (players with a personality)
        public null|int $personalityOneIn,
        // "More puzzles than N % of puzzlers" - only from 50 and when the player did not opt out of rankings
        public null|int $percentile,
        public null|RecapCommunity $community,
        // The owner's opt-in public page (PuzzledPublicPageController): open = turned on, and the owner public or
        // confirmed the warning as a private player - their own share step shows the switch from it
        public bool $publicPageOpen = false,
    ) {
    }
}
