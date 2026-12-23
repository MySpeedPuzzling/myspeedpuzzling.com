<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Results\League\Ranking\RankingHead;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What every public league surface reads first, on every request and before anything cached (GetLeaguePublicHead,
 * docs/features/leagues/README.md "Public"): whether the league is public at all (published AND its home publicly
 * visible), the page's shell (name, description, home for the crumb), the member events - all of them and the ones
 * public right now (they key the guest cache: a member turned draft never stays cached) - and whether any week counts
 * publicly yet (the page's robots rule and the sitemap share that one SQL predicate). `season` = the page's facts box
 * (LeagueSeasonFacts - regular nights of publicly visible events only).
 */
readonly final class LeaguePublicHead
{
    /**
     * @param list<string> $memberCompetitionIds every event holding a round of the league, lower case, sorted
     * @param list<string> $publicMemberCompetitionIds of them the publicly visible ones, lower case, sorted
     * @param array<string, string> $draftMemberNames id => name of the draft ones, which stay hidden until they are published
     *        themselves - shown only to who may COMPETITION_EDIT that event, never on a public page
     * @param array<mixed> $rules the season's stored rules - only for LeaguePublicRenderer::parts()
     * @param list<array{id: string, name: string}> $sides in their order
     */
    public function __construct(
        public string $id,
        public string $slug,
        public string $name,
        public null|string $description,
        public RoundCategory $category,
        public bool $published,
        public LeagueHome $home,
        public array $memberCompetitionIds,
        public array $publicMemberCompetitionIds,
        public bool $hasCountedWeek,
        public LeagueSeasonFacts $season = new LeagueSeasonFacts(null, null, 0, null, null, [], false, 0, 0),
        public array $draftMemberNames = [],
        // Whether the page has to ask for "Your puzzle" of a signed-in player (LeagueTeamPuzzles) - told to nobody
        public LeaguePlanVisibility $planVisibility = LeaguePlanVisibility::Organisers,
        // What one date of the season is called (moving-divisions.md Part 4) - the manage pages' tabs and head say it
        public LeagueSeasonWord $seasonWord = LeagueSeasonWord::Week,
        // A ranking over time instead of a season (`hasCountedWeek` = it has a public line of points) - null for a season
        public null|RankingHead $ranking = null,
        public array $rules = [],
        public array $sides = [],
    ) {
    }

    public function isPublic(): bool
    {
        return $this->published && $this->home->publiclyVisible;
    }
}
