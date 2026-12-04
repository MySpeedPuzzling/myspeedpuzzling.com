<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Value\League\LeagueSlug;

/**
 * Free league addresses - unique over the whole site (docs/features/leagues/README.md "Address").
 */
readonly final class LeagueSlugs
{
    private const int MAX_TRIES = 200;

    public function __construct(
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * The organiser's own address, when valid and free (its own league's counts as free).
     *
     * @throws LeagueInputRefused
     * @throws LeagueSlugTaken
     */
    public function checkedFree(string $slug, null|string $ownLeagueId): string
    {
        $slug = strtolower(trim($slug));

        if (!LeagueSlug::isValid($slug)) {
            throw new LeagueInputRefused('slug', LeagueInputRefused::INVALID_SLUG);
        }

        $holder = $this->leagueRepository->findBySlug($slug);

        if ($holder !== null && $holder->id->toString() !== strtolower((string) $ownLeagueId)) {
            throw new LeagueSlugTaken($slug);
        }

        return $slug;
    }

    /**
     * The name's slug, numbered ("-2", "-3", …) while taken.
     *
     * @throws LeagueSlugTaken after MAX_TRIES taken candidates
     */
    public function freeFromName(string $name): string
    {
        $base = LeagueSlug::fromName($name);

        for ($number = 1; $number <= self::MAX_TRIES; $number++) {
            $candidate = LeagueSlug::withSuffix($base, $number);

            if ($this->leagueRepository->findBySlug($candidate) === null) {
                return $candidate;
            }
        }

        throw new LeagueSlugTaken($base);
    }
}
