<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Query\GetRankingToDo;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\League\Ranking\RankingToDo;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `league_head(league_id)`: the header every manage page of a league shares - its name, whether it and its home are
 * public, the season's weeks and teams (one statement).
 */
final class LeagueManageTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly GetLeaguePublicHead $getLeaguePublicHead,
        private readonly GetRankingToDo $getRankingToDo,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('league_head', fn (string $leagueId): LeaguePublicHead => $this->getLeaguePublicHead->byId($leagueId)),
            new TwigFunction('ranking_to_do', fn (string $leagueId): RankingToDo => $this->getRankingToDo->of($leagueId)),
        ];
    }
}
